<?php

namespace App\Domain\LinkedIn;

use App\Domain\Meta\PublishBlocked;
use App\Support\PublishGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The one way the app talks to LinkedIn: the sign-in (authorization code flow) and the REST API
 * with the pinned version from config('smm.linkedin.version'). Creating a post is the only call that makes anything
 * public, so only it is blocked outside the App copy (PublishBlocked); uploads stay private until a post uses them.
 */
final class LinkedInApi
{
    public function __construct(
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly ?string $clientSecret,
        private readonly string $mode = 'dry-run',
    ) {}

    public static function make(): self
    {
        return new self(
            LinkedInCredentials::clientId(),
            LinkedInCredentials::clientSecret(),
            PublishGuard::effectiveMode((string) config('smm.publish_mode'), base_path()),
        );
    }

    /** 'live' or 'dry-run'. */
    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * Starts an image or document upload owned by the page.
     *
     * @param  'images'|'documents'  $kind
     * @return array{uploadUrl: string, urn: string}
     */
    public function initializeUpload(string $kind, string $ownerUrn, #[\SensitiveParameter] string $key): array
    {
        $value = (array) ($this->send('post', "{$kind}?action=initializeUpload", ['initializeUploadRequest' => ['owner' => $ownerUrn]], $key)['value'] ?? []);
        $urn = (string) ($value[$kind === 'images' ? 'image' : 'document'] ?? '');
        $url = (string) ($value['uploadUrl'] ?? '');
        if ($urn === '' || $url === '') {
            throw new LinkedInError('LinkedIn gave no upload address.');
        }

        return ['uploadUrl' => $url, 'urn' => $urn];
    }

    /** Sends a whole file to the upload address LinkedIn gave. */
    public function putFile(string $uploadUrl, string $path, #[\SensitiveParameter] string $key): void
    {
        $this->put($uploadUrl, (string) file_get_contents($path), $key);
    }

    /** @return array{urn: string, token: string, parts: list<array{url: string, first: int, last: int}>} */
    public function initializeVideoUpload(string $ownerUrn, int $bytes, #[\SensitiveParameter] string $key): array
    {
        $value = (array) ($this->send('post', 'videos?action=initializeUpload', ['initializeUploadRequest' => [
            'owner' => $ownerUrn, 'fileSizeBytes' => $bytes, 'uploadCaptions' => false, 'uploadThumbnail' => false,
        ]], $key)['value'] ?? []);
        $parts = array_map(fn (array $i): array => [
            'url' => (string) ($i['uploadUrl'] ?? ''), 'first' => (int) ($i['firstByte'] ?? 0), 'last' => (int) ($i['lastByte'] ?? 0),
        ], array_values((array) ($value['uploadInstructions'] ?? [])));
        if (empty($value['video']) || $parts === []) {
            throw new LinkedInError('LinkedIn gave no video upload addresses.');
        }

        return ['urn' => (string) $value['video'], 'token' => (string) ($value['uploadToken'] ?? ''), 'parts' => $parts];
    }

    /** Sends one part of a video; returns LinkedIn's ETag for it (needed, in order, to finish the upload). */
    public function putPart(string $url, string $bytes, #[\SensitiveParameter] string $key): string
    {
        $etag = $this->put($url, $bytes, $key)->header('etag');
        if ($etag === '') {
            throw new LinkedInError('LinkedIn did not confirm a part of the video upload.', 0, true);
        }

        return $etag;
    }

    /** @param list<string> $etags */
    public function finalizeVideoUpload(string $urn, string $token, array $etags, #[\SensitiveParameter] string $key): void
    {
        $this->send('post', 'videos?action=finalizeUpload', ['finalizeUploadRequest' => [
            'video' => $urn, 'uploadToken' => $token, 'uploadedPartIds' => array_values($etags),
        ]], $key);
    }

    /** WAITING_UPLOAD, PROCESSING, AVAILABLE, PROCESSING_FAILED, or MISSING when LinkedIn no longer knows the file. */
    public function assetStatus(string $urn, #[\SensitiveParameter] string $key): string
    {
        $kind = match (true) {
            str_starts_with($urn, 'urn:li:image:') => 'images',
            str_starts_with($urn, 'urn:li:document:') => 'documents',
            str_starts_with($urn, 'urn:li:video:') => 'videos',
            default => throw new LinkedInError('Unknown LinkedIn file.'),
        };
        try {
            $json = $this->get($kind.'/'.rawurlencode($urn), [], $key);
        } catch (LinkedInError $e) {
            if ($e->status() === 404) {
                return 'MISSING';
            }
            throw $e;
        }

        return (string) ($json['status'] ?? 'MISSING');
    }

    /** Creates the post: from this moment it is public on the page. Returns its URN (x-restli-id). */
    public function createPost(array $body, #[\SensitiveParameter] string $key): string
    {
        if ($this->mode !== 'live') {
            throw new PublishBlocked;
        }
        $response = $this->request('post', 'posts', $body, $key);
        $urn = $response->header('x-restli-id');
        if ($urn === '') {
            throw new LinkedInError('LinkedIn gave no id for the post.', 0, true);
        }

        return $urn;
    }

    /** @return list<array{urn: string, text: string, createdAt: CarbonImmutable}> the page's 10 newest posts */
    public function recentPosts(string $authorUrn, #[\SensitiveParameter] string $key): array
    {
        $json = $this->get('posts', ['author' => $authorUrn, 'q' => 'author', 'count' => 10, 'sortBy' => 'CREATED'], $key, ['X-RestLi-Method' => 'FINDER']);

        return array_values(array_map(fn (array $e): array => [
            'urn' => (string) ($e['id'] ?? ''),
            'text' => (string) ($e['commentary'] ?? ''),
            'createdAt' => CarbonImmutable::createFromTimestampMs((int) ($e['createdAt'] ?? 0)),
        ], array_filter((array) ($json['elements'] ?? []), 'is_array')));
    }

    /** @param list<string> $scopes */
    public function authorizeUrl(string $redirectUri, string $state, array $scopes): string
    {
        return $this->authBase().'/authorization?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'scope' => implode(' ', $scopes),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token: string, expires_in: int, scopes: list<string>} */
    public function exchangeCode(#[\SensitiveParameter] string $code, string $redirectUri): array
    {
        try {
            $response = $this->client()->asForm()->post($this->authBase().'/accessToken', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'client_id' => $this->clientId,
                'client_secret' => (string) $this->clientSecret,
                'redirect_uri' => $redirectUri,
            ]);
        } catch (ConnectionException) {
            throw LinkedInError::offline();
        }

        $json = $response->json();
        if ($response->failed() || ! is_array($json) || empty($json['access_token'])) {
            throw LinkedInError::fromResponse($response->status(), is_array($json) ? $json : [], signIn: true);
        }

        return [
            'access_token' => (string) $json['access_token'],
            'expires_in' => (int) ($json['expires_in'] ?? 0),
            'scopes' => self::parseScopes((string) ($json['scope'] ?? '')),
        ];
    }

    /** @return list<string> Ids of the company pages the signed-in member administers (approved roles only). */
    public function adminOrganizations(#[\SensitiveParameter] string $key): array
    {
        $json = $this->get('organizationAcls', ['q' => 'roleAssignee', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'], $key);
        $ids = [];
        foreach ((array) ($json['elements'] ?? []) as $element) {
            $urn = (string) ($element['organization'] ?? $element['organizationTarget'] ?? '');
            if (preg_match('/^urn:li:organization:(\d+)$/', $urn, $m)) {
                $ids[] = $m[1];
            }
        }

        return array_values(array_unique($ids));
    }

    /** The page's name, or null when LinkedIn will not say. */
    public function organizationName(string $id, #[\SensitiveParameter] string $key): ?string
    {
        try {
            $name = $this->get('organizations/'.rawurlencode($id), [], $key)['localizedName'] ?? null;
        } catch (LinkedInError) {
            return null;
        }

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** @return list<string> LinkedIn returns scopes comma-separated; spaces are accepted too. */
    public static function parseScopes(string $scope): array
    {
        return array_values(array_filter(preg_split('/[\s,]+/', $scope) ?: [], fn (string $s): bool => $s !== ''));
    }

    private function get(string $path, array $query, #[\SensitiveParameter] string $key, array $headers = []): array
    {
        $url = $this->restUrl($path).($query !== [] ? '?'.http_build_query($query) : '');
        try {
            $response = $this->client()->withToken($key)->withHeaders($this->restHeaders() + $headers)->get($url);
        } catch (ConnectionException) {
            throw LinkedInError::offline();
        }

        return $this->decode($response);
    }

    private function send(string $method, string $path, array $body, #[\SensitiveParameter] string $key): array
    {
        $json = $this->request($method, $path, $body, $key)->json();

        return is_array($json) ? $json : [];
    }

    private function request(string $method, string $path, array $body, #[\SensitiveParameter] string $key): Response
    {
        try {
            $response = $this->client()->withToken($key)->withHeaders($this->restHeaders())->asJson()->{$method}($this->restUrl($path), $body);
        } catch (ConnectionException) {
            throw LinkedInError::offline();
        }
        $this->decode($response);

        return $response;
    }

    private function put(string $url, string $bytes, #[\SensitiveParameter] string $key): Response
    {
        try {
            $response = Http::timeout(300)->withToken($key)->withBody($bytes, 'application/octet-stream')->put($url);
        } catch (ConnectionException) {
            throw LinkedInError::offline();
        }
        $this->decode($response);

        return $response;
    }

    private function restUrl(string $path): string
    {
        return rtrim((string) config('smm.linkedin.rest_url'), '/').'/'.$path;
    }

    /** @return array<string, string> */
    private function restHeaders(): array
    {
        return ['LinkedIn-Version' => (string) config('smm.linkedin.version'), 'X-Restli-Protocol-Version' => '2.0.0'];
    }

    private function decode(Response $response): array
    {
        $json = $response->json();
        if ($response->failed()) {
            throw LinkedInError::fromResponse($response->status(), is_array($json) ? $json : []);
        }

        return is_array($json) ? $json : [];
    }

    private function client(): PendingRequest
    {
        return Http::timeout(30)->acceptJson();
    }

    private function authBase(): string
    {
        return rtrim((string) config('smm.linkedin.auth_url'), '/');
    }
}
