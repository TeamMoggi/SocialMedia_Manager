<?php

namespace Tests\Feature;

use App\Domain\Library\LibraryScanner;
use App\Domain\Posts\Approval;
use App\Domain\Posts\ApprovalRefused;
use App\Domain\Posts\CaptionBuilder;
use App\Domain\Posts\Problem;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\MediaItem;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    private string $dir;

    private Approval $approval;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smm-approve-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/Images');
        foreach (['one.jpg', 'two.jpg'] as $name) {
            imagejpeg(imagecreatetruecolor(1080, 1080), $this->dir.'/Images/'.$name, 85);
        }
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        $this->brand->update(['library_sources' => [$this->dir]]);
        app(LibraryScanner::class)->scan($this->brand->fresh());
        foreach ([[Network::FacebookPage, '1510742765451658'], [Network::Instagram, '17841470732347612']] as [$network, $id]) {
            ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => $network, 'external_id' => $id,
                'name' => 'Moggies International', 'access_token' => 'page-token']);
        }
        $this->approval = app(Approval::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory(app('smm.data_dir').DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR.'posts');
        parent::tearDown();
    }

    private function item(string $name): MediaItem
    {
        return MediaItem::where('relative_path', 'Images/'.$name)->sole();
    }

    /** A post that passes every check: Facebook photo + Instagram photo, one photo, tomorrow. */
    private function goodPost(array $photos = ['one.jpg']): Post
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Sangli raisins, graded and packed. #raisins',
            'scheduled_at' => CarbonImmutable::now()->addDay()]);
        $post->targets()->create(['network' => Network::FacebookPage, 'type' => PostType::FacebookPhotos]);
        $post->targets()->create(['network' => Network::Instagram, 'type' => $photos === ['one.jpg'] ? PostType::InstagramPhoto : PostType::InstagramCarousel]);
        foreach ($photos as $i => $name) {
            $post->media()->create(['media_item_id' => $this->item($name)->id, 'position' => $i + 1]);
        }

        return $post->fresh();
    }

    private function messages(Post $post): array
    {
        return array_map(fn (Problem $p) => $p->level.': '.$p->message, $this->approval->problems($post));
    }

    private function approve(Post $post): void
    {
        $this->approval->approve($post, $this->brand->approvalChecklist(), 'Owner');
    }

    public function test_good_post_has_no_problems(): void
    {
        $this->assertSame([], $this->messages($this->goodPost()));
    }

    public function test_cannot_approve_with_blocking_problems(): void
    {
        $post = $this->goodPost();
        $post->media()->get()->each->delete();

        $this->expectException(ApprovalRefused::class);
        $this->approve($post->fresh());
    }

    public function test_cannot_approve_without_every_checklist_item(): void
    {
        $post = $this->goodPost();

        try {
            $this->approval->approve($post, array_slice($this->brand->approvalChecklist(), 0, 4), 'Owner');
            $this->fail('Approval should be refused');
        } catch (ApprovalRefused $e) {
            $this->assertStringContainsString('Tick every brand rule', $e->getMessage());
        }
        $this->assertSame(PostState::Draft, $post->fresh()->state);
    }

    public function test_approve_records_who_when_and_checklist(): void
    {
        $post = $this->goodPost();

        $this->approve($post);

        $post->refresh();
        $this->assertSame(PostState::Approved, $post->state);
        $this->assertSame('Owner', $post->approved_by);
        $this->assertNotNull($post->approved_at);
        $this->assertCount(5, $post->checklist);
        $this->assertTrue($post->checklist[0]['ticked']);
        $this->assertSame($this->approval->fingerprint($post), $post->approved_fingerprint);
    }

    public function test_unanswered_ai_people_blocks(): void
    {
        $this->item('one.jpg')->update(['ai_made' => true, 'shows_people' => null]);

        $messages = $this->messages($this->goodPost());

        $this->assertContains("block: Answer 'shows people' for 'one.jpg' in the Library (it is AI-made).", $messages);
    }

    public function test_unconnected_network_blocks(): void
    {
        ConnectedAccount::where('network', Network::Instagram)->delete();

        $this->assertContains('block: Instagram: connect Instagram on the Meta page first.', $this->messages($this->goodPost()));
    }

    public function test_missing_or_past_time_blocks(): void
    {
        $post = $this->goodPost();
        $post->update(['scheduled_at' => CarbonImmutable::now()->subHour()]);
        $this->assertContains('block: The time has passed; pick a time in the future.', $this->messages($post->fresh()));

        $post->update(['scheduled_at' => null]);
        $this->assertContains('block: Pick a time for the post.', $this->messages($post->fresh()));
    }

    public function test_media_problems_name_their_network(): void
    {
        $post = $this->goodPost();
        $post->update(['caption' => implode(' ', array_map(fn ($i) => "#t{$i}", range(1, 31)))]);

        $this->assertContains('block: Instagram: The caption has 31 hashtags; Instagram takes up to 30.', $this->messages($post->fresh()));
    }

    public function test_caption_change_reopens_approval(): void
    {
        $post = $this->goodPost();
        $this->approve($post);

        $post->update(['caption' => 'A different caption.']);
        $reopened = $this->approval->reopenIfChanged($post->fresh(), 'Owner');

        $this->assertTrue($reopened);
        $post->refresh();
        $this->assertSame(PostState::AwaitingApproval, $post->state);
        $this->assertNull($post->approved_at);
        $this->assertNull($post->approved_fingerprint);
    }

    public function test_media_reorder_reopens_approval(): void
    {
        $post = $this->goodPost(['one.jpg', 'two.jpg']);
        $this->approve($post);

        [$first, $second] = $post->media()->get()->all();
        $first->update(['position' => 2]);
        $second->update(['position' => 1]);

        $this->assertTrue($this->approval->reopenIfChanged($post->fresh(), 'Owner'));
    }

    public function test_time_change_keeps_approval(): void
    {
        $post = $this->goodPost();
        $this->approve($post);

        $this->approval->reschedule($post->fresh(), CarbonImmutable::now()->addDays(2), 'Owner');

        $this->assertFalse($this->approval->reopenIfChanged($post->fresh(), 'Owner'));
        $this->assertSame(PostState::Approved, $post->fresh()->state);
    }

    public function test_reschedule_to_past_is_refused(): void
    {
        $post = $this->goodPost();

        $this->expectException(ApprovalRefused::class);
        $this->expectExceptionMessage('Pick a time in the future');
        $this->approval->reschedule($post, CarbonImmutable::now()->subMinute(), 'Owner');
    }

    public function test_every_change_is_in_the_activity_log(): void
    {
        $post = $this->goodPost();

        $this->approval->submit($post, 'Owner');
        $this->approve($post->fresh());
        $this->approval->reschedule($post->fresh(), CarbonImmutable::now()->addDays(3), 'Owner');
        $this->approval->withdraw($post->fresh(), 'Owner', 'changed my mind');

        $this->assertSame(
            ['sent for approval', 'approved', 'time changed', 'approval withdrawn'],
            Activity::where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->orderBy('id')->pluck('action')->all(),
        );
        $this->assertSame(PostState::AwaitingApproval, $post->fresh()->state);
    }

    public function test_linkedin_caption_gets_ai_line_when_ai_applies(): void
    {
        $post = $this->goodPost();
        $linkedin = $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInPhoto]);
        $linkedin->setRelation('post', $post);
        $this->assertSame('Sangli raisins, graded and packed. #raisins', CaptionBuilder::for($linkedin));

        $this->item('one.jpg')->update(['ai_made' => true, 'shows_people' => true]);
        $this->assertSame("Sangli raisins, graded and packed. #raisins\n\n".CaptionBuilder::AI_LINE, CaptionBuilder::for($linkedin->fresh()));
    }

    private function linkedInAccount(?CarbonImmutable $expires = null): ConnectedAccount
    {
        return ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::LinkedInOrganization, 'external_id' => '145339181',
            'name' => 'Moggies International', 'access_token' => 'li-key', 'token_expires_at' => $expires ?? CarbonImmutable::now()->addDays(40)]);
    }

    private function addLinkedIn(Post $post, string $caption = 'LinkedIn words (JNPT).'): PostTarget
    {
        return $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInPhoto, 'caption' => $caption]);
    }

    public function test_approve_linkedin_stamps_only_linkedin(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost();
        $this->approve($post);
        $fingerprint = $post->fresh()->approved_fingerprint;
        $linkedin = $this->addLinkedIn($post->fresh());

        $this->assertFalse($this->approval->linkedInApproved($linkedin->fresh()));
        $this->approval->approveLinkedIn($post->fresh(), $this->brand->approvalChecklist(), 'Owner');

        $linkedin->refresh();
        $this->assertTrue($this->approval->linkedInApproved($linkedin));
        $this->assertSame('Owner', $linkedin->approved_by);
        $this->assertNotNull($linkedin->approved_at);
        $this->assertSame($fingerprint, $post->fresh()->approved_fingerprint);
        $this->assertTrue(Activity::where('action', 'LinkedIn version approved')->exists());
    }

    public function test_approve_linkedin_needs_every_rule_and_an_approved_post(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost();
        $this->addLinkedIn($post);

        try {
            $this->approval->approveLinkedIn($post->fresh(), $this->brand->approvalChecklist(), 'Owner');
            $this->fail('A post that is not approved cannot have its LinkedIn version approved alone.');
        } catch (ApprovalRefused) {
        }
        $this->approve($post->fresh());
        $post->targets()->where('network', Network::LinkedInOrganization)->update(['approved_fingerprint' => null]);

        $this->expectException(ApprovalRefused::class);
        $this->approval->approveLinkedIn($post->fresh(), array_slice($this->brand->approvalChecklist(), 1), 'Owner');
    }

    public function test_changing_linkedin_text_reopens_only_linkedin(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost();
        $linkedin = $this->addLinkedIn($post);
        $this->approve($post->fresh());
        $this->assertTrue($this->approval->linkedInApproved($linkedin->fresh()));

        $linkedin->update(['caption' => 'New LinkedIn words.']);
        $reopened = $this->approval->reopenIfChanged($post->fresh(), 'Owner');

        $this->assertTrue($reopened);
        $this->assertSame(PostState::Approved, $post->fresh()->state);
        $this->assertTrue($this->approval->stillApproved($post->fresh()));
        $linkedin->refresh();
        $this->assertNull($linkedin->approved_fingerprint);
        $this->assertFalse($this->approval->linkedInApproved($linkedin));
        $this->assertTrue(Activity::where('action', 'LinkedIn version changed, waiting for approval')->exists());
    }

    public function test_changing_media_withdraws_whole_post_including_linkedin(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost(['one.jpg', 'two.jpg']);
        $post->targets()->where('network', Network::Instagram)->delete();
        $post->targets()->where('network', Network::FacebookPage)->update(['type' => PostType::FacebookPhotos]);
        $linkedin = $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInDocument, 'title' => 'Steps']);
        $this->approve($post->fresh());
        $this->assertTrue($this->approval->linkedInApproved($linkedin->fresh()));

        [$first, $second] = $post->media()->get()->all();
        $first->update(['position' => 2]);
        $second->update(['position' => 1]);
        $this->assertTrue($this->approval->reopenIfChanged($post->fresh(), 'Owner'));

        $this->assertSame(PostState::AwaitingApproval, $post->fresh()->state);
        $this->assertNull($linkedin->fresh()->approved_fingerprint);
        $this->assertNull($linkedin->fresh()->approved_at);
    }

    public function test_approving_post_also_approves_linkedin_present(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost();
        $linkedin = $this->addLinkedIn($post);

        $this->approve($post->fresh());

        $this->assertNotNull($linkedin->fresh()->approved_fingerprint);
        $this->assertTrue($this->approval->linkedInApproved($linkedin->fresh()));
    }

    public function test_linkedin_only_post_can_be_approved(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost();
        $post->targets()->whereIn('network', [Network::FacebookPage, Network::Instagram])->delete();
        $linkedin = $this->addLinkedIn($post->fresh());

        $this->assertSame([], $this->messages($post->fresh()));
        $this->approve($post->fresh());

        $this->assertSame(PostState::Approved, $post->fresh()->state);
        $this->assertTrue($this->approval->linkedInApproved($linkedin->fresh()));
    }

    public function test_no_network_chosen_blocks(): void
    {
        $post = $this->goodPost();
        $post->targets()->delete();

        $this->assertContains('block: Choose at least one network.', $this->messages($post->fresh()));
    }

    public function test_key_ending_before_post_time_warns(): void
    {
        // Approval refuses past times, so the clock is set to a day before the key and the post it simulates.
        Carbon::setTestNow('2027-01-20 10:00:00');
        CarbonImmutable::setTestNow('2027-01-20 10:00:00');
        $this->linkedInAccount(CarbonImmutable::parse('2027-01-25 10:00:00'));
        $post = $this->goodPost();
        $post->update(['scheduled_at' => CarbonImmutable::parse('2027-01-28 10:00:00')]);
        $this->addLinkedIn($post);

        $messages = $this->messages($post->fresh());

        $this->assertContains('warn: LinkedIn: the LinkedIn key ends on 25 Jan 2027, before this post: reconnect LinkedIn first.', $messages);
        $this->approve($post->fresh());
        $this->assertSame(PostState::Approved, $post->fresh()->state);
    }

    public function test_linkedin_not_connected_blocks(): void
    {
        $post = $this->goodPost();
        $this->addLinkedIn($post);

        $this->assertContains('block: LinkedIn: connect LinkedIn on the LinkedIn page first.', $this->messages($post->fresh()));
    }

    public function test_linkedin_problems_name_linkedin_and_use_the_title(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost(['one.jpg', 'two.jpg']);
        $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInDocument, 'title' => '']);

        $this->assertContains('block: LinkedIn: A LinkedIn document needs a title.', $this->messages($post->fresh()));
    }

    public function test_linkedin_block_does_not_stop_facebook_and_instagram(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost();
        $linkedin = $this->addLinkedIn($post);
        $this->approve($post->fresh());

        $linkedin->update(['caption' => str_repeat('a', 3100)]);
        $this->approval->reopenIfChanged($post->fresh(), 'Owner');

        $this->assertSame(PostState::Approved, $post->fresh()->state);
        $this->assertTrue($this->approval->stillApproved($post->fresh()));
        $this->assertFalse($this->approval->linkedInApproved($linkedin->fresh()));
    }
}
