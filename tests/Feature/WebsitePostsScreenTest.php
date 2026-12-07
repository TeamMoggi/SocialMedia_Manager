<?php

namespace Tests\Feature;

use App\Domain\Posts\Approval;
use App\Domain\Websites\Picks;
use App\Enums\Network;
use App\Enums\PickState;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Filament\Resources\NetworkPosts\Pages\ListNetworkPosts;
use App\Filament\Resources\Posts\Pages\CreatePost;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsitePick;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WebsitePostsScreenTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('email', User::LOCAL_OWNER_EMAIL)->firstOrFail());
        Filament::setCurrentPanel('app');
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        Filament::setTenant($this->brand);
    }

    private function site(string $short): Website
    {
        return $this->brand->websites()->where('short_name', $short)->firstOrFail();
    }

    private function row(array $extra = [], ?Brand $brand = null): NetworkPost
    {
        $id = (string) (++$this->n);

        return NetworkPost::create(array_merge([
            'brand_id' => ($brand ?? $this->brand)->id, 'network' => Network::Instagram, 'external_id' => "m{$id}",
            'permalink' => "https://www.instagram.com/p/C{$id}/", 'posted_at' => now()->subDays($this->n), 'kind' => 'photo',
            'caption' => "Caption number {$id} about raisins. More text. #raisins", 'picture_url' => "https://cdn.example/{$id}.jpg", 'ai' => false,
        ], $extra));
    }

    public function test_list_shows_only_listed_rows_of_this_brand(): void
    {
        $ig = $this->row(['caption' => 'Shown Instagram post']);
        $this->row(['network' => Network::FacebookPage, 'caption' => 'Hidden facebook twin', 'twin_of_id' => $ig->id]);
        $this->row(['caption' => 'Deleted post', 'gone_at' => now()]);
        $other = Brand::create(['name' => 'Other brand']);
        $this->row(['caption' => 'Other brands post'], $other);

        $this->get('/moggies-international/website-posts')
            ->assertOk()
            ->assertSee('Website posts')
            ->assertSee('Shown Instagram post')
            ->assertDontSee('Hidden facebook twin')
            ->assertDontSee('Deleted post')
            ->assertDontSee('Other brands post');
    }

    public function test_toggling_a_site_creates_waiting_pick(): void
    {
        $row = $this->row();
        $site = $this->site('.com');

        Livewire::test(ListNetworkPosts::class)->call('updateTableColumnState', 'site_'.$site->id, (string) $row->id, true);

        $pick = WebsitePick::where('website_id', $site->id)->where('network_post_id', $row->id)->firstOrFail();
        $this->assertTrue($pick->wanted);
        $this->assertSame(PickState::Waiting, $pick->state);

        Livewire::test(ListNetworkPosts::class)->call('updateTableColumnState', 'site_'.$site->id, (string) $row->id, false);
        $this->assertFalse($pick->fresh()->wanted);
    }

    public function test_details_action_prefills_cleaned_caption_and_saves(): void
    {
        $row = $this->row(['caption' => "Golden raisins from Sangli.  Sorted by hand. #raisins #export"]);

        Livewire::test(ListNetworkPosts::class)
            ->mountTableAction('websiteDetails', $row)
            ->assertTableActionDataSet(['website_caption' => 'Golden raisins from Sangli. Sorted by hand.', 'alt' => 'Moggies International post: Golden raisins from Sangli.'])
            ->setTableActionData(['website_caption' => 'Our golden raisins', 'alt' => 'Golden raisins in a bowl', 'ai' => true])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $row->refresh();
        $this->assertSame('Our golden raisins', $row->website_caption);
        $this->assertSame('Golden raisins in a bowl', $row->alt);
        $this->assertTrue($row->ai);
    }

    public function test_row_without_picture_cannot_be_ticked(): void
    {
        $row = $this->row(['picture_url' => null, 'kind' => 'text', 'caption' => 'Text only post']);
        $site = $this->site('.com');

        Livewire::test(ListNetworkPosts::class)
            ->assertSee('no picture from Meta')
            ->call('updateTableColumnState', 'site_'.$site->id, (string) $row->id, true);

        $this->assertSame(0, WebsitePick::count());
    }

    public function test_over_30_note_shown(): void
    {
        $site = $this->site('.com');
        for ($i = 0; $i < 31; $i++) {
            Picks::set($this->row(), $site, true, 'owner');
        }

        Livewire::test(ListNetworkPosts::class)->assertSee('keeps the newest 30');
    }

    public function test_post_page_action_works_on_published_post_without_reopening_approval(): void
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Raisins', 'state' => PostState::Approved, 'scheduled_at' => now()->subDay()]);
        $target = PostTarget::create(['post_id' => $post->id, 'network' => Network::Instagram, 'type' => PostType::InstagramPhoto,
            'state' => TargetState::Published, 'external_id' => 'live1', 'permalink' => 'https://www.instagram.com/p/Clive1/']);
        $row = $this->row(['post_target_id' => $target->id]);
        $fingerprint = app(Approval::class)->fingerprint($post);

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->callAction('showOnWebsite', data: ['websites' => [$this->site('moggies.in')->id], 'website_caption' => 'For moggies.in', 'website_alt' => 'A picture', 'website_ai' => false])
            ->assertHasNoActionErrors();

        $pick = WebsitePick::where('network_post_id', $row->id)->where('website_id', $this->site('moggies.in')->id)->firstOrFail();
        $this->assertTrue($pick->wanted);
        $this->assertSame('For moggies.in', $row->fresh()->website_caption);
        $this->assertSame($fingerprint, app(Approval::class)->fingerprint($post->fresh()));
        $this->assertSame(PostState::Approved, $post->fresh()->state);
    }

    public function test_post_page_action_on_a_post_not_live_yet_stores_post_picks(): void
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Raisins', 'state' => PostState::Draft]);

        Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
            ->callAction('showOnWebsite', data: ['websites' => [$this->site('.com')->id], 'website_caption' => 'Soon', 'website_alt' => '', 'website_ai' => false])
            ->assertHasNoActionErrors();

        $this->assertTrue(WebsitePick::where('post_id', $post->id)->where('website_id', $this->site('.com')->id)->value('wanted'));
        $this->assertSame('Soon', $post->fresh()->website_caption);
        $this->assertSame('.com waiting', Picks::stateLine($post->fresh()));
    }

    public function test_composer_section_saves_post_picks(): void
    {
        Livewire::test(CreatePost::class)
            ->fillForm([
                'caption' => 'New raisin post',
                'website_ids' => [$this->site('.com')->id],
                'website_caption' => 'Website words',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = Post::where('caption', 'New raisin post')->firstOrFail();
        $this->assertSame('Website words', $post->website_caption);
        $this->assertTrue(WebsitePick::where('post_id', $post->id)->where('website_id', $this->site('.com')->id)->value('wanted'));
        $this->assertFalse(WebsitePick::where('post_id', $post->id)->where('website_id', $this->site('moggies.in')->id)->value('wanted'));
    }
}
