<?php

namespace Tests\Feature;

use App\Domain\Websites\PostLink;
use App\Enums\Network;
use App\Enums\PickState;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Website;
use App\Models\WebsitePick;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The one-time import of the hand-made picks the websites show today (SM-012, #47). */
class ImportPicksTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
    }

    private function site(string $short): Website
    {
        return $this->brand->websites()->where('short_name', $short)->firstOrFail();
    }

    private function row(string $permalink): NetworkPost
    {
        $id = (string) (++$this->n);

        return NetworkPost::create([
            'brand_id' => $this->brand->id, 'network' => Network::Instagram, 'external_id' => "m{$id}",
            'permalink' => $permalink, 'posted_at' => now()->subDays($this->n), 'kind' => 'reel',
            'caption' => "Network caption {$id} #tag", 'picture_url' => "https://cdn.example/{$id}.jpg", 'ai' => false,
        ]);
    }

    private function file(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'picks');
        file_put_contents($path, json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    public function test_matches_by_short_code_and_sets_details(): void
    {
        $post = $this->row('https://www.instagram.com/p/AbC_1-x/');
        $file = $this->file([[
            'link' => 'https://instagram.com/p/AbC_1-x', 'sites' => ['.com', 'moggies.in'],
            'caption' => 'Our client’s cargo arrived.', 'alt' => 'Map of a container route', 'ai' => true,
        ]]);

        $this->artisan('smm:websites:import-picks', ['file' => $file])
            ->expectsOutputToContain('matched ig-m1 for .com, moggies.in')
            ->assertExitCode(0);

        $post->refresh();
        $this->assertSame('Our client’s cargo arrived.', $post->website_caption);
        $this->assertSame('Map of a container route', $post->alt);
        $this->assertTrue((bool) $post->ai);
        foreach (['.com', 'moggies.in'] as $short) {
            $pick = WebsitePick::where('website_id', $this->site($short)->id)->where('network_post_id', $post->id)->firstOrFail();
            $this->assertTrue((bool) $pick->wanted);
            $this->assertSame(PickState::Waiting, $pick->state);
        }
    }

    public function test_reel_and_p_links_match_same_post(): void
    {
        $post = $this->row('https://www.instagram.com/p/DaQQ41tF_5r/');
        $file = $this->file([[
            'link' => 'https://www.instagram.com/reel/DaQQ41tF_5r/', 'sites' => ['.com'],
            'caption' => 'Reel caption', 'alt' => 'Reel alt', 'ai' => false,
        ]]);

        $this->artisan('smm:websites:import-picks', ['file' => $file])->assertExitCode(0);

        $this->assertTrue((bool) WebsitePick::where('website_id', $this->site('.com')->id)->where('network_post_id', $post->id)->value('wanted'));
        $this->assertSame(0, WebsitePick::where('website_id', $this->site('moggies.in')->id)->count());
    }

    public function test_missing_link_blocks_only_that_site(): void
    {
        $com = $this->row('https://www.instagram.com/p/COM1/');
        $in = $this->row('https://www.instagram.com/reel/IN1/');
        $file = $this->file([
            ['link' => 'https://www.instagram.com/p/COM1/', 'sites' => ['.com'], 'caption' => 'A', 'alt' => 'A alt', 'ai' => false],
            ['link' => 'https://www.instagram.com/reel/IN1/', 'sites' => ['moggies.in'], 'caption' => 'B', 'alt' => 'B alt', 'ai' => false],
            ['link' => 'https://www.instagram.com/reel/GONE1/', 'sites' => ['moggies.in'], 'caption' => 'C', 'alt' => 'C alt', 'ai' => false],
        ]);

        $this->artisan('smm:websites:import-picks', ['file' => $file])
            ->expectsOutputToContain('NOT FOUND https://www.instagram.com/reel/GONE1/')
            ->expectsOutputToContain('Nothing picked for moggies.in: run Refresh from Meta, then import again.')
            ->assertExitCode(1);

        $this->assertTrue((bool) WebsitePick::where('website_id', $this->site('.com')->id)->where('network_post_id', $com->id)->value('wanted'));
        $this->assertSame(0, WebsitePick::where('website_id', $this->site('moggies.in')->id)->count());
        $this->assertNull($in->fresh()->website_caption);
    }

    public function test_rerun_is_idempotent(): void
    {
        $post = $this->row('https://www.instagram.com/p/SAME1/');
        $file = $this->file([[
            'link' => 'https://www.instagram.com/p/SAME1/', 'sites' => ['.com', 'moggies.in'],
            'caption' => 'Same caption', 'alt' => 'Same alt', 'ai' => false,
        ]]);
        $this->artisan('smm:websites:import-picks', ['file' => $file])->assertExitCode(0);
        WebsitePick::query()->update(['state' => PickState::OnSite, 'sent_fingerprint' => 'printed']);
        $before = [
            'activity' => Activity::count(),
            'picks' => WebsitePick::orderBy('id')->get(['id', 'wanted', 'state', 'updated_at'])->toArray(),
            'post' => $post->fresh()->only(['website_caption', 'alt', 'ai']) + ['updated_at' => (string) $post->fresh()->updated_at],
        ];

        $this->artisan('smm:websites:import-picks', ['file' => $file])->assertExitCode(0);

        $this->assertSame($before['activity'], Activity::count());
        $this->assertSame($before['picks'], WebsitePick::orderBy('id')->get(['id', 'wanted', 'state', 'updated_at'])->toArray());
        $this->assertSame($before['post'], $post->fresh()->only(['website_caption', 'alt', 'ai']) + ['updated_at' => (string) $post->fresh()->updated_at]);
    }

    public function test_shipped_file_is_valid(): void
    {
        $entries = json_decode((string) file_get_contents(base_path('docs/website-picks-2026-11-22.json')), true, flags: JSON_THROW_ON_ERROR);
        $count = ['.com' => 0, 'moggies.in' => 0];
        $keys = [];
        foreach ($entries as $entry) {
            $this->assertStringStartsWith('https://www.instagram.com/', $entry['link']);
            $this->assertNotNull($key = PostLink::key($entry['link']));
            $this->assertNotContains($key, $keys, 'a post shown on both sites is one entry');
            $keys[] = $key;
            foreach ($entry['sites'] as $site) {
                $count[$site]++;
            }
            $this->assertGreaterThanOrEqual(1, mb_strlen($entry['caption']));
            $this->assertLessThanOrEqual(600, mb_strlen($entry['caption']));
            $this->assertGreaterThanOrEqual(1, mb_strlen($entry['alt']));
            $this->assertLessThanOrEqual(250, mb_strlen($entry['alt']));
            $this->assertIsBool($entry['ai']);
        }
        // Today's merged hand lists: .com 3 (WEB-130 after 8d3f382), moggies.in 4 (MI-041 after 83c6b06).
        $this->assertSame(['.com' => 3, 'moggies.in' => 4], $count);
    }
}
