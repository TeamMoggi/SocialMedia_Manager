<?php

namespace Tests\Unit;

use App\Domain\Websites\SiteClient;
use App\Domain\Websites\SiteError;
use App\Models\Website;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\StandInSite;
use Tests\TestCase;

class SiteClientTest extends TestCase
{
    private const KEY = 'k3y-0123456789abcdef0123456789abcdef';

    private function site(string $address = 'http://moggies.local', string $short = '.com'): Website
    {
        return new Website(['name' => $short, 'short_name' => $short, 'address' => $address, 'key' => self::KEY]);
    }

    private function body(string $id = 'ig-1789'): array
    {
        return ['id' => $id, 'network' => 'Instagram', 'reel' => false, 'link' => 'https://www.instagram.com/p/AAA/',
            'date' => '2026-11-13', 'caption' => 'Raisins', 'alt' => 'Raisins in a bowl', 'ai' => false, 'image' => 'UklGRg=='];
    }

    public function test_signature_matches_receiver_formula(): void
    {
        $expected = hash_hmac('sha256', "1765000000\nPOST\n/moggies/v1/social-posts\n{\"a\":1}", 'k');

        $this->assertSame($expected, SiteClient::signature('k', '1765000000', 'post', '/moggies/v1/social-posts', '{"a":1}'));
    }

    public function test_put_then_list_then_remove_round_trip(): void
    {
        $stand = StandInSite::fake('moggies.local', self::KEY);
        $client = SiteClient::make();

        $client->put($this->site(), $this->body());
        $this->assertArrayHasKey('ig-1789', $stand->held());
        $this->assertSame(['ig-1789'], $client->list($this->site()));
        $this->assertTrue($client->remove($this->site(), 'ig-1789'));
        $this->assertSame([], $stand->held());
    }

    public function test_delete_falls_back_to_override_when_refused(): void
    {
        $stand = StandInSite::fake('moggies.local', self::KEY)->refuseDelete()->hold('fb-15_22');

        $this->assertTrue(SiteClient::make()->remove($this->site(), 'fb-15_22'));
        $this->assertSame([], $stand->held());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->hasHeader('X-HTTP-Method-Override', 'DELETE'));
    }

    public function test_wrong_key_is_key_refused_and_plain(): void
    {
        StandInSite::fake('moggies.local', 'another-key-0123456789abcdef0123456');

        try {
            SiteClient::make()->list($this->site());
            $this->fail('expected SiteError');
        } catch (SiteError $e) {
            $this->assertTrue($e->keyRefused());
            $this->assertFalse($e->transient());
            $this->assertStringContainsString('save the key again', $e->plain());
            $this->assertStringNotContainsString(self::KEY, $e->plain().$e->getMessage());
        }
    }

    public function test_400_message_is_passed_on(): void
    {
        StandInSite::fake('moggies.local', self::KEY)->failNext(400, 'caption: 1 to 600 characters after hashtags are removed.');

        try {
            SiteClient::make()->put($this->site(), $this->body());
            $this->fail('expected SiteError');
        } catch (SiteError $e) {
            $this->assertFalse($e->transient());
            $this->assertStringContainsString('caption: 1 to 600 characters after hashtags are removed.', $e->plain());
        }
    }

    public function test_server_error_is_transient(): void
    {
        StandInSite::fake('moggies.local', self::KEY)->failNext(500, 'Could not store the picture.');

        try {
            SiteClient::make()->put($this->site(), $this->body());
            $this->fail('expected SiteError');
        } catch (SiteError $e) {
            $this->assertTrue($e->transient());
        }
    }

    public function test_dry_run_blocks_live_hosts_but_allows_list(): void
    {
        config(['smm.publish_mode' => 'dry-run']);
        $live = StandInSite::fake('moggies.in', self::KEY);
        $client = SiteClient::make();
        $site = $this->site('https://moggies.in', 'moggies.in');

        $this->assertFalse($client->allowed($site));
        try {
            $client->put($site, $this->body());
            $this->fail('expected SiteError');
        } catch (SiteError $e) {
            $this->assertSame('Test copy: sending to moggies.in is switched off (dry run).', $e->plain());
        }
        $this->assertSame([], $client->list($site));
        $this->assertSame(['GET /moggies/v1/social-posts'], $live->calls);

        $local = StandInSite::fake('moggies.inadmin', self::KEY);
        $client->put($this->site('http://moggies.inadmin', 'moggies.in'), $this->body());
        $this->assertArrayHasKey('ig-1789', $local->held());
    }

    public function test_live_mode_allows_every_host(): void
    {
        $this->assertTrue((new SiteClient('live'))->allowed($this->site('https://moggies.in', 'moggies.in')));
    }

    public function test_live_setting_outside_the_app_folder_stays_dry_run(): void
    {
        config(['smm.publish_mode' => 'live']);

        // The tests run from the Dev folder, so the publish guard keeps this copy in dry run.
        $this->assertFalse(SiteClient::make()->allowed($this->site('https://moggies.in', 'moggies.in')));
    }

    public function test_offline_is_transient(): void
    {
        Http::fake(['moggies.local/*' => fn () => throw new ConnectionException('down')]);

        try {
            SiteClient::make()->list($this->site('http://moggies.local', 'moggies.in'));
            $this->fail('expected SiteError');
        } catch (SiteError $e) {
            $this->assertTrue($e->transient());
            $this->assertSame('Could not reach moggies.in (no connection).', $e->plain());
        }
    }
}
