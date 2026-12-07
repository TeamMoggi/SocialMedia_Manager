<?php

namespace Tests\Feature;

use App\Domain\Meta\MetaError;
use App\Domain\Meta\MetaGraph;
use App\Domain\Websites\NetworkPostSync;
use App\Enums\MediaKind;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\MediaGroup;
use App\Models\MediaItem;
use App\Models\NetworkPost;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NetworkPostSyncTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private const IG = '17841470732347612';

    private const PAGE = '1510742765451658';

    private Brand $brand;

    /** @var array<string, array> path => queued answers */
    private array $graph = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::Instagram, 'external_id' => self::IG, 'name' => '@moggies_international', 'access_token' => 'igtok']);
        ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::FacebookPage, 'external_id' => self::PAGE, 'name' => 'Moggies International', 'access_token' => 'pagetok']);
    }

    private function sync(): NetworkPostSync
    {
        return new NetworkPostSync(new MetaGraph('secret', 'dry-run'));
    }

    /** Fakes Meta: IG media pages in order, FB posts, single reads by id. */
    private ?array $meta = null;

    private function fakeMeta(array $igPages, array $fbPosts = [], array $single = [], ?int $failIgPage = null): void
    {
        // Http::fake stubs stack (the first registered wins), so the stand-in is registered once and reads $this->meta.
        $first = $this->meta === null;
        $this->meta = compact('igPages', 'fbPosts', 'single', 'failIgPage');
        if (! $first) {
            return;
        }
        Http::fake(function (Request $r) {
            ['igPages' => $igPages, 'fbPosts' => $fbPosts, 'single' => $single, 'failIgPage' => $failIgPage] = $this->meta;
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if (str_ends_with($path, '/'.self::IG.'/media')) {
                $page = isset($q['after']) ? (int) substr($q['after'], 1) : 0;
                if ($failIgPage === $page) {
                    return Http::response(['error' => ['message' => 'Service temporarily unavailable', 'code' => 2]], 500);
                }
                $next = $page + 1 < count($igPages) ? ['paging' => ['cursors' => ['after' => 'p'.($page + 1)], 'next' => 'https://graph.facebook.com/next']] : [];

                return Http::response(['data' => $igPages[$page]] + $next);
            }
            if (str_ends_with($path, '/'.self::PAGE.'/posts')) {
                return Http::response(['data' => $fbPosts]);
            }
            $id = basename($path);
            if (isset($single[$id])) {
                return Http::response($single[$id]);
            }

            return Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100, 'error_subcode' => 33]], 400);
        });
    }

    private function ig(string $id, string $type = 'IMAGE', string $product = 'FEED', array $extra = []): array
    {
        return array_merge(['id' => $id, 'timestamp' => '2026-11-13T06:13:00+0000', 'caption' => "Post {$id} #raisins", 'media_type' => $type,
            'media_product_type' => $product, 'permalink' => "https://www.instagram.com/p/C{$id}/", 'media_url' => "https://cdn.example/{$id}.jpg?oh=1"], $extra);
    }

    private function appPost(bool $ai = false): Post
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Raisins', 'state' => PostState::Approved]);
        if ($ai) {
            $group = MediaGroup::firstOrCreate(['brand_id' => $this->brand->id, 'source_root' => 'D:/src', 'folder' => ''], ['name' => 'Top folder']);
            $item = MediaItem::create(['brand_id' => $this->brand->id, 'media_group_id' => $group->id, 'source_root' => 'D:/src',
                'relative_path' => 'x/ai.jpg', 'kind' => MediaKind::Photo, 'bytes' => 10, 'mtime' => 1, 'ai_made' => true, 'shows_people' => true]);
            $media = $post->media()->create(['position' => 1, 'path' => 'p/ai.jpg', 'mime' => 'image/jpeg', 'bytes' => 5]);
            $media->updateQuietly(['media_item_id' => $item->id]);
        }

        return $post;
    }

    private function published(Post $post, Network $network, string $id, string $permalink): PostTarget
    {
        return PostTarget::create(['post_id' => $post->id, 'network' => $network, 'type' => $network === Network::Instagram ? PostType::InstagramPhoto : PostType::FacebookPhotos,
            'state' => TargetState::Published, 'external_id' => $id, 'permalink' => $permalink, 'published_at' => now()]);
    }

    public function test_reads_instagram_pages_and_kinds(): void
    {
        $this->fakeMeta([
            [$this->ig('1'), $this->ig('2', 'CAROUSEL_ALBUM', 'FEED', ['media_url' => null, 'children' => ['data' => [
                ['media_type' => 'VIDEO', 'thumbnail_url' => 'https://cdn.example/2a-thumb.jpg'],
                ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.example/2b.jpg'],
            ]]])],
            [$this->ig('3', 'VIDEO', 'REELS', ['media_url' => 'https://cdn.example/3.mp4', 'thumbnail_url' => 'https://cdn.example/3-cover.jpg', 'permalink' => 'https://www.instagram.com/reel/C3/'])],
        ]);

        $result = $this->sync()->syncBrand($this->brand);

        $this->assertSame(3, $result['new']);
        $rows = NetworkPost::orderBy('external_id')->get()->keyBy('external_id');
        $this->assertSame('photo', $rows['1']->kind);
        $this->assertSame('https://cdn.example/1.jpg?oh=1', $rows['1']->picture_url);
        $this->assertSame('carousel', $rows['2']->kind);
        $this->assertSame('https://cdn.example/2b.jpg', $rows['2']->picture_url);
        $this->assertSame('reel', $rows['3']->kind);
        $this->assertSame('https://cdn.example/3-cover.jpg', $rows['3']->picture_url);
        $this->assertSame('2026-11-13 06:13:00', $rows['1']->posted_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(Network::Instagram, $rows['1']->network);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'access_token=igtok'));
    }

    public function test_reads_facebook_posts_with_page_token(): void
    {
        $this->fakeMeta([[]], [
            ['id' => self::PAGE.'_11', 'created_time' => '2026-12-04T14:30:00+0000', 'message' => 'Guava', 'permalink_url' => 'https://www.facebook.com/'.self::PAGE.'/posts/11', 'full_picture' => 'https://fb.example/11.jpg'],
            ['id' => self::PAGE.'_12', 'created_time' => '2026-11-16T13:45:00+0000', 'permalink_url' => 'https://www.facebook.com/'.self::PAGE.'/posts/12'],
        ]);

        $this->sync()->syncBrand($this->brand);

        $fb = NetworkPost::where('network', Network::FacebookPage)->get()->keyBy('external_id');
        $this->assertSame('photo', $fb[self::PAGE.'_11']->kind);
        $this->assertSame('https://fb.example/11.jpg', $fb[self::PAGE.'_11']->picture_url);
        $this->assertSame('text', $fb[self::PAGE.'_12']->kind);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/posts') && str_contains($r->url(), 'access_token=pagetok'));
    }

    public function test_links_app_target_and_hides_facebook_twin(): void
    {
        $post = $this->appPost();
        $igTarget = $this->published($post, Network::Instagram, '1', 'https://www.instagram.com/p/C1/');
        // Facebook keeps the photo id on the target; the feed lists the post id, matched by its permalink.
        $fbTarget = $this->published($post, Network::FacebookPage, '999', 'https://www.facebook.com/'.self::PAGE.'/posts/11');
        $this->fakeMeta([[$this->ig('1')]], [
            ['id' => self::PAGE.'_11', 'created_time' => '2026-11-13T06:13:00+0000', 'message' => 'Raisins', 'permalink_url' => 'https://www.facebook.com/'.self::PAGE.'/posts/11', 'full_picture' => 'https://fb.example/11.jpg'],
        ]);

        $this->sync()->syncBrand($this->brand);

        $ig = NetworkPost::where('network', Network::Instagram)->firstOrFail();
        $fb = NetworkPost::where('network', Network::FacebookPage)->firstOrFail();
        $this->assertSame($igTarget->id, $ig->post_target_id);
        $this->assertSame($fbTarget->id, $fb->post_target_id);
        $this->assertSame($ig->id, $fb->twin_of_id);
        $this->assertSame([$ig->id], NetworkPost::listed()->pluck('id')->all());
    }

    public function test_ai_copied_once_and_website_fields_kept(): void
    {
        $post = $this->appPost(ai: true);
        $this->published($post, Network::Instagram, '1', 'https://www.instagram.com/p/C1/');
        $this->fakeMeta([[$this->ig('1'), $this->ig('2')]]);
        $this->sync()->syncBrand($this->brand);

        $app = NetworkPost::where('external_id', '1')->firstOrFail();
        $outside = NetworkPost::where('external_id', '2')->firstOrFail();
        $this->assertTrue($app->ai);
        $this->assertFalse($outside->ai);

        $app->update(['ai' => false, 'website_caption' => 'Our raisins', 'alt' => 'A bowl of raisins']);
        $outside->update(['ai' => true]);
        $this->sync()->syncBrand($this->brand);

        $this->assertFalse($app->fresh()->ai);
        $this->assertSame('Our raisins', $app->fresh()->website_caption);
        $this->assertSame('A bowl of raisins', $app->fresh()->alt);
        $this->assertTrue($outside->fresh()->ai);
    }

    public function test_gone_only_after_complete_read(): void
    {
        $this->fakeMeta([[$this->ig('1'), $this->ig('2')]]);
        $this->sync()->syncBrand($this->brand);

        // Page 2 fails: a partial read marks nothing gone.
        $this->fakeMeta([[$this->ig('1')], [$this->ig('5')]], failIgPage: 1);
        try {
            $this->sync()->syncBrand($this->brand);
            $this->fail('expected MetaError');
        } catch (MetaError) {
        }
        $this->assertNull(NetworkPost::where('external_id', '2')->value('gone_at'));

        // A complete read without media 2 marks it gone.
        $this->fakeMeta([[$this->ig('1')]]);
        $result = $this->sync()->syncBrand($this->brand);
        $this->assertSame(1, $result['gone']);
        $this->assertNotNull(NetworkPost::where('external_id', '2')->value('gone_at'));

        // It comes back if Meta returns it again (for example after it was archived and unarchived).
        $this->fakeMeta([[$this->ig('1'), $this->ig('2')]]);
        $this->sync()->syncBrand($this->brand);
        $this->assertNull(NetworkPost::where('external_id', '2')->value('gone_at'));
    }

    /** An empty read (another account connected, a Meta hiccup) must not take every post off both sites. */
    public function test_empty_read_marks_nothing_gone(): void
    {
        $this->fakeMeta([[$this->ig('1'), $this->ig('2')]]);
        $this->sync()->syncBrand($this->brand);

        $this->fakeMeta([[]]);
        $result = $this->sync()->syncBrand($this->brand);

        $this->assertSame(0, $result['gone']);
        $this->assertSame(0, NetworkPost::whereNotNull('gone_at')->count());
    }

    public function test_sync_one_reads_a_just_published_app_post(): void
    {
        $post = $this->appPost();
        $target = $this->published($post, Network::Instagram, '77', 'https://www.instagram.com/p/C77/');
        $this->fakeMeta([[]], [], ['77' => $this->ig('77')]);

        $row = $this->sync()->syncOne($target);

        $this->assertNotNull($row);
        $this->assertSame($target->id, $row->post_target_id);
        $this->assertSame('https://cdn.example/77.jpg?oh=1', $row->picture_url);
    }

    public function test_sync_one_returns_null_when_meta_does_not_have_it_yet(): void
    {
        $target = $this->published($this->appPost(), Network::Instagram, '78', 'https://www.instagram.com/p/C78/');
        $this->fakeMeta([[]]);

        $this->assertNull($this->sync()->syncOne($target));
        $this->assertSame(0, NetworkPost::count());
    }

    public function test_refresh_picture_updates_the_link(): void
    {
        $this->fakeMeta([[$this->ig('1')]], [], ['1' => $this->ig('1', 'IMAGE', 'FEED', ['media_url' => 'https://cdn.example/1.jpg?oh=2'])]);
        $this->sync()->syncBrand($this->brand);
        $row = NetworkPost::firstOrFail();

        $this->sync()->refreshPicture($row);

        $this->assertSame('https://cdn.example/1.jpg?oh=2', $row->fresh()->picture_url);
    }
}
