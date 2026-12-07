<?php

namespace Tests\Feature;

use App\Domain\Meta\MetaGraph;
use App\Domain\Websites\NetworkPostSync;
use App\Domain\Websites\Picks;
use App\Domain\Websites\SiteClient;
use App\Domain\Websites\SitePayload;
use App\Domain\Websites\WebsiteSender;
use App\Enums\Network;
use App\Enums\PickState;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\NetworkPost;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Website;
use App\Models\WebsitePick;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\StandInSite;
use Tests\TestCase;

class WebsiteSenderTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private const KEY = 'f00dfeed0123456789abcdef0123456789abcdef0123456789abcdef01234567';

    private Brand $brand;

    private Website $site;

    private StandInSite $stand;

    /** picture URL path => HTTP status to answer (default 200 with a JPEG) */
    private array $pictures = [];

    /** media id => fresh media_url Meta returns on a single read */
    private array $fresh = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['smm.publish_mode' => 'dry-run']);
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::Instagram, 'external_id' => '17841470732347612', 'name' => '@m', 'access_token' => 'igtok']);
        $this->site = $this->brand->websites()->where('short_name', '.com')->firstOrFail();
        $this->site->update(['address' => 'http://moggies.local', 'key' => self::KEY, 'key_saved_at' => now()->subDay()]);
        $this->stand = StandInSite::fake('moggies.local', self::KEY);
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_contains($url, 'cdn.example')) {
                $status = $this->pictures[(string) parse_url($url, PHP_URL_PATH)] ?? 200;

                return $status === 200 ? Http::response($this->jpeg(), 200) : Http::response('nope', $status);
            }
            if (str_contains($url, 'graph.facebook.com')) {
                $id = basename((string) parse_url($url, PHP_URL_PATH));
                if (isset($this->fresh[$id])) {
                    return Http::response(['id' => $id, 'media_type' => 'IMAGE', 'media_product_type' => 'FEED', 'timestamp' => '2026-11-01T06:00:00+0000',
                        'permalink' => "https://www.instagram.com/p/C{$id}/", 'media_url' => $this->fresh[$id]]);
                }

                return Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400);
            }

            return Http::response('unexpected '.$url, 599);
        });
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(1200, 900);
        imagefilledrectangle($image, 0, 0, 1200, 900, 0x336699);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private function sender(): WebsiteSender
    {
        return new WebsiteSender(SiteClient::make(), new NetworkPostSync(new MetaGraph('secret', 'dry-run')));
    }

    private function row(string $day, array $extra = []): NetworkPost
    {
        $id = (string) (++$this->n);

        return NetworkPost::create(array_merge([
            'brand_id' => $this->brand->id, 'network' => Network::Instagram, 'external_id' => $id,
            'permalink' => "https://www.instagram.com/p/C{$id}/", 'posted_at' => CarbonImmutable::parse($day.' 06:00:00', 'UTC'),
            'kind' => 'photo', 'caption' => "Post {$id}", 'picture_url' => "https://cdn.example/{$id}.jpg?oh=1", 'ai' => false,
        ], $extra));
    }

    private function pick(NetworkPost $row, ?Website $site = null): WebsitePick
    {
        return Picks::set($row, $site ?? $this->site, true, 'owner');
    }

    private function onSite(NetworkPost $row): WebsitePick
    {
        $pick = $this->pick($row);
        $pick->update(['state' => PickState::OnSite, 'sent_at' => now(), 'sent_fingerprint' => SitePayload::fingerprint($row)]);
        $this->stand->hold($row->siteId());

        return $pick;
    }

    public function test_sends_wanted_picks_oldest_first_and_marks_on_site(): void
    {
        $new = $this->pick($this->row('2026-11-20'));
        $old = $this->pick($this->row('2026-11-01'));

        $stats = $this->sender()->run();

        $this->assertSame(2, $stats['sent']);
        $this->assertSame(['POST /moggies/v1/social-posts', 'POST /moggies/v1/social-posts'], $this->stand->calls);
        $this->assertSame(['ig-2', 'ig-1'], array_keys($this->stand->held()));
        foreach ([$new, $old] as $pick) {
            $pick->refresh();
            $this->assertSame(PickState::OnSite, $pick->state);
            $this->assertNotNull($pick->sent_at);
            $this->assertSame(SitePayload::fingerprint($pick->networkPost), $pick->sent_fingerprint);
        }
        $body = $this->stand->held()['ig-2'];
        $this->assertSame('2026-11-01', $body['date']);
        $this->assertSame([600, 600], array_slice(getimagesizefromstring(base64_decode($body['image'])), 0, 2));
    }

    public function test_unchanged_on_site_pick_is_not_resent(): void
    {
        $this->onSite($this->row('2026-11-01'));

        $this->assertSame(0, $this->sender()->run()['sent']);
        $this->assertSame([], $this->stand->calls);
    }

    public function test_switch_over_gate_holds_all_until_every_picture_ready(): void
    {
        $rows = [$this->row('2026-11-01'), $this->row('2026-11-02'), $this->row('2026-11-03'), $this->row('2026-11-04')];
        foreach ($rows as $row) {
            $this->pick($row);
        }
        $this->pictures['/3.jpg'] = 500;

        $this->sender()->run();

        $this->assertSame([], $this->stand->calls);
        $states = WebsitePick::orderBy('id')->get();
        $this->assertTrue($states->every(fn (WebsitePick $p) => $p->state === PickState::Failed));
        $this->assertStringContainsString('picture', (string) $states[2]->last_error);
        $this->assertStringContainsString('every picked post', (string) $states[0]->last_error);

        unset($this->pictures['/3.jpg']);
        $stats = $this->sender()->run(CarbonImmutable::now()->addMinutes(2));
        $this->assertSame(4, $stats['sent']);
        $this->assertCount(4, $this->stand->held());
    }

    public function test_after_switch_single_sends_go_alone(): void
    {
        foreach (['2026-10-01', '2026-10-02', '2026-10-03'] as $day) {
            $this->onSite($this->row($day));
        }
        $a = $this->pick($this->row('2026-11-01'));
        $b = $this->pick($this->row('2026-11-02'));
        $this->pictures['/5.jpg'] = 500;

        $this->sender()->run();

        $this->assertSame(PickState::Failed, $b->fresh()->state);
        $this->assertSame(PickState::OnSite, $a->fresh()->state);
        $this->assertArrayHasKey('ig-4', $this->stand->held());
    }

    public function test_expired_picture_refreshes_once_then_sends(): void
    {
        $row = $this->row('2026-11-01');
        $this->pick($row);
        $this->pictures['/1.jpg'] = 403;
        $this->fresh['1'] = 'https://cdn.example/1-new.jpg?oh=2';

        $this->sender()->run();

        $this->assertSame('https://cdn.example/1-new.jpg?oh=2', $row->fresh()->picture_url);
        $this->assertArrayHasKey('ig-1', $this->stand->held());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com') && str_contains($r->url(), '/1?'));
    }

    public function test_transient_failure_retries_1_5_15_then_waits_for_daily(): void
    {
        foreach (['2026-10-01', '2026-10-02', '2026-10-03'] as $day) {
            $this->onSite($this->row($day));
        }
        $pick = $this->pick($this->row('2026-11-01'));
        $t = CarbonImmutable::parse('2026-12-07 10:00:00', 'UTC');

        foreach ([1, 5, 15] as $i => $minutes) {
            $this->stand->failNext(500, 'Could not store the picture.');
            $this->sender()->run($t);
            $pick->refresh();
            $this->assertSame(PickState::Failed, $pick->state);
            $this->assertSame($i + 1, $pick->attempts);
            $this->assertSame($t->addMinutes($minutes)->format('Y-m-d H:i'), $pick->next_attempt_at->format('Y-m-d H:i'));
            $t = $pick->next_attempt_at;
        }
        $this->stand->failNext(500, 'Could not store the picture.');
        $this->sender()->run($t);
        $pick->refresh();
        $this->assertNull($pick->next_attempt_at);
        $this->assertFalse(WebsiteSender::hasWork($t->addHour()));

        // The daily run (with the compare) tries it again.
        $this->sender()->run($t->addDay(), compare: true);
        $this->assertSame(PickState::OnSite, $pick->fresh()->state);
        $this->assertSame(1, DB::table('notifications')->count());
    }

    public function test_401_stops_until_key_saved_again(): void
    {
        $pick = $this->pick($this->row('2026-11-01'));
        $this->site->update(['key' => str_repeat('c', 64)]);

        $this->sender()->run();
        $pick->refresh();
        $this->assertSame(PickState::Failed, $pick->state);
        $this->assertNull($pick->next_attempt_at);
        $this->assertStringContainsString('save the key again', $pick->last_error);
        $this->assertFalse(WebsiteSender::hasWork(CarbonImmutable::now()->addMinutes(30)));

        $this->travel(1)->minutes();
        $this->site->update(['key' => self::KEY, 'key_saved_at' => now()]);
        $this->assertTrue(WebsiteSender::hasWork());
        $this->sender()->run();
        $this->assertSame(PickState::OnSite, $pick->fresh()->state);
    }

    public function test_untick_removes_and_override_used_when_delete_refused(): void
    {
        $row = $this->row('2026-11-01');
        $this->onSite($row);
        $this->stand->refuseDelete();

        $pick = Picks::set($row, $this->site, false, 'owner');
        $this->assertSame(PickState::Removing, $pick->state);
        $stats = $this->sender()->run();

        $this->assertSame(1, $stats['removed']);
        $this->assertSame([], $this->stand->held());
        $pick->refresh();
        $this->assertSame(PickState::Off, $pick->state);
        $this->assertNull($pick->sent_at);
    }

    public function test_gone_post_is_taken_off_with_one_bell_message(): void
    {
        $row = $this->row('2026-11-01');
        $pick = $this->onSite($row);
        $row->update(['gone_at' => now()]);

        $this->sender()->run();
        $this->sender()->run();

        $this->assertSame([], $this->stand->held());
        $this->assertSame(PickState::Off, $pick->fresh()->state);
        $this->assertFalse($pick->fresh()->wanted);
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertStringContainsString('was deleted', (string) DB::table('notifications')->value('data'));
    }

    public function test_compare_removes_stale_app_ids_and_resends_missing(): void
    {
        $kept = $this->onSite($this->row('2026-11-01'));
        $lost = $this->pick($this->row('2026-11-02'));
        $lost->update(['state' => PickState::OnSite, 'sent_at' => now(), 'sent_fingerprint' => SitePayload::fingerprint($lost->networkPost)]);
        $this->stand->hold('ig-OLD')->hold('custom-1');

        $this->sender()->run(compare: true);

        $held = array_keys($this->stand->held());
        sort($held);
        $this->assertSame(['custom-1', 'ig-1', 'ig-2'], $held);
        $this->assertSame(PickState::OnSite, $lost->fresh()->state);
        $this->assertSame(PickState::OnSite, $kept->fresh()->state);
    }

    public function test_dry_run_live_host_fails_plainly_and_sends_nothing(): void
    {
        $this->site->update(['address' => 'https://moggiesinternational.com']);
        $pick = $this->pick($this->row('2026-11-01'));

        $this->sender()->run();

        $this->assertSame(PickState::Failed, $pick->fresh()->state);
        $this->assertSame('Test copy: sending to moggiesinternational.com is switched off (dry run).', $pick->fresh()->last_error);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'moggiesinternational.com'));
    }

    public function test_site_without_key_is_skipped(): void
    {
        $in = $this->brand->websites()->where('short_name', 'moggies.in')->firstOrFail();
        $pick = $this->pick($this->row('2026-11-01'), $in);

        $stats = $this->sender()->run();

        $this->assertSame(PickState::Waiting, $pick->fresh()->state);
        $this->assertSame(0, $stats['sent']);
    }

    public function test_just_published_app_post_is_read_and_sent(): void
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Raisins', 'state' => PostState::Approved]);
        Picks::setForPost($post, [$this->site->id], 'owner');
        PostTarget::create(['post_id' => $post->id, 'network' => Network::Instagram, 'type' => PostType::InstagramPhoto,
            'state' => TargetState::Published, 'external_id' => '901', 'permalink' => 'https://www.instagram.com/p/C901/']);
        $this->assertTrue(WebsiteSender::hasWork());

        // Instagram does not return it yet: the pick waits, nothing fails.
        $this->sender()->run();
        $this->assertSame(PickState::Waiting, WebsitePick::where('website_id', $this->site->id)->firstOrFail()->state);
        $this->assertSame([], $this->stand->calls);

        $this->fresh['901'] = 'https://cdn.example/901.jpg';
        $this->sender()->run();
        $this->assertArrayHasKey('ig-901', $this->stand->held());
    }

    /** A post Meta does not return (yet) must not start a send every minute for ever: one hour, then the daily run. */
    public function test_waiting_for_a_live_row_is_work_for_one_hour_only(): void
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Raisins', 'state' => PostState::Approved]);
        Picks::setForPost($post, [$this->site->id], 'owner');
        $published = CarbonImmutable::now()->subMinutes(10);
        PostTarget::create(['post_id' => $post->id, 'network' => Network::Instagram, 'type' => PostType::InstagramPhoto,
            'state' => TargetState::Published, 'external_id' => '902', 'permalink' => 'https://www.instagram.com/p/C902/', 'published_at' => $published]);

        $this->assertTrue(WebsiteSender::hasWork($published->addMinutes(30)));
        $this->assertFalse(WebsiteSender::hasWork($published->addMinutes(61)));
    }

    public function test_has_work_is_false_when_all_settled(): void
    {
        $this->assertFalse(WebsiteSender::hasWork());
        $this->onSite($this->row('2026-11-01'));
        $this->assertFalse(WebsiteSender::hasWork());
        $this->pick($this->row('2026-11-02'));
        $this->assertTrue(WebsiteSender::hasWork());
    }

    public function test_command_runs_and_reports(): void
    {
        $this->pick($this->row('2026-11-01'));
        $this->app->instance(WebsiteSender::class, $this->sender());

        $this->artisan('smm:websites:send', ['--compare' => true])
            ->expectsOutputToContain('Website posts: 1 sent, 0 taken off, 0 failed')
            ->assertSuccessful();
    }
}
