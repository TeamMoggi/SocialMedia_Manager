<?php

namespace Tests\Feature;

use App\Domain\Meta\MetaGraph;
use App\Domain\Publishing\Publisher;
use App\Domain\Websites\NetworkPostSync;
use App\Models\NetworkPost;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use App\Enums\AccountStatus;
use App\Enums\Network;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyCommandTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_daily_runs_the_other_jobs_when_one_fails(): void
    {
        // Something unexpected in the Meta part must not stop the backup and the "daily jobs ran" record.
        app()->bind(MetaGraph::class, fn () => throw new \RuntimeException('Unexpected Meta trouble'));

        $this->artisan('smm:daily')
            ->expectsOutputToContain('Unexpected Meta trouble')
            ->expectsOutputToContain('Set a backup password in the app first')
            ->assertExitCode(0);

        $this->assertNotNull(Setting::get('heartbeat_at'));
        $this->assertNotNull(Setting::get('last_backup_error'));
    }

    public function test_daily_checks_accounts_and_records_heartbeat_even_without_backup_password(): void
    {
        // Run at 11:23 (after a missed 09:00): the jobs must run anyway, not only at their exact minute.
        $this->travelTo(CarbonImmutable::parse('2026-11-14 05:53:00', 'UTC'));
        $account = ConnectedAccount::create([
            'brand_id' => Brand::firstOrFail()->id,
            'network' => Network::Instagram,
            'external_id' => 'moggies_international',
            'name' => 'moggies_international',
            'access_token' => 'token',
            'token_expires_at' => now()->addDays(2),
        ]);

        $this->artisan('smm:daily')
            ->expectsOutputToContain('Set a backup password in the app first')
            ->assertExitCode(0);

        $this->assertSame(AccountStatus::Expiring, $account->fresh()->status);
        $this->assertSame('2026-11-14T05:53:00+00:00', Setting::get('heartbeat_at'));
        $this->assertNotNull(Setting::get('last_backup_error'));
    }

    public function test_daily_runs_the_publisher_and_a_failing_publisher_does_not_stop_the_backup(): void
    {
        app()->bind(Publisher::class, fn () => throw new \RuntimeException('Publisher trouble'));

        $this->artisan('smm:daily')
            ->expectsOutputToContain('Publisher did not run')
            ->expectsOutputToContain('Set a backup password in the app first')
            ->assertExitCode(0);

        $this->assertNotNull(Setting::get('heartbeat_at'));
    }

    public function test_daily_hands_due_posts_over_through_the_publish_command(): void
    {
        $this->artisan('smm:daily')
            ->expectsOutputToContain('Published 0, failed 0, late 0, missed 0.')
            ->assertExitCode(0);
    }

    public function test_daily_reads_website_posts_then_sends_with_compare(): void
    {
        ConnectedAccount::create(['brand_id' => Brand::firstOrFail()->id, 'network' => Network::Instagram, 'external_id' => '178', 'name' => '@m', 'access_token' => 'tok']);
        Http::fake(fn (Request $r) => str_contains($r->url(), '/178/media')
            ? Http::response(['data' => [['id' => '1', 'timestamp' => '2026-11-13T06:13:00+0000', 'media_type' => 'IMAGE', 'media_product_type' => 'FEED',
                'permalink' => 'https://www.instagram.com/p/C1/', 'media_url' => 'https://cdn.example/1.jpg', 'caption' => 'Raisins']]])
            : Http::response(['data' => []]));
        $this->app->instance(NetworkPostSync::class, new NetworkPostSync(new MetaGraph('secret', 'dry-run')));

        $this->artisan('smm:daily')
            ->expectsOutputToContain('Website posts read from Meta: 1 new')
            ->expectsOutputToContain('Website posts: 0 sent')
            ->assertExitCode(0);

        $this->assertSame(1, NetworkPost::count());
    }

    public function test_daily_website_failure_does_not_stop_backup(): void
    {
        ConnectedAccount::create(['brand_id' => Brand::firstOrFail()->id, 'network' => Network::Instagram, 'external_id' => '178', 'name' => '@m', 'access_token' => 'tok']);
        app()->bind(NetworkPostSync::class, fn () => throw new \RuntimeException('Meta read trouble'));

        $this->artisan('smm:daily')
            ->expectsOutputToContain('Website posts: read from Meta did not run: Meta read trouble')
            ->expectsOutputToContain('Set a backup password in the app first')
            ->assertExitCode(0);

        $this->assertNotNull(Setting::get('heartbeat_at'));
    }
}
