<?php

namespace App\Domain\Websites;

use App\Models\Website;
use App\Support\PublishGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The only way the app talks to a website's social post receiver (WEB-144 on the .com, MI-055 on moggies.in).
 * Every request is signed with the site's own key: X-Moggies-Timestamp and the hex HMAC-SHA256 of
 * "<timestamp>\n<METHOD>\n<route>\n<raw body>" in X-Moggies-Signature, route = the path after /wp-json.
 * In the test copy (dry run) posts and removals go only to the local WordPress copies; reading the list works everywhere.
 */
final class SiteClient
{
    public const ROUTE = '/moggies/v1/social-posts';

    /** @param string $mode 'live' or 'dry-run' (make() applies the publish guard: live only in the App folder) */
    public function __construct(private readonly string $mode = 'dry-run') {}

    public static function make(): self
    {
        return new self(PublishGuard::effectiveMode((string) config('smm.publish_mode'), base_path()));
    }

    public static function signature(#[\SensitiveParameter] string $key, string $ts, string $method, string $route, string $body): string
    {
        return hash_hmac('sha256', $ts."\n".strtoupper($method)."\n".$route."\n".$body, $key);
    }

    /** True when this copy may send posts to (or take posts off) the site. */
    public function allowed(Website $site): bool
    {
        return $this->mode === 'live'
            || in_array($site->host(), (array) config('smm.websites.dry_run_hosts'), true);
    }

    /** @return list<string> the ids of the posts from the app that the site holds */
    public function list(Website $site): array
    {
        $json = $this->call($site, 'GET', self::ROUTE);

        // The receivers answer posts: [{id, date, link}, ...]; a plain id is accepted too.
        $ids = array_map(fn (mixed $p): string => is_array($p) ? (string) ($p['id'] ?? '') : (is_scalar($p) ? (string) $p : ''), (array) ($json['posts'] ?? []));

        return array_values(array_filter($ids, fn (string $id): bool => $id !== ''));
    }

    /** Adds or replaces one post on the site. */
    public function put(Website $site, array $body): array
    {
        $this->guard($site);

        return $this->call($site, 'POST', self::ROUTE, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Takes a post off the site; true when the site had it. */
    public function remove(Website $site, string $id): bool
    {
        $this->guard($site);
        $route = self::ROUTE.'/'.rawurlencode($id);
        try {
            $json = $this->call($site, 'DELETE', $route);
        } catch (SiteError $e) {
            if ($e->status() !== 405) {
                throw $e;
            }
            // A firewall that refuses DELETE: WordPress honours the override header (signed as DELETE).
            $json = $this->call($site, 'DELETE', $route, '', viaPost: true);
        }

        return (bool) ($json['removed'] ?? false);
    }

    private function guard(Website $site): void
    {
        if (! $this->allowed($site)) {
            throw SiteError::dryRun($site->host());
        }
    }

    private function call(Website $site, string $method, string $route, string $body = '', bool $viaPost = false): array
    {
        $ts = (string) time();
        $headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => 'Mozilla/5.0 (Moggies SocialMedia Manager)',
            'X-Moggies-Timestamp' => $ts,
            'X-Moggies-Signature' => self::signature((string) $site->key, $ts, $method, $route, $body),
        ];
        if ($viaPost) {
            $headers['X-HTTP-Method-Override'] = 'DELETE';
        }
        $url = rtrim($site->address, '/').'/wp-json'.$route;
        $request = Http::timeout(60)->acceptJson()->withHeaders($headers);

        try {
            $response = match (true) {
                $method === 'GET' => $request->get($url),
                $viaPost => $request->withBody('', 'application/json')->post($url),
                $method === 'DELETE' => $request->delete($url),
                default => $request->withBody($body, 'application/json')->post($url),
            };
        } catch (ConnectionException) {
            throw SiteError::offline($site->short_name ?: $site->host());
        }

        return $this->decode($response, $site);
    }

    private function decode(Response $response, Website $site): array
    {
        $json = (array) $response->json();
        if ($response->successful()) {
            return $json;
        }

        throw SiteError::fromResponse($response->status(), $json, $site->short_name ?: $site->host());
    }
}
