<?php

namespace Tests\Feature;

use App\Enums\Network;
use App\Enums\PickState;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Website;
use App\Models\WebsitePick;
use Database\Seeders\BrandSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebsiteModelsTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function brand(): Brand
    {
        return Brand::where('slug', 'moggies-international')->firstOrFail();
    }

    private function row(array $extra = []): NetworkPost
    {
        return NetworkPost::create(array_merge([
            'brand_id' => $this->brand()->id, 'network' => Network::Instagram, 'external_id' => '1789',
            'permalink' => 'https://www.instagram.com/p/AAA/', 'posted_at' => now(), 'kind' => 'photo',
        ], $extra));
    }

    public function test_seeder_adds_both_websites_without_keys(): void
    {
        $sites = $this->brand()->websites()->orderBy('id')->get();

        $this->assertSame(['.com', 'moggies.in'], $sites->pluck('short_name')->all());
        $this->assertSame('https://moggiesinternational.com', $sites[0]->address);
        $this->assertSame('https://moggies.in', $sites[1]->address);
        $this->assertFalse($sites[0]->hasKey());
        $this->assertFalse($sites[1]->hasKey());
    }

    public function test_site_key_is_encrypted_and_hidden(): void
    {
        $site = $this->brand()->websites()->first();
        $site->update(['key' => str_repeat('a', 64)]);

        $raw = DB::table('websites')->where('id', $site->id)->value('key');
        $this->assertNotSame(str_repeat('a', 64), $raw);
        $this->assertTrue($site->fresh()->hasKey());
        $this->assertSame(str_repeat('a', 64), $site->fresh()->key);
        $this->assertArrayNotHasKey('key', $site->fresh()->toArray());
    }

    public function test_site_id_and_listed_scope(): void
    {
        $ig = $this->row();
        $fb = $this->row(['network' => Network::FacebookPage, 'external_id' => '15_22', 'twin_of_id' => $ig->id]);
        $gone = $this->row(['external_id' => '1790', 'gone_at' => now()]);

        $this->assertSame('ig-1789', $ig->siteId());
        $this->assertSame('fb-15_22', $fb->siteId());
        $this->assertSame([$ig->id], NetworkPost::listed()->pluck('id')->all());
        $this->assertNotNull($gone->id);
    }

    public function test_pick_casts_state_and_links(): void
    {
        $site = $this->brand()->websites()->first();
        $pick = WebsitePick::create(['website_id' => $site->id, 'network_post_id' => $this->row()->id, 'wanted' => true, 'state' => PickState::Waiting]);

        $this->assertSame(PickState::Waiting, $pick->fresh()->state);
        $this->assertSame($site->id, $pick->website->id);
        $this->assertSame('ig-1789', $pick->networkPost->siteId());
    }

    public function test_seeder_is_rerunnable(): void
    {
        $this->seed(BrandSeeder::class);

        $this->assertSame(2, $this->brand()->websites()->count());
    }
}
