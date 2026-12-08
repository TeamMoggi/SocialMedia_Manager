<?php

namespace Tests\Feature;

use App\Domain\Library\LibraryScanner;
use App\Domain\LinkedIn\LinkedInApi;
use App\Domain\LinkedIn\LinkedInError;
use App\Domain\Posts\Approval;
use App\Domain\Publishing\LinkedInSender;
use App\Domain\Publishing\SendCancelled;
use App\Domain\Publishing\TemporaryFailure;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\MediaItem;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** LinkedIn sending: uploads made ahead, the post created at the time, and never sent twice (SM-013 spec §7.5). */
class LinkedInSenderTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private const ORG = '145339181';

    private const DOC = 'urn:li:document:D4E10AQ1';

    private const POST_URN = 'urn:li:share:7400000000000000001';

    private Brand $brand;

    private string $dir;

    /** @var list<int> */
    private array $slept = [];

    /** @var list<string> each asset status LinkedIn gives, in turn (the last one repeats) */
    private array $statuses = ['AVAILABLE'];

    /** @var list<list<array<string, mixed>>> each read-back LinkedIn gives, in turn (the last one repeats) */
    private array $readBacks = [[]];

    /** @var list<\Closure|array{0: int, 1: array<string, mixed>}> answers to POST /rest/posts, in turn */
    private array $postAnswers = [];

    /** POST /rest/posts calls reaching LinkedIn, counted here because a call whose answer is lost is not recorded. */
    private int $postCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smm-lisend-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/Images');
        foreach (['a.jpg', 'b.jpg'] as $name) {
            $img = imagecreatetruecolor(108, 135);
            imagefill($img, 0, 0, imagecolorallocate($img, 200, 20, 20));
            imagejpeg($img, $this->dir.'/Images/'.$name, 80);
        }
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        $this->brand->update(['library_sources' => [$this->dir]]);
        app(LibraryScanner::class)->scan($this->brand->fresh());
        $this->account();
        $this->fakeLinkedIn();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory(app('smm.data_dir').DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR.'posts');
        parent::tearDown();
    }

    private function account(?CarbonImmutable $expires = null): ConnectedAccount
    {
        return ConnectedAccount::updateOrCreate(
            ['brand_id' => $this->brand->id, 'network' => Network::LinkedInOrganization],
            ['external_id' => self::ORG, 'name' => 'Moggies International', 'access_token' => 'li-key',
                'token_expires_at' => $expires ?? CarbonImmutable::now()->addDays(40)],
        );
    }

    private function sender(?\Closure $gate = null): LinkedInSender
    {
        $sender = new LinkedInSender(new LinkedInApi('77qh6eszwh69s9', null, 'live'), function (int $s): void {
            $this->slept[] = $s;
        });
        $sender->setGate($gate);

        return $sender;
    }

    private function target(PostType $type, string $caption = 'Port: Nhava Sheva (JNPT). #Raisins', ?string $title = 'Ordering raisins: 4 steps'): PostTarget
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Facebook words', 'state' => PostState::Approved,
            'scheduled_at' => CarbonImmutable::now()->addDays(2)]);
        if ($type !== PostType::LinkedInText) {
            foreach (['a.jpg', 'b.jpg'] as $i => $name) {
                $post->media()->create(['media_item_id' => MediaItem::where('relative_path', 'Images/'.$name)->sole()->id, 'position' => $i + 1]);
            }
        }

        return $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => $type, 'caption' => $caption, 'title' => $title]);
    }

    /** A LinkedIn fake: uploads, asset statuses, the page's newest posts and POST /rest/posts, each as the test set them. */
    private function fakeLinkedIn(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/rest/documents?action=initializeUpload') || str_contains($url, '/rest/images?action=initializeUpload')) {
                $kind = str_contains($url, 'images') ? 'image' : 'document';

                return Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/up1', $kind => $kind === 'image' ? 'urn:li:image:C1' : self::DOC]]);
            }
            if (str_contains($url, '/dms-uploads/')) {
                return Http::response('', 201);
            }
            if (preg_match('#/rest/(documents|images|videos)/#', $url)) {
                $status = count($this->statuses) > 1 ? array_shift($this->statuses) : $this->statuses[0];

                return Http::response(['status' => $status]);
            }
            if (str_contains($url, '/rest/posts?')) {
                $elements = count($this->readBacks) > 1 ? array_shift($this->readBacks) : $this->readBacks[0];

                return Http::response(['elements' => $elements]);
            }
            if (str_ends_with($url, '/rest/posts') && $request->method() === 'POST') {
                $this->postCalls++;
                $answer = array_shift($this->postAnswers) ?? [201, ['x-restli-id' => self::POST_URN]];
                if ($answer instanceof \Closure) {
                    return $answer();
                }

                return Http::response($answer[0] === 201 ? '' : ['status' => $answer[0], 'message' => 'Refused'], $answer[0], $answer[0] === 201 ? $answer[1] : []);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function postsSent(): int
    {
        return $this->postCalls;
    }

    private function ready(PostTarget $target): PostTarget
    {
        $this->sender()->prepare($target);

        return $target->fresh();
    }

    public function test_prepare_document_uploads_pdf_and_waits_until_available(): void
    {
        $this->statuses = ['PROCESSING', 'PROCESSING', 'AVAILABLE'];
        $target = $this->target(PostType::LinkedInDocument);

        $this->sender()->prepare($target);

        $target->refresh();
        $this->assertSame(TargetState::Queued, $target->state);
        $this->assertSame(self::DOC, $target->work['li_asset']);
        $this->assertSame(app(Approval::class)->linkedInFingerprint($target->post), $target->work['li_ready_fp']);
        $this->assertTrue($this->sender()->prepared($target));
        $this->assertSame([10, 10], $this->slept);
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/rest/documents?action=initializeUpload')
            && $r['initializeUploadRequest']['owner'] === 'urn:li:organization:'.self::ORG);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && str_starts_with($r->body(), '%PDF-'));
    }

    public function test_prepare_text_needs_no_upload(): void
    {
        $target = $this->target(PostType::LinkedInText);

        $this->sender()->prepare($target);

        $target->refresh();
        $this->assertSame(TargetState::Queued, $target->state);
        $this->assertNull($target->work['li_asset']);
        $this->assertTrue($this->sender()->prepared($target));
        Http::assertNothingSent();
    }

    public function test_prepare_fails_when_key_ends_before_post_time(): void
    {
        $this->account(CarbonImmutable::now()->addDay());
        $target = $this->target(PostType::LinkedInDocument);

        try {
            $this->sender()->prepare($target);
            $this->fail('A key that ends before the post must stop the prepare.');
        } catch (LinkedInError $e) {
            $this->assertFalse($e->transient());
            $this->assertStringContainsString('The LinkedIn key ends on ', $e->plain());
            $this->assertStringContainsString('press Reconnect LinkedIn', $e->plain());
        }
        Http::assertNothingSent();
    }

    public function test_processing_failed_is_permanent(): void
    {
        $this->statuses = ['PROCESSING', 'PROCESSING_FAILED'];
        $target = $this->target(PostType::LinkedInDocument);

        try {
            $this->sender()->prepare($target);
            $this->fail('PROCESSING_FAILED must stop the prepare.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(TemporaryFailure::class, $e);
            $this->assertStringContainsString('LinkedIn could not process', $e->getMessage());
        }
        $this->assertFalse($this->sender()->prepared($target->fresh()));
    }

    public function test_publish_sends_escaped_text_and_document_title(): void
    {
        $target = $this->ready($this->target(PostType::LinkedInDocument));

        $this->sender()->publish($target);

        $target->refresh();
        $this->assertSame(TargetState::Published, $target->state);
        $this->assertSame(self::POST_URN, $target->external_id);
        $this->assertSame('https://www.linkedin.com/feed/update/'.self::POST_URN.'/', $target->permalink);
        $this->assertNotNull($target->published_at);
        $this->assertArrayNotHasKey('publish_started_at', $target->work ?? []);
        Http::assertSent(function (Request $r): bool {
            if (! str_ends_with($r->url(), '/rest/posts') || $r->method() !== 'POST') {
                return false;
            }

            return $r['author'] === 'urn:li:organization:'.self::ORG
                && $r['commentary'] === 'Port: Nhava Sheva \(JNPT\). {hashtag|\#|Raisins}'
                && $r['visibility'] === 'PUBLIC'
                && $r['distribution'] === ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []]
                && $r['lifecycleState'] === 'PUBLISHED'
                && $r['isReshareDisabledByAuthor'] === false
                && $r['content'] === ['media' => ['id' => self::DOC, 'title' => 'Ordering raisins 4 steps.pdf']];
        });
    }

    public function test_lost_answer_adopts_post_found_on_second_read_back(): void
    {
        $target = $this->ready($this->target(PostType::LinkedInDocument));
        $this->postAnswers = [fn () => throw new ConnectionException('cURL error 28: timed out')];
        try {
            $this->sender()->publish($target);
            $this->fail('The lost answer must fail the first attempt.');
        } catch (LinkedInError $e) {
            $this->assertTrue($e->transient());
        }
        $target->refresh();
        $this->assertNotNull($target->work['publish_started_at']);
        $this->slept = [];
        $started = CarbonImmutable::parse($target->work['publish_started_at']);
        $this->readBacks = [[], [['id' => self::POST_URN, 'commentary' => 'Port: Nhava Sheva \(JNPT\). {hashtag|\#|Raisins}', 'createdAt' => $started->addSeconds(2)->getTimestampMs()]]];

        $this->sender()->publish($target);

        $target->refresh();
        $this->assertSame(TargetState::Published, $target->state);
        $this->assertSame(self::POST_URN, $target->external_id);
        $this->assertSame([60], $this->slept);
        $this->assertSame(1, $this->postsSent());
    }

    public function test_old_post_with_same_text_is_not_adopted(): void
    {
        $target = $this->ready($this->target(PostType::LinkedInDocument));
        $started = CarbonImmutable::now()->subMinutes(5);
        $target->update(['work' => ['publish_started_at' => $started->toIso8601String()] + $target->work]);
        $this->readBacks = [[['id' => 'urn:li:share:old', 'commentary' => 'Port: Nhava Sheva \(JNPT\). {hashtag|\#|Raisins}', 'createdAt' => $started->subHours(2)->getTimestampMs()]]];

        $this->sender()->publish($target->fresh());

        $target->refresh();
        $this->assertSame(self::POST_URN, $target->external_id);
        $this->assertSame([60], $this->slept);
        $this->assertSame(1, $this->postsSent());
    }

    public function test_refusal_clears_started_so_retry_may_send(): void
    {
        $target = $this->ready($this->target(PostType::LinkedInDocument));
        $this->postAnswers = [[422, []]];
        try {
            $this->sender()->publish($target);
            $this->fail('A refusal must fail the attempt.');
        } catch (LinkedInError $e) {
            $this->assertSame(422, $e->status());
        }
        $this->assertArrayNotHasKey('publish_started_at', $target->fresh()->work);

        $this->sender()->publish($target->fresh());

        $this->assertSame(self::POST_URN, $target->fresh()->external_id);
        $this->assertSame(2, $this->postsSent());
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/rest/posts?'));
    }

    public function test_stale_asset_is_prepared_again(): void
    {
        $target = $this->ready($this->target(PostType::LinkedInDocument));
        $this->statuses = ['MISSING'];

        try {
            $this->sender()->publish($target);
            $this->fail('A missing file must not be posted.');
        } catch (TemporaryFailure $e) {
            $this->assertSame('LinkedIn no longer has the uploaded file: preparing it again.', $e->getMessage());
        }
        $this->assertFalse($this->sender()->prepared($target->fresh()));
        $this->assertSame(0, $this->postsSent());
    }

    public function test_gate_false_cancels_before_post(): void
    {
        $target = $this->ready($this->target(PostType::LinkedInDocument));

        try {
            $this->sender(fn (PostTarget $t): bool => false)->publish($target);
            $this->fail('A closed gate must cancel the send.');
        } catch (SendCancelled) {
        }
        $this->assertSame(0, $this->postsSent());
        $this->assertArrayNotHasKey('publish_started_at', $target->fresh()->work);
    }

    public function test_abandon_forgets_the_upload_but_not_a_started_send(): void
    {
        $target = $this->ready($this->target(PostType::LinkedInDocument));
        $target->update(['work' => ['publish_started_at' => CarbonImmutable::now()->toIso8601String()] + $target->work]);

        $this->sender()->abandon($target->fresh());

        $target->refresh();
        $this->assertSame(TargetState::Waiting, $target->state);
        $this->assertArrayNotHasKey('li_asset', $target->work);
        $this->assertArrayNotHasKey('li_ready_fp', $target->work);
        $this->assertArrayHasKey('publish_started_at', $target->work);
    }

    public function test_change_during_upload_is_not_marked_ready(): void
    {
        $this->statuses = ['PROCESSING', 'AVAILABLE'];
        $target = $this->target(PostType::LinkedInDocument);
        $sender = new LinkedInSender(new LinkedInApi('77qh6eszwh69s9', null, 'live'), function (int $s) use ($target): void {
            // The owner changes the LinkedIn version while LinkedIn is still processing the upload.
            $target->fresh()->update(['caption' => 'New words while uploading.']);
        });

        try {
            $sender->prepare($target);
            $this->fail('A version changed during the upload must not be marked ready.');
        } catch (TemporaryFailure $e) {
            $this->assertStringContainsString('changed while it was being uploaded', $e->getMessage());
        }
        $this->assertArrayNotHasKey('li_ready_fp', $target->fresh()->work ?? []);
        $this->assertFalse($sender->prepared($target->fresh()));
    }
}
