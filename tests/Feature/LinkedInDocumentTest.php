<?php

namespace Tests\Feature;

use App\Domain\Library\LibraryScanner;
use App\Domain\LinkedIn\LinkedInDocument;
use App\Models\Brand;
use App\Models\MediaItem;
use App\Models\Post;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The LinkedIn document: the post's photos, in order, one photo per page (SM-013 spec §7.4). */
class LinkedInDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smm-lidoc-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/Images');
        foreach (['a.jpg' => [200, 0, 0], 'b.jpg' => [0, 200, 0], 'c.jpg' => [0, 0, 200], 'd.jpg' => [90, 90, 90]] as $name => [$r, $g, $b]) {
            $img = imagecreatetruecolor(1080, 1350);
            imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
            imagejpeg($img, $this->dir.'/Images/'.$name, 80);
        }
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        $this->brand->update(['library_sources' => [$this->dir]]);
        app(LibraryScanner::class)->scan($this->brand->fresh());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory(app('smm.data_dir').DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR.'posts');
        parent::tearDown();
    }

    private function makePost(array $names): Post
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Hi', 'scheduled_at' => CarbonImmutable::now()->addDay()]);
        foreach ($names as $i => $name) {
            $post->media()->create(['media_item_id' => MediaItem::where('relative_path', 'Images/'.$name)->sole()->id, 'position' => $i + 1]);
        }

        return $post->fresh();
    }

    /** @return list<array{0: float, 1: float}> each page's width and height in points */
    private function pages(string $pdf): array
    {
        // Each page object ("/Type /Page", not the "/Pages" tree, which carries a default box) and its own MediaBox.
        preg_match_all('#/Type /Page\s+/Parent \d+ 0 R\s+/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]#', (string) file_get_contents($pdf), $m, PREG_SET_ORDER);

        return array_map(fn (array $x): array => [(float) $x[1], (float) $x[2]], $m);
    }

    public function test_makes_one_page_per_photo_in_order(): void
    {
        $post = $this->makePost(['a.jpg', 'b.jpg', 'c.jpg']);

        $path = LinkedInDocument::for($post);

        $this->assertFileExists($path);
        $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path, length: 5));
        $this->assertSame(app('smm.data_dir').DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR.'posts'.DIRECTORY_SEPARATOR.$post->id, dirname($path));
        $this->assertMatchesRegularExpression('/^linkedin-[0-9a-f]{8}\.pdf$/', basename($path));
        $pages = $this->pages($path);
        $this->assertCount(3, $pages);
        [$w, $h] = $pages[0];
        $this->assertEqualsWithDelta(1080 / 1350, $w / $h, 0.005);
        $this->assertEqualsWithDelta(810.0, $w, 0.5);
        $this->assertSame(3, substr_count((string) file_get_contents($path), '/Subtype /Image'));
    }

    public function test_reuses_existing_pdf_when_media_unchanged(): void
    {
        $post = $this->makePost(['a.jpg', 'b.jpg']);
        $first = LinkedInDocument::for($post);
        touch($first, time() - 3600);
        clearstatcache();
        $before = filemtime($first);

        $second = LinkedInDocument::for($post->fresh());

        clearstatcache();
        $this->assertSame($first, $second);
        $this->assertSame($before, filemtime($second));
    }

    public function test_rebuilds_and_deletes_old_pdf_when_media_change(): void
    {
        $post = $this->makePost(['a.jpg', 'b.jpg']);
        $old = LinkedInDocument::for($post);
        $post->media()->create(['media_item_id' => MediaItem::where('relative_path', 'Images/d.jpg')->sole()->id, 'position' => 3]);

        $new = LinkedInDocument::for($post->fresh());

        $this->assertNotSame($old, $new);
        $this->assertFileDoesNotExist($old);
        $this->assertCount(3, $this->pages($new));
    }

    public function test_order_changes_the_document(): void
    {
        $ab = LinkedInDocument::for($this->makePost(['a.jpg', 'b.jpg']));
        $ba = LinkedInDocument::for($this->makePost(['b.jpg', 'a.jpg']));

        $this->assertNotSame(basename($ab), basename($ba));
    }

    public function test_file_name_is_safe(): void
    {
        $this->assertSame('Ordering raisins 4 steps P08.pdf', LinkedInDocument::fileName('Ordering raisins: 4 steps / P08'));
        $this->assertSame('document.pdf', LinkedInDocument::fileName('  ???  '));
        $this->assertSame(str_repeat('a', 100).'.pdf', LinkedInDocument::fileName(str_repeat('a', 130)));
    }
}
