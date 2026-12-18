<?php

namespace Tests\Feature;

use App\Domain\Library\LibraryScanner;
use App\Domain\Posts\Approval;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Filament\Resources\Posts\Pages\CreatePost;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Filament\Resources\Posts\PostResource;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\MediaItem;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class ComposerTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    private string $dir;

    private ConnectedAccount $facebook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('email', User::LOCAL_OWNER_EMAIL)->firstOrFail());
        Filament::setCurrentPanel('app');
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        Filament::setTenant($this->brand);

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smm-composer-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/Images');
        foreach (['one.jpg', 'two.jpg'] as $name) {
            imagejpeg(imagecreatetruecolor(1080, 1080), $this->dir.'/Images/'.$name, 85);
        }
        $this->brand->update(['library_sources' => [$this->dir]]);
        app(LibraryScanner::class)->scan($this->brand->fresh());
        $this->facebook = ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::FacebookPage,
            'external_id' => '1510742765451658', 'name' => 'Moggies International', 'access_token' => 'page-token']);
        ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::Instagram,
            'external_id' => '17841470732347612', 'name' => 'moggies_international', 'access_token' => 'page-token']);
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

    private function goodPost(string $caption = 'Sangli raisins, graded and packed.'): Post
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => $caption, 'scheduled_at' => CarbonImmutable::now()->addDay()]);
        $post->targets()->create(['network' => Network::FacebookPage, 'type' => PostType::FacebookPhotos]);
        $post->targets()->create(['network' => Network::Instagram, 'type' => PostType::InstagramPhoto]);
        $post->media()->create(['media_item_id' => $this->item('one.jpg')->id, 'position' => 1]);

        return $post->fresh();
    }

    public function test_create_post_with_facebook_and_instagram_versions(): void
    {
        // The form refuses a time in the past, so the clock is set before the chosen time.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'));
        Livewire::test(CreatePost::class)
            ->fillForm([
                'caption' => 'Sangli raisins, graded and packed.',
                'scheduled_at' => '2026-12-04 12:30:00',
                'fb_on' => true, 'fb_type' => 'facebook_photos',
                'ig_on' => true, 'ig_type' => 'instagram_photo', 'ig_caption' => 'Raisins for Instagram.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = Post::sole();
        $this->assertSame($this->brand->id, $post->brand_id);
        $this->assertSame('2026-12-04 07:00:00', $post->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(PostState::Draft, $post->state);
        $facebook = $post->target(Network::FacebookPage);
        $this->assertSame(PostType::FacebookPhotos, $facebook->type);
        $this->assertSame($this->facebook->id, $facebook->connected_account_id);
        $this->assertNull($facebook->caption);
        $this->assertSame('Raisins for Instagram.', $post->target(Network::Instagram)->caption);
    }

    public function test_media_repeater_copies_files_in_order(): void
    {
        Livewire::test(CreatePost::class)
            ->fillForm([
                'caption' => 'Two photos.',
                'ig_on' => true, 'ig_type' => 'instagram_carousel',
                'media' => [['media_item_id' => $this->item('one.jpg')->id], ['media_item_id' => $this->item('two.jpg')->id]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $media = Post::sole()->media()->get();
        $this->assertSame([$this->item('one.jpg')->id, $this->item('two.jpg')->id], $media->pluck('media_item_id')->all());
        $this->assertSame([1, 2], $media->pluck('position')->all());
        $this->assertFileExists($media[1]->fullPath());
    }

    public function test_preview_shows_final_caption_ai_line_and_problems(): void
    {
        $this->item('one.jpg')->update(['ai_made' => true, 'shows_people' => true]);
        $post = $this->goodPost('Raisins '.implode(' ', array_map(fn ($i) => "#t{$i}", range(1, 31))));

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->assertSee('Visuals made with AI')
            ->assertSee("Instagram's AI label will be added", escape: false)
            ->assertSee('The caption has 31 hashtags');
    }

    public function test_approve_action_disabled_while_blocking_problems(): void
    {
        $post = $this->goodPost();
        $post->media()->get()->each->delete();

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->assertActionDisabled('approve');
    }

    public function test_approve_requires_every_checklist_item(): void
    {
        $post = $this->goodPost();
        $rules = $this->brand->approvalChecklist();

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->callAction('approve', data: ['ticked' => array_slice($rules, 0, 4)])
            ->assertHasActionErrors(['ticked']);
        $this->assertSame(PostState::Draft, $post->fresh()->state);

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->callAction('approve', data: ['ticked' => $rules])
            ->assertHasNoActionErrors();
        $this->assertSame(PostState::Approved, $post->fresh()->state);
    }

    public function test_editing_caption_of_approved_post_sends_it_back(): void
    {
        $post = $this->goodPost();
        app(Approval::class)->approve($post, $this->brand->approvalChecklist(), 'Owner');

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->fillForm(['caption' => 'New words for the post.'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('The post changed, so it needs your approval again');

        $this->assertSame(PostState::AwaitingApproval, $post->fresh()->state);
    }

    public function test_saving_unchanged_approved_post_keeps_approval(): void
    {
        $post = $this->goodPost();
        app(Approval::class)->approve($post, $this->brand->approvalChecklist(), 'Owner');

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(PostState::Approved, $post->fresh()->state);
    }

    public function test_other_brand_posts_are_not_listed_or_opened(): void
    {
        $mine = $this->goodPost();
        $other = Brand::create(['name' => 'Other business']);
        $theirs = Post::create(['brand_id' => $other->id, 'caption' => 'Not yours']);

        // Real requests, as in the browser: Filament adds its brand filter when the panel starts for a request.
        $this->get(PostResource::getUrl('index', ['tenant' => $this->brand]))
            ->assertOk()
            ->assertSee('Sangli raisins, graded and packed.')
            ->assertDontSee('Not yours');
        $this->get(PostResource::getUrl('edit', ['record' => $theirs, 'tenant' => $this->brand]))->assertNotFound();
        $this->get(PostResource::getUrl('edit', ['record' => $mine, 'tenant' => $this->brand]))->assertOk();
    }

    public function test_list_shows_brand_time_and_state(): void
    {
        $post = $this->goodPost();
        $post->update(['scheduled_at' => CarbonImmutable::parse('2026-12-04 06:00:00', 'UTC')]);

        Livewire::test(ListPosts::class)
            ->assertCanSeeTableRecords([$post])
            ->assertSee('Fri 4 Dec 2026, 11:30')
            ->assertSee('Draft');
    }

    /** @param  list<TargetState>  $states  one per network version (Facebook, Instagram) */
    private function postWithTargets(string $caption, PostState $state, array $states): Post
    {
        $post = $this->goodPost($caption);
        // Straight to the database: no approval or sending code runs, only the list is under test.
        Post::whereKey($post->id)->update(['state' => $state->value]);
        foreach ($post->targets()->orderBy('id')->get() as $i => $target) {
            PostTarget::whereKey($target->id)->update(['state' => $states[$i]->value]);
        }

        return $post->fresh();
    }

    public function test_posted_filter_lists_posts_sent_on_every_network(): void
    {
        $posted = $this->postWithTargets('All sent', PostState::Approved, [TargetState::Published, TargetState::Published]);
        $partly = $this->postWithTargets('Half sent', PostState::Approved, [TargetState::Published, TargetState::Waiting]);
        $queued = $this->postWithTargets('Not sent yet', PostState::Approved, [TargetState::HandedToFacebook, TargetState::Waiting]);
        $waiting = $this->postWithTargets('Needs approval', PostState::AwaitingApproval, [TargetState::Waiting, TargetState::Waiting]);

        Livewire::test(ListPosts::class)
            ->filterTable('state', 'posted')
            ->assertCanSeeTableRecords([$posted])
            ->assertCanNotSeeTableRecords([$partly, $queued, $waiting]);

        // Approved now means approved and still to go out somewhere, so the two filters do not overlap.
        Livewire::test(ListPosts::class)
            ->filterTable('state', 'approved')
            ->assertCanSeeTableRecords([$partly, $queued])
            ->assertCanNotSeeTableRecords([$posted, $waiting]);

        Livewire::test(ListPosts::class)
            ->filterTable('state', 'awaiting_approval')
            ->assertCanSeeTableRecords([$waiting])
            ->assertCanNotSeeTableRecords([$posted, $partly, $queued]);
    }

    public function test_list_shows_posted_and_no_red_checks_for_a_sent_post(): void
    {
        $posted = $this->postWithTargets('All sent', PostState::Approved, [TargetState::Published, TargetState::Published]);
        Post::whereKey($posted->id)->update(['scheduled_at' => CarbonImmutable::now()->subDay()]);
        $posted = $posted->fresh();

        Livewire::test(ListPosts::class)
            ->assertTableColumnFormattedStateSet('state', 'Posted', $posted)
            ->assertTableColumnStateSet('red_checks', 0, $posted);
    }

    public function test_post_is_posted_only_when_every_network_is_published(): void
    {
        $this->assertTrue($this->postWithTargets('a', PostState::Approved, [TargetState::Published, TargetState::Published])->isPosted());
        $this->assertFalse($this->postWithTargets('b', PostState::Approved, [TargetState::Published, TargetState::Missed])->isPosted());
        $this->assertFalse($this->postWithTargets('c', PostState::Draft, [TargetState::Waiting, TargetState::Waiting])->isPosted());
        $this->assertFalse(Post::create(['brand_id' => $this->brand->id, 'caption' => 'no networks', 'state' => PostState::Approved])->isPosted());
    }

    private function linkedInAccount(): ConnectedAccount
    {
        return ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::LinkedInOrganization, 'external_id' => '145339181',
            'name' => 'Moggies International', 'access_token' => 'li-key', 'token_expires_at' => CarbonImmutable::now()->addDays(40)]);
    }

    private function approvedPost(): Post
    {
        $post = $this->goodPost();
        app(Approval::class)->approve($post, $this->brand->approvalChecklist(), 'Owner');

        return $post->fresh();
    }

    public function test_composer_saves_linkedin_document_with_title(): void
    {
        $account = $this->linkedInAccount();

        Livewire::test(CreatePost::class)
            ->fillForm([
                'caption' => 'Two photos.',
                'media' => [['media_item_id' => $this->item('one.jpg')->id], ['media_item_id' => $this->item('two.jpg')->id]],
                'li_on' => true, 'li_type' => 'linkedin_document', 'li_title' => 'Ordering raisins: 4 steps', 'li_caption' => 'Port: Nhava Sheva (JNPT).',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $linkedin = Post::sole()->target(Network::LinkedInOrganization);
        $this->assertSame(PostType::LinkedInDocument, $linkedin->type);
        $this->assertSame('Ordering raisins: 4 steps', $linkedin->title);
        $this->assertSame('Port: Nhava Sheva (JNPT).', $linkedin->caption);
        $this->assertSame($account->id, $linkedin->connected_account_id);
    }

    public function test_linkedin_defaults_to_document_for_carousel(): void
    {
        $this->linkedInAccount();

        Livewire::test(CreatePost::class)
            ->fillForm(['media' => [['media_item_id' => $this->item('one.jpg')->id], ['media_item_id' => $this->item('two.jpg')->id]]])
            ->fillForm(['li_on' => true])
            ->assertFormSet(['li_type' => 'linkedin_document']);
        Livewire::test(CreatePost::class)
            ->fillForm(['media' => [['media_item_id' => $this->item('one.jpg')->id]]])
            ->fillForm(['li_on' => true])
            ->assertFormSet(['li_type' => 'linkedin_photo']);
        Livewire::test(CreatePost::class)
            ->fillForm(['li_on' => true])
            ->assertFormSet(['li_type' => 'linkedin_text']);
    }

    public function test_linkedin_toggle_disabled_when_not_connected(): void
    {
        Livewire::test(CreatePost::class)
            ->assertFormFieldDisabled('li_on')
            ->assertSee('Connect LinkedIn on the LinkedIn page first');
        $this->linkedInAccount();
        Livewire::test(CreatePost::class)
            ->assertFormFieldEnabled('li_on');
    }

    public function test_approve_linkedin_action_visible_only_when_waiting(): void
    {
        $this->linkedInAccount();
        $draft = $this->goodPost();
        $draft->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInPhoto]);
        Livewire::test(EditPost::class, ['record' => $draft->getRouteKey()])->assertActionHidden('approveLinkedIn');

        $post = $this->approvedPost();
        $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInPhoto, 'caption' => 'For LinkedIn (JNPT).']);
        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->assertActionVisible('approveLinkedIn')
            ->assertSee('LinkedIn · Photo')
            ->assertSee('For LinkedIn (JNPT).')
            ->assertSee('waiting for approval')
            ->callAction('approveLinkedIn', data: ['ticked' => $this->brand->approvalChecklist()])
            ->assertHasNoActionErrors();

        $this->assertTrue(app(Approval::class)->linkedInApproved($post->fresh()->target(Network::LinkedInOrganization)));
        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])->assertActionHidden('approveLinkedIn');
    }

    public function test_preview_shows_linkedin_document_pages(): void
    {
        $this->linkedInAccount();
        $post = $this->goodPost();
        $post->media()->create(['media_item_id' => $this->item('two.jpg')->id, 'position' => 2]);
        $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInDocument, 'title' => 'Raisins']);

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->assertSee('2 pages')
            ->assertSee('Document title: Raisins');
    }

    public function test_adding_linkedin_on_edit_keeps_post_approved(): void
    {
        $this->linkedInAccount();
        $post = $this->approvedPost();

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->fillForm(['li_on' => true, 'li_type' => 'linkedin_photo', 'li_caption' => 'For LinkedIn.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $post->refresh();
        $this->assertSame(PostState::Approved, $post->state);
        $this->assertNotNull($post->target(Network::LinkedInOrganization));
        $this->assertTrue(Activity::where('action', 'LinkedIn version added, waiting for approval')->exists());

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->fillForm(['li_on' => false])
            ->call('save');
        $this->assertNull($post->fresh()->target(Network::LinkedInOrganization));
        $this->assertSame(PostState::Approved, $post->fresh()->state);
        $this->assertTrue(Activity::where('action', 'LinkedIn version removed')->exists());
    }

    public function test_post_list_marks_linkedin_waiting(): void
    {
        $this->linkedInAccount();
        $post = $this->approvedPost();
        $post->targets()->create(['network' => Network::LinkedInOrganization, 'type' => PostType::LinkedInPhoto]);

        $this->assertSame(['Facebook', 'Instagram', 'LinkedIn: waiting for approval'], PostResource::sendingSummary($post->fresh()));
    }
}
