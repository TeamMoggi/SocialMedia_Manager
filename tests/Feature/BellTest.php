<?php

namespace Tests\Feature;

use App\Domain\Meta\MetaCredentials;
use App\Domain\Publishing\Notifier;
use App\Enums\Network;
use App\Enums\PostType;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The bell must get its notices at once. The App's .env says QUEUE_CONNECTION=database and nothing in the App works
 * through that queue, so a queued notice never reached the bell (found 11 Dec 2026: 14 notices waiting, none delivered).
 * These tests run with the App's own queue setting instead of the test suite's "sync".
 */
class BellTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
    }

    private function owner(): User
    {
        return User::where('email', User::LOCAL_OWNER_EMAIL)->firstOrFail();
    }

    public function test_a_published_post_reaches_the_bell_without_a_queue_worker(): void
    {
        $post = Post::create(['brand_id' => $this->brand->id, 'caption' => 'Raisins from India']);
        $target = PostTarget::create(['post_id' => $post->id, 'network' => Network::Instagram, 'type' => PostType::InstagramCarousel]);

        app(Notifier::class)->published($target, 'Instagram: published. https://www.instagram.com/p/x/');

        $this->assertSame(1, $this->owner()->notifications()->count());
        $this->assertStringContainsString('Post published', json_encode($this->owner()->notifications()->first()->data));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_key_warning_from_the_daily_check_reaches_the_bell_without_a_queue_worker(): void
    {
        MetaCredentials::saveAppSecret('2181731786035384', 'app-secret-value');
        MetaCredentials::saveKey($this->brand, 'EAAkey123');
        ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::FacebookPage, 'external_id' => '1510742765451658', 'name' => 'Moggies International', 'access_token' => 'page-tok']);
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => ['app_id' => '2181731786035384', 'is_valid' => false]])]);

        $this->artisan('smm:check-accounts')->assertExitCode(0);

        $this->assertSame(1, $this->owner()->notifications()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_no_code_sends_bell_notices_through_the_queue(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && str_contains(file_get_contents($file->getPathname()), '->sendToDatabase(')) {
                $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }

        $this->assertSame([], $offenders, 'Use App\Support\Bell::send(): Filament\'s sendToDatabase() queues the notice, and the App has no queue worker.');
    }
}
