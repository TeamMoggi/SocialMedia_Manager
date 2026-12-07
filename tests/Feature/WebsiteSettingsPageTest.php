<?php

namespace Tests\Feature;

use App\Filament\Pages\WebsiteSettings;
use App\Models\Brand;
use App\Models\User;
use App\Models\Website;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\StandInSite;
use Tests\TestCase;

class WebsiteSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private const KEY = 'f00dfeed0123456789abcdef0123456789abcdef0123456789abcdef01234567';

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('email', User::LOCAL_OWNER_EMAIL)->firstOrFail());
        Filament::setCurrentPanel('app');
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        Filament::setTenant($this->brand);
    }

    private function com(): Website
    {
        return $this->brand->websites()->where('short_name', '.com')->firstOrFail();
    }

    private function save(array $data)
    {
        return Livewire::test(WebsiteSettings::class)->callAction('saveSite', data: $data + [
            'name' => 'moggiesinternational.com', 'short_name' => '.com', 'address' => 'https://moggiesinternational.com', 'key' => '',
        ], arguments: ['website' => $this->com()->id]);
    }

    public function test_lists_both_sites_with_key_state(): void
    {
        Livewire::test(WebsiteSettings::class)
            ->assertSee('moggiesinternational.com')
            ->assertSee('moggies.in')
            ->assertSee('No key yet');
    }

    public function test_page_opens_with_its_buttons(): void
    {
        $this->get('/moggies-international/websites')->assertOk()->assertSee('Websites')->assertSee('Test')->assertSee('How to connect a website');
    }

    public function test_save_key_encrypts_and_never_shows_it(): void
    {
        $this->save(['key' => '  '.self::KEY.' '])->assertHasNoActionErrors()->assertSee('Saved on')->assertDontSee(self::KEY);

        $this->assertSame(self::KEY, $this->com()->key);
        $this->assertNotNull($this->com()->key_saved_at);
    }

    public function test_blank_key_keeps_the_saved_one(): void
    {
        $this->com()->update(['key' => self::KEY, 'key_saved_at' => now()]);

        $this->save(['key' => '', 'name' => 'Main site'])->assertHasNoActionErrors();

        $this->assertSame(self::KEY, $this->com()->key);
        $this->assertSame('Main site', $this->com()->name);
    }

    public function test_short_key_is_refused(): void
    {
        $this->save(['key' => 'too-short-1'])->assertHasActionErrors(['key']);

        $this->assertFalse($this->com()->hasKey());
    }

    public function test_address_must_be_https_or_local_dry_run_host(): void
    {
        $this->save(['address' => 'ftp://moggies.in'])->assertHasActionErrors(['address']);
        $this->save(['address' => 'http://moggiesinternational.com'])->assertHasActionErrors(['address']);

        $this->save(['address' => 'http://moggies.local/'])->assertHasNoActionErrors();
        $this->assertSame('http://moggies.local', $this->com()->address);
    }

    public function test_test_button_reports_count_and_failure(): void
    {
        $this->com()->update(['key' => self::KEY, 'key_saved_at' => now(), 'address' => 'http://moggies.local']);
        StandInSite::fake('moggies.local', self::KEY)->hold('ig-1')->hold('ig-2');

        Livewire::test(WebsiteSettings::class)->callAction('testSite', arguments: ['website' => $this->com()->id]);
        $this->assertSame('Key works: the site holds 2 posts from the app.', $this->com()->last_test_result);
        $this->assertNotNull($this->com()->last_test_at);

        $this->com()->update(['key' => str_repeat('b', 64)]);
        Livewire::test(WebsiteSettings::class)->callAction('testSite', arguments: ['website' => $this->com()->id]);
        $this->assertStringContainsString('save the key again', $this->com()->last_test_result);
    }

    public function test_other_brands_sites_cannot_be_changed(): void
    {
        $other = Brand::create(['name' => 'Other']);
        $site = $other->websites()->create(['name' => 'x', 'short_name' => 'x', 'address' => 'https://x.example']);

        Livewire::test(WebsiteSettings::class)->callAction('saveSite', data: [
            'name' => 'changed', 'short_name' => 'x', 'address' => 'https://x.example', 'key' => self::KEY,
        ], arguments: ['website' => $site->id]);

        $this->assertSame('x', $site->fresh()->name);
        $this->assertFalse($site->fresh()->hasKey());
    }
}
