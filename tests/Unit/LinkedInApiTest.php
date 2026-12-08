<?php

namespace Tests\Unit;

use App\Domain\LinkedIn\LinkedInApi;
use App\Domain\LinkedIn\LinkedInError;
use App\Domain\Meta\PublishBlocked;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LinkedInApiTest extends TestCase
{
    private const SCOPES = ['rw_organization_admin', 'w_organization_social', 'r_organization_social'];

    private function api(): LinkedInApi
    {
        return new LinkedInApi('77qh6eszwh69s9', 'client-secret-value');
    }

    public function test_authorize_url_has_code_flow_params(): void
    {
        $url = $this->api()->authorizeUrl('http://localhost:8091/linkedin/callback', 'state-abc', self::SCOPES);

        $this->assertSame('www.linkedin.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame('/oauth/v2/authorization', parse_url($url, PHP_URL_PATH));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('77qh6eszwh69s9', $q['client_id']);
        $this->assertSame('http://localhost:8091/linkedin/callback', $q['redirect_uri']);
        $this->assertSame('state-abc', $q['state']);
        $this->assertSame('rw_organization_admin w_organization_social r_organization_social', $q['scope']);
    }

    public function test_exchange_code_posts_form_and_parses_scopes(): void
    {
        Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response([
            'access_token' => 'AQXkey', 'expires_in' => 5184000, 'scope' => 'rw_organization_admin,w_organization_social',
        ])]);

        $result = $this->api()->exchangeCode('code-123', 'http://localhost:8091/linkedin/callback');

        $this->assertSame('AQXkey', $result['access_token']);
        $this->assertSame(5184000, $result['expires_in']);
        $this->assertSame(['rw_organization_admin', 'w_organization_social'], $result['scopes']);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->isForm()
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'code-123'
                && $request['client_id'] === '77qh6eszwh69s9'
                && $request['client_secret'] === 'client-secret-value'
                && $request['redirect_uri'] === 'http://localhost:8091/linkedin/callback';
        });
    }

    public function test_scope_string_with_spaces_also_parses(): void
    {
        Http::fake(['www.linkedin.com/*' => Http::response([
            'access_token' => 'AQXkey', 'expires_in' => 5184000, 'scope' => 'rw_organization_admin w_organization_social  r_organization_social',
        ])]);

        $this->assertSame(self::SCOPES, $this->api()->exchangeCode('c', 'http://localhost:8091/linkedin/callback')['scopes']);
    }

    public function test_refused_exchange_gives_linkedins_reason_without_secrets(): void
    {
        Http::fake(['www.linkedin.com/*' => Http::response(['error' => 'invalid_request', 'error_description' => 'Unable to retrieve access token: appid/redirect uri/code verifier does not match'], 400)]);

        try {
            $this->api()->exchangeCode('code-123', 'http://localhost:8091/linkedin/callback');
            $this->fail('No error thrown');
        } catch (LinkedInError $e) {
            $this->assertStringContainsString('LinkedIn refused the sign-in', $e->plain());
            $this->assertStringContainsString('does not match', $e->plain());
            $this->assertStringNotContainsString('code-123', $e->getMessage().$e->plain());
            $this->assertStringNotContainsString('client-secret-value', $e->getMessage().$e->plain());
        }
    }

    public function test_rest_calls_send_version_and_restli_headers(): void
    {
        Http::fake(['api.linkedin.com/rest/organizationAcls*' => Http::response(['elements' => [
            ['role' => 'ADMINISTRATOR', 'state' => 'APPROVED', 'organization' => 'urn:li:organization:145339181'],
            ['role' => 'ADMINISTRATOR', 'state' => 'APPROVED', 'organizationTarget' => 'urn:li:organization:999'],
        ], 'paging' => ['count' => 10, 'start' => 0]])]);

        $this->assertSame(['145339181', '999'], $this->api()->adminOrganizations('AQXkey'));
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return str_starts_with($request->url(), 'https://api.linkedin.com/rest/organizationAcls?')
                && $q === ['q' => 'roleAssignee', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED']
                && $request->header('LinkedIn-Version') === ['202611']
                && $request->header('X-Restli-Protocol-Version') === ['2.0.0']
                && $request->header('Authorization') === ['Bearer AQXkey'];
        });
    }

    public function test_organization_name_and_refusal(): void
    {
        Http::fake([
            'api.linkedin.com/rest/organizations/145339181' => Http::response(['id' => 145339181, 'localizedName' => 'Moggies International']),
            'api.linkedin.com/rest/organizations/999' => Http::response(['status' => 403, 'message' => 'Not enough permissions'], 403),
        ]);

        $this->assertSame('Moggies International', $this->api()->organizationName('145339181', 'AQXkey'));
        $this->assertNull($this->api()->organizationName('999', 'AQXkey'));
    }

    public function test_errors_are_plain_and_never_contain_the_key(): void
    {
        $cases = [
            401 => ['keyRefused' => true, 'transient' => false, 'says' => 'Reconnect LinkedIn'],
            429 => ['keyRefused' => false, 'transient' => true, 'says' => 'daily limit'],
            500 => ['keyRefused' => false, 'transient' => true, 'says' => 'temporary problem'],
            426 => ['keyRefused' => false, 'transient' => false, 'says' => 'update the app'],
        ];
        $current = 0;
        Http::fake(function () use (&$current) {
            return Http::response(['status' => $current, 'message' => 'x'], $current);
        });
        foreach ($cases as $status => $expect) {
            $current = $status;
            try {
                $this->api()->adminOrganizations('AQXkey');
                $this->fail("No error for {$status}");
            } catch (LinkedInError $e) {
                $this->assertSame($status, $e->status());
                $this->assertSame($expect['keyRefused'], $e->keyRefused(), "keyRefused {$status}");
                $this->assertSame($expect['transient'], $e->transient(), "transient {$status}");
                $this->assertStringContainsString($expect['says'], $e->plain());
                $this->assertStringNotContainsString('AQXkey', $e->getMessage().$e->plain());
            }
        }
    }

    public function test_no_connection_is_transient(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 6'));

        try {
            $this->api()->adminOrganizations('AQXkey');
            $this->fail('No error thrown');
        } catch (LinkedInError $e) {
            $this->assertTrue($e->transient());
            $this->assertSame('Could not reach LinkedIn (no connection).', $e->plain());
        }
    }

    private const ORG = 'urn:li:organization:145339181';

    private function live(): LinkedInApi
    {
        return new LinkedInApi('77qh6eszwh69s9', 'client-secret-value', 'live');
    }

    public function test_initialize_image_upload_sends_org_owner(): void
    {
        Http::fake(['api.linkedin.com/rest/images*' => Http::response(['value' => [
            'uploadUrl' => 'https://www.linkedin.com/dms-uploads/abc', 'image' => 'urn:li:image:C4E10', 'uploadUrlExpiresAt' => 1,
        ]])]);

        $result = $this->live()->initializeUpload('images', self::ORG, 'the-key');

        $this->assertSame(['uploadUrl' => 'https://www.linkedin.com/dms-uploads/abc', 'urn' => 'urn:li:image:C4E10'], $result);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://api.linkedin.com/rest/images?action=initializeUpload'
            && $r['initializeUploadRequest'] === ['owner' => self::ORG]
            && $r->hasHeader('Authorization', 'Bearer the-key')
            && $r->hasHeader('LinkedIn-Version', '202611')
            && $r->hasHeader('X-Restli-Protocol-Version', '2.0.0'));
    }

    public function test_initialize_document_upload_reads_document_urn(): void
    {
        Http::fake(['api.linkedin.com/rest/documents*' => Http::response(['value' => [
            'uploadUrl' => 'https://www.linkedin.com/dms-uploads/doc', 'document' => 'urn:li:document:D55',
        ]])]);

        $this->assertSame('urn:li:document:D55', $this->live()->initializeUpload('documents', self::ORG, 'k')['urn']);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.linkedin.com/rest/documents?action=initializeUpload');
    }

    public function test_put_file_uses_upload_url_with_bearer(): void
    {
        Http::fake(['www.linkedin.com/dms-uploads/*' => Http::response('', 201)]);
        $file = tempnam(sys_get_temp_dir(), 'li');
        file_put_contents($file, 'PDFBYTES');

        $this->live()->putFile('https://www.linkedin.com/dms-uploads/doc', $file, 'k');

        @unlink($file);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === 'https://www.linkedin.com/dms-uploads/doc'
            && $r->body() === 'PDFBYTES' && $r->hasHeader('Authorization', 'Bearer k'));
    }

    public function test_video_upload_returns_parts_and_finalize_sends_etags_in_order(): void
    {
        Http::fake([
            'api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => [
                'video' => 'urn:li:video:V1', 'uploadToken' => 'tok-1',
                'uploadInstructions' => [
                    ['uploadUrl' => 'https://up.linkedin.com/p1', 'firstByte' => 0, 'lastByte' => 4194302],
                    ['uploadUrl' => 'https://up.linkedin.com/p2', 'firstByte' => 4194303, 'lastByte' => 5000000],
                ],
            ]]),
            'up.linkedin.com/p1' => Http::response('', 200, ['etag' => '"e1"']),
            'up.linkedin.com/p2' => Http::response('', 200, ['etag' => '"e2"']),
            'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
        ]);
        $api = $this->live();

        $init = $api->initializeVideoUpload(self::ORG, 5000001, 'k');
        $this->assertSame('urn:li:video:V1', $init['urn']);
        $this->assertSame('tok-1', $init['token']);
        $this->assertSame([['url' => 'https://up.linkedin.com/p1', 'first' => 0, 'last' => 4194302], ['url' => 'https://up.linkedin.com/p2', 'first' => 4194303, 'last' => 5000000]], $init['parts']);
        $etags = [$api->putPart('https://up.linkedin.com/p1', 'aaa', 'k'), $api->putPart('https://up.linkedin.com/p2', 'bbb', 'k')];
        $api->finalizeVideoUpload('urn:li:video:V1', 'tok-1', $etags, 'k');

        $this->assertSame(['"e1"', '"e2"'], $etags);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'initializeUpload') && $r['initializeUploadRequest'] === [
            'owner' => self::ORG, 'fileSizeBytes' => 5000001, 'uploadCaptions' => false, 'uploadThumbnail' => false]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'finalizeUpload') && $r['finalizeUploadRequest'] === [
            'video' => 'urn:li:video:V1', 'uploadToken' => 'tok-1', 'uploadedPartIds' => ['"e1"', '"e2"']]);
    }

    public function test_put_part_without_etag_fails(): void
    {
        Http::fake(['up.linkedin.com/*' => Http::response('', 200)]);

        $this->expectException(LinkedInError::class);
        $this->live()->putPart('https://up.linkedin.com/p1', 'aaa', 'k');
    }

    public function test_asset_status_reads_status_and_missing_on_404(): void
    {
        Http::fake([
            'api.linkedin.com/rest/documents/urn%3Ali%3Adocument%3AD55' => Http::response(['id' => 'urn:li:document:D55', 'status' => 'AVAILABLE']),
            'api.linkedin.com/rest/images/*' => Http::response(['message' => 'Not found', 'status' => 404], 404),
        ]);

        $this->assertSame('AVAILABLE', $this->live()->assetStatus('urn:li:document:D55', 'k'));
        $this->assertSame('MISSING', $this->live()->assetStatus('urn:li:image:GONE', 'k'));
    }

    public function test_create_post_returns_urn_from_header(): void
    {
        Http::fake(['api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:7539'])]);
        $body = ['author' => self::ORG, 'commentary' => 'Hi', 'visibility' => 'PUBLIC', 'lifecycleState' => 'PUBLISHED'];

        $this->assertSame('urn:li:share:7539', $this->live()->createPost($body, 'k'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://api.linkedin.com/rest/posts'
            && $r['commentary'] === 'Hi' && $r->hasHeader('LinkedIn-Version', '202611'));
    }

    public function test_create_post_blocked_in_dry_run(): void
    {
        Http::fake();

        try {
            $this->api()->createPost(['author' => self::ORG], 'k');
            $this->fail('Dev must never create a LinkedIn post.');
        } catch (PublishBlocked) {
        }
        Http::assertNothingSent();
    }

    public function test_uploads_allowed_in_dry_run(): void
    {
        Http::fake(['api.linkedin.com/rest/images*' => Http::response(['value' => ['uploadUrl' => 'https://u', 'image' => 'urn:li:image:1']])]);

        $this->assertSame('urn:li:image:1', $this->api()->initializeUpload('images', self::ORG, 'k')['urn']);
    }

    public function test_recent_posts_uses_finder_header_and_parses_created_at(): void
    {
        Http::fake(['api.linkedin.com/rest/posts*' => Http::response(['elements' => [
            ['id' => 'urn:li:share:2', 'commentary' => 'Port \\(JNPT\\)', 'createdAt' => 1796720000000],
            ['id' => 'urn:li:ugcPost:1', 'createdAt' => 1796710000000],
        ]])]);

        $posts = $this->live()->recentPosts(self::ORG, 'k');

        $this->assertSame('urn:li:share:2', $posts[0]['urn']);
        $this->assertSame('Port \\(JNPT\\)', $posts[0]['text']);
        $this->assertSame(1796720000, $posts[0]['createdAt']->getTimestamp());
        $this->assertSame('', $posts[1]['text']);
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $r->method() === 'GET' && $q === ['author' => self::ORG, 'q' => 'author', 'count' => '10', 'sortBy' => 'CREATED']
                && $r->hasHeader('X-RestLi-Method', 'FINDER');
        });
    }

    public function test_429_and_500_are_transient_401_needs_reconnect(): void
    {
        Http::fake(['api.linkedin.com/rest/posts' => Http::sequence()
            ->push(['message' => 'Throttled', 'status' => 429], 429)
            ->push(['message' => 'Oops', 'status' => 500], 500)
            ->push(['message' => 'Expired', 'status' => 401], 401)
            ->push(['message' => 'Bad field', 'status' => 422], 422)]);
        $outcomes = [];
        foreach (range(1, 4) as $i) {
            try {
                $this->live()->createPost(['author' => self::ORG], 'k');
            } catch (LinkedInError $e) {
                $outcomes[] = [$e->status(), $e->transient(), $e->keyRefused()];
            }
        }

        $this->assertSame([[429, true, false], [500, true, false], [401, false, true], [422, false, false]], $outcomes);
    }

    public function test_key_never_in_exception_message(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response(['message' => 'Bad request', 'status' => 400], 400)]);

        try {
            $this->live()->initializeUpload('images', self::ORG, 'SECRET-KEY-123');
            $this->fail('expected an error');
        } catch (LinkedInError $e) {
            $this->assertStringNotContainsString('SECRET-KEY-123', $e->getMessage().$e->plain());
        }
    }
}
