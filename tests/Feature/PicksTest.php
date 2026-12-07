<?php

namespace Tests\Feature;

use App\Domain\Posts\Approval;
use App\Domain\Websites\Picks;
use App\Domain\Websites\SitePayload;
use App\Enums\Network;
use App\Enums\PickState;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Website;
use App\Models\WebsitePick;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PicksTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
    }

    private function site(string $short): Website
    {
        return $this->brand->websites()->where('short_name', $short)->firstOrFail();
    }

    private function row(array $extra = []): NetworkPost
    {
        return NetworkPost::create(array_merge([
            'brand_id' => $this->brand->id, 'network' => Network::Instagram, 'external_id' => (string) random_int(1000, 999999),
            'permalink' => 'https://www.instagram.com/p/AAA/', 'posted_at' => now(), 'kind' => 'photo', 'caption' => 'Raisins #r',
            'picture_url' => 'https://cdn.example/a.jpg', 'ai' => false,
        ], $extra));
    }

    private function appPost(): Post
    {
        return Post::create(['brand_id' => $this->brand->id, 'caption' => 'Raisins', 'state' => PostState::Approved]);
    }

    private function target(Post $post, Network $network, string $id): PostTarget
    {
        return PostTarget::create(['post_id' => $post->id, 'network' => $network,
            'type' => $network === Network::Instagram ? PostType::InstagramPhoto : PostType::FacebookPhotos,
            'state' => TargetState::Published, 'external_id' => $id, 'permalink' => 'https://x/'.$id]);
    }

    public function test_nothing_is_ticked_by_default(): void
    {
        $row = $this->row();

        $this->assertSame(0, WebsitePick::count());
        $this->assertSame('Not on a website', Picks::stateLine($row));
    }

    public function test_tick_untick_states(): void
    {
        $row = $this->row();

        $pick = Picks::set($row, $this->site('.com'), true, 'owner');
        $this->assertTrue($pick->wanted);
        $this->assertSame(PickState::Waiting, $pick->state);
        $this->assertSame(1, Activity::where('action', 'website.pick')->count());

        $pick = Picks::set($row, $this->site('.com'), false, 'owner');
        $this->assertFalse($pick->wanted);
        $this->assertSame(PickState::Off, $pick->state);
        $this->assertSame(1, Activity::where('action', 'website.unpick')->count());
        $this->assertSame(1, WebsitePick::count());
    }

    public function test_untick_after_sent_becomes_removing(): void
    {
        $row = $this->row();
        $pick = Picks::set($row, $this->site('.com'), true, 'owner');
        $pick->update(['state' => PickState::OnSite, 'sent_at' => now(), 'sent_fingerprint' => SitePayload::fingerprint($row)]);

        $this->assertSame(PickState::Removing, Picks::set($row, $this->site('.com'), false, 'owner')->state);
    }

    public function test_details_change_requeues_only_wanted_sent_picks(): void
    {
        $row = $this->row();
        $com = Picks::set($row, $this->site('.com'), true, 'owner');
        $com->update(['state' => PickState::OnSite, 'sent_at' => now(), 'sent_fingerprint' => SitePayload::fingerprint($row)]);
        $in = Picks::set($row, $this->site('moggies.in'), false, 'owner');

        Picks::details($row, 'Our raisins', ' Raisins in a bowl ', true, 'owner');

        $row->refresh();
        $this->assertSame('Our raisins', $row->website_caption);
        $this->assertSame('Raisins in a bowl', $row->alt);
        $this->assertTrue($row->ai);
        $this->assertSame(PickState::Waiting, $com->fresh()->state);
        $this->assertSame(PickState::Off, $in->fresh()->state);

        // Saving the same details again does not send again.
        $com->fresh()->update(['state' => PickState::OnSite, 'sent_fingerprint' => SitePayload::fingerprint($row)]);
        Picks::details($row, 'Our raisins', 'Raisins in a bowl', true, 'owner');
        $this->assertSame(PickState::OnSite, $com->fresh()->state);
    }

    public function test_empty_details_fall_back_to_defaults(): void
    {
        $row = $this->row(['website_caption' => 'x', 'alt' => 'y']);

        Picks::details($row, '  ', '', false, 'owner');

        $this->assertNull($row->fresh()->website_caption);
        $this->assertNull($row->fresh()->alt);
    }

    public function test_post_picks_adopted_by_instagram_row_not_facebook_twin(): void
    {
        $post = $this->appPost();
        $post->update(['website_caption' => 'Website words', 'website_alt' => 'A picture', 'website_ai' => true]);
        Picks::setForPost($post, [$this->site('moggies.in')->id], 'owner');
        $this->assertSame(2, WebsitePick::whereNotNull('post_id')->count());
        $this->assertSame('moggies.in waiting', Picks::stateLine($post));

        $this->assertSame(0, Picks::adopt($this->brand));

        $ig = $this->row(['post_target_id' => $this->target($post, Network::Instagram, '1')->id]);
        $this->row(['network' => Network::FacebookPage, 'external_id' => '15_1', 'post_target_id' => $this->target($post, Network::FacebookPage, '15_1')->id, 'twin_of_id' => $ig->id]);

        $this->assertSame(2, Picks::adopt($this->brand));

        $picks = WebsitePick::with('website')->get()->keyBy(fn (WebsitePick $p) => $p->website->short_name);
        $this->assertSame($ig->id, $picks['moggies.in']->network_post_id);
        $this->assertNull($picks['moggies.in']->post_id);
        $this->assertTrue($picks['moggies.in']->wanted);
        $this->assertFalse($picks['.com']->wanted);
        $this->assertSame('Website words', $ig->fresh()->website_caption);
        $this->assertSame('A picture', $ig->fresh()->alt);
        $this->assertTrue($ig->fresh()->ai);
        $this->assertSame('moggies.in waiting', Picks::stateLine($post->fresh()));
    }

    /** Facebook can publish first (it publishes its own scheduled copy); the pick waits for the Instagram row. */
    public function test_facebook_published_first_waits_for_instagram(): void
    {
        $post = $this->appPost();
        Picks::setForPost($post, [$this->site('.com')->id], 'owner');
        $ig = $this->target($post, Network::Instagram, '1');
        $ig->update(['state' => TargetState::Queued]);
        $fb = $this->row(['network' => Network::FacebookPage, 'external_id' => '15_1', 'post_target_id' => $this->target($post, Network::FacebookPage, '15_1')->id]);

        $this->assertNull(Picks::liveRow($post));
        $this->assertSame(0, Picks::adopt($this->brand));

        // Instagram failed for good: the Facebook row is the live row after all.
        $ig->update(['state' => TargetState::Failed]);
        $this->assertSame($fb->id, Picks::liveRow($post->fresh())?->id);
        $this->assertSame(2, Picks::adopt($this->brand));
    }

    public function test_adopt_keeps_website_details_already_on_the_row(): void
    {
        $post = $this->appPost();
        $post->update(['website_caption' => 'From the post']);
        Picks::setForPost($post, [$this->site('.com')->id], 'owner');
        $this->row(['post_target_id' => $this->target($post, Network::Instagram, '1')->id, 'website_caption' => 'Owner edited on the row']);

        Picks::adopt($this->brand);

        $this->assertSame('Owner edited on the row', NetworkPost::firstOrFail()->website_caption);
    }

    public function test_website_fields_do_not_reopen_approval(): void
    {
        $post = $this->appPost();
        $before = app(Approval::class)->fingerprint($post);

        Picks::setForPost($post, [$this->site('.com')->id], 'owner');
        $post->update(['website_caption' => 'Different words', 'website_alt' => 'x', 'website_ai' => true]);

        $this->assertSame($before, app(Approval::class)->fingerprint($post->fresh()));
        $this->assertSame(PostState::Approved, $post->fresh()->state);
    }

    public function test_state_line_wording(): void
    {
        $row = $this->row();
        Picks::set($row, $this->site('.com'), true, 'owner')->update(['state' => PickState::OnSite, 'sent_at' => now()]);
        Picks::set($row, $this->site('moggies.in'), true, 'owner')->update(['state' => PickState::Failed, 'last_error' => 'moggies.in had a problem (500); it will be tried again.']);

        $this->assertSame('On .com ✓ · moggies.in failed: moggies.in had a problem (500); it will be tried again.', Picks::stateLine($row));

        Picks::set($row, $this->site('.com'), false, 'owner');
        $this->assertStringStartsWith('.com being taken off', Picks::stateLine($row));
    }
}
