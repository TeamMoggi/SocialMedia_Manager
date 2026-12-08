<?php

namespace Tests\Feature;

use App\Domain\LinkedIn\LinkedInApi;
use App\Domain\Meta\MetaGraph;
use App\Domain\Posts\Approval;
use App\Domain\Publishing\FacebookSender;
use App\Domain\Publishing\LinkedInSender;
use App\Domain\Publishing\Notifier;
use App\Domain\Publishing\Publisher;
use App\Domain\Publishing\TargetCleanup;
use App\Domain\Publishing\TargetPlanner;
use App\Enums\AccountStatus;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Filament\Resources\Posts\PostResource;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The publisher with LinkedIn versions (SM-013 spec §7.5): own approval gate, retries, late days and dry run. */
class LinkedInPublisherTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private const URN = 'urn:li:share:7400000000000000009';

    private Brand $brand;

    /** HTTP status LinkedIn answers POST /rest/posts with (201 = created). */
    private int $postStatus = 201;

    private int $postCalls = 0;

    /** @var list<array{string, string}> */
    private array $notices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::LinkedInOrganization, 'external_id' => '145339181',
            'name' => 'Moggies International', 'access_token' => 'li-key', 'token_expires_at' => CarbonImmutable::parse('2027-01-25', 'UTC')]);
        Http::fake(function (Request $r) {
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/rest/posts')) {
                $this->postCalls++;

                return $this->postStatus === 201
                    ? Http::response('', 201, ['x-restli-id' => self::URN])
                    : Http::response(['status' => $this->postStatus, 'message' => 'No'], $this->postStatus);
            }
            if (str_contains($r->url(), '/rest/posts?')) {
                return Http::response(['elements' => []]);
            }

            return Http::response(['message' => 'unexpected'], 404);
        });
    }

    public function noticeSeen(string $kind, string $text): void
    {
        $this->notices[] = [$kind, $text];
    }

    private function publisher(bool $live = true): Publisher
    {
        $notifier = new class($this) extends Notifier
        {
            public function __construct(private readonly LinkedInPublisherTest $test) {}

            public function notify(string $kind, PostTarget $target, string $text): void
            {
                $this->test->noticeSeen($kind, $text);
            }
        };
        $mode = $live ? 'live' : 'dry-run';

        return new Publisher(new TargetPlanner, new FacebookSender(new MetaGraph('secret', $mode)), null, app(Approval::class), $notifier, $live,
            new LinkedInSender(new LinkedInApi('77qh6eszwh69s9', null, $mode), fn (int $s) => null));
    }

    private function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    /** An approved LinkedIn-only text post at 4 Dec 2026 06:00 UTC; its LinkedIn version approved unless told not to. */
    private function linkedInPost(bool $approved = true, array $target = []): PostTarget
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Post words', 'state' => PostState::Draft, 'scheduled_at' => $this->at('2026-12-04 06:00:00')]);
        $t = $post->targets()->create(array_merge(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInText, 'caption' => 'Raisins at Nhava Sheva (JNPT). #Raisins'], $target));
        $approval = app(Approval::class);
        $post->update(['state' => PostState::Approved, 'approved_fingerprint' => $approval->fingerprint($post->fresh()), 'approved_at' => now()]);
        if ($approved) {
            $t->update(['approved_fingerprint' => $approval->linkedInFingerprint($post->fresh()), 'approved_at' => now(), 'approved_by' => 'Owner']);
        }

        return $t->fresh();
    }

    public function test_approved_linkedin_version_is_published_at_the_time(): void
    {
        $t = $this->linkedInPost();

        $stats = $this->publisher()->run($this->at('2026-12-04 06:00:10'));

        $t->refresh();
        $this->assertSame(1, $stats['done']);
        $this->assertSame(TargetState::Published, $t->state);
        $this->assertSame('https://www.linkedin.com/feed/update/'.self::URN.'/', $t->permalink);
        $this->assertSame(1, $this->postCalls);
    }

    public function test_unapproved_linkedin_version_is_skipped_without_touching_post(): void
    {
        $t = $this->linkedInPost(approved: false);

        $this->publisher()->run($this->at('2026-12-04 06:00:10'));

        $this->assertSame(TargetState::Waiting, $t->fresh()->state);
        $this->assertSame(PostState::Approved, $t->post->fresh()->state);
        Http::assertNothingSent();
    }

    public function test_queued_linkedin_version_whose_approval_lapsed_is_taken_back(): void
    {
        $t = $this->linkedInPost(approved: false, target: ['state' => TargetState::Queued, 'work' => ['li_asset' => null, 'li_ready_fp' => 'x']]);

        $this->publisher()->run($this->at('2026-12-04 06:00:10'));

        $t->refresh();
        $this->assertSame(TargetState::Waiting, $t->state);
        $this->assertArrayNotHasKey('li_ready_fp', $t->work);
        $this->assertSame(PostState::Approved, $t->post->fresh()->state);
        $this->assertSame(0, $this->postCalls);
    }

    public function test_linkedin_transient_error_retries_1_4_10(): void
    {
        $t = $this->linkedInPost();
        $this->postStatus = 503;
        $publisher = $this->publisher();

        $publisher->run($this->at('2026-12-04 06:00:00'));
        $this->assertSame([TargetState::Failed, 1, '2026-12-04 06:01'], [$t->fresh()->state, $t->fresh()->attempts, $t->fresh()->next_attempt_at->utc()->format('Y-m-d H:i')]);
        $publisher->run($this->at('2026-12-04 06:01:00'));
        $this->assertSame([2, '2026-12-04 06:05'], [$t->fresh()->attempts, $t->fresh()->next_attempt_at->utc()->format('Y-m-d H:i')]);
        $publisher->run($this->at('2026-12-04 06:05:00'));
        $this->assertSame([3, '2026-12-04 06:15'], [$t->fresh()->attempts, $t->fresh()->next_attempt_at->utc()->format('Y-m-d H:i')]);
        $this->assertSame(3, $this->postCalls);
        $this->assertSame([], $this->notices);
    }

    public function test_linkedin_401_is_permanent_with_reconnect_popup(): void
    {
        $t = $this->linkedInPost();
        $this->postStatus = 401;

        $this->publisher()->run($this->at('2026-12-04 06:00:10'));

        $t->refresh();
        $this->assertSame(TargetState::Failed, $t->state);
        $this->assertTrue($t->work['permanent']);
        $this->assertNull($t->next_attempt_at);
        $this->assertCount(1, $this->notices);
        $this->assertSame('failed', $this->notices[0][0]);
        $this->assertStringContainsString('press Reconnect LinkedIn', $this->notices[0][1]);
        $this->assertStringNotContainsString('li-key', $this->notices[0][1]);
    }

    public function test_linkedin_missed_after_3_days(): void
    {
        $t = $this->linkedInPost(target: ['state' => TargetState::Late, 'late_days' => 3, 'work' => ['li_asset' => null, 'li_ready_fp' => 'x']]);

        $this->publisher()->run($this->at('2026-12-08 00:30:00'));

        $t->refresh();
        $this->assertSame(TargetState::Missed, $t->state);
        $this->assertArrayNotHasKey('li_ready_fp', $t->work);
        $this->assertSame('missed', $this->notices[0][0]);
        $this->assertSame(0, $this->postCalls);
    }

    public function test_dry_run_records_would_publish_to_linkedin_and_calls_nothing(): void
    {
        $this->linkedInPost(target: ['state' => TargetState::Queued, 'work' => ['li_asset' => null, 'li_ready_fp' => 'x']]);

        $stats = $this->publisher(live: false)->run($this->at('2026-12-04 06:00:10'));

        $this->assertContains('Post '.Post::first()->id.' (LinkedIn company page): dry run: would publish to LinkedIn', $stats['lines']);
        $this->assertTrue(Activity::where('action', 'dry run: would publish to LinkedIn')->exists());
        Http::assertNothingSent();
    }

    public function test_dry_run_skips_an_unapproved_linkedin_version(): void
    {
        $this->linkedInPost(approved: false);

        $stats = $this->publisher(live: false)->run($this->at('2026-12-04 06:00:10'));

        $this->assertSame([], $stats['lines']);
    }

    public function test_moving_the_time_keeps_the_linkedin_upload_and_release_forgets_it(): void
    {
        $work = ['li_asset' => 'urn:li:document:1', 'li_ready_fp' => 'x', 'publish_started_at' => '2026-12-04T06:00:00+00:00'];
        $t = $this->linkedInPost(target: ['state' => TargetState::Queued, 'work' => $work]);
        $cleanup = new TargetCleanup(null, null, true);

        $cleanup->moved($t->fresh(), $this->at('2026-12-20 06:00:00'));
        $this->assertSame(TargetState::Waiting, $t->fresh()->state);
        $this->assertSame($work, $t->fresh()->work);

        $cleanup->release($t->fresh());
        $this->assertSame(['publish_started_at' => '2026-12-04T06:00:00+00:00'], $t->fresh()->work);
    }

    public function test_expired_linkedin_key_fails_with_reconnect_popup_instead_of_waiting(): void
    {
        $t = $this->linkedInPost();
        ConnectedAccount::where('network', Network::LinkedInOrganization)->update(['status' => AccountStatus::Expired]);

        $this->publisher()->run($this->at('2026-12-04 06:00:10'));

        $t->refresh();
        $this->assertSame(TargetState::Failed, $t->state);
        $this->assertTrue($t->work['permanent']);
        $this->assertSame('failed', $this->notices[0][0] ?? null);
        $this->assertStringContainsString('Reconnect LinkedIn', $this->notices[0][1]);
        $this->assertSame(0, $this->postCalls);
        $this->assertNotContains('LinkedIn: waiting for approval', PostResource::sendingSummary($t->post->fresh()));
    }
}
