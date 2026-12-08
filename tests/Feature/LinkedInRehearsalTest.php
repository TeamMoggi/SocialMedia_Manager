<?php

namespace Tests\Feature;

use App\Domain\LinkedIn\LinkedInApi;
use App\Domain\LinkedIn\LinkedInRehearsal;
use App\Enums\Network;
use App\Filament\Pages\TestSend;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Test send for LinkedIn (SM-013 spec §7.8): uploads a photo and a 2-page document, reads back, and never posts. */
class LinkedInRehearsalTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Brand $brand;

    private string $photo;

    /** @var list<string> */
    private array $documentStatuses = ['AVAILABLE'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->brand = Brand::where('slug', 'moggies-international')->firstOrFail();
        $this->photo = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smm-lireh-'.bin2hex(random_bytes(4)).'.jpg';
        imagejpeg(imagecreatetruecolor(108, 135), $this->photo, 80);
        Http::fake(function (Request $r) {
            $url = $r->url();

            return match (true) {
                str_contains($url, '/rest/organizationAcls') => Http::response(['elements' => [['organization' => 'urn:li:organization:145339181']]]),
                str_contains($url, '/rest/images?action=initializeUpload') => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/i', 'image' => 'urn:li:image:C1']]),
                str_contains($url, '/rest/documents?action=initializeUpload') => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/d', 'document' => 'urn:li:document:D1']]),
                str_contains($url, '/dms-uploads/') => Http::response('', 201),
                str_contains($url, '/rest/images/') => Http::response(['status' => 'AVAILABLE']),
                str_contains($url, '/rest/documents/') => Http::response(['status' => count($this->documentStatuses) > 1 ? array_shift($this->documentStatuses) : $this->documentStatuses[0]]),
                str_contains($url, '/rest/posts?') => Http::response(['elements' => [['id' => 'urn:li:share:1', 'commentary' => 'x', 'createdAt' => 1764000000000], ['id' => 'urn:li:share:2', 'commentary' => 'y', 'createdAt' => 1764000000000]]]),
                default => Http::response(['message' => 'unexpected'], 500),
            };
        });
    }

    protected function tearDown(): void
    {
        File::delete($this->photo);
        parent::tearDown();
    }

    private function connect(): void
    {
        ConnectedAccount::create(['brand_id' => $this->brand->id, 'network' => Network::LinkedInOrganization, 'external_id' => '145339181',
            'name' => 'Moggies International', 'access_token' => 'li-key', 'token_expires_at' => CarbonImmutable::parse('2027-01-25 10:00', 'UTC')]);
    }

    private function rehearsal(): LinkedInRehearsal
    {
        return new LinkedInRehearsal(new LinkedInApi('77qh6eszwh69s9', null, 'live'), fn (int $s) => null);
    }

    public function test_rehearsal_runs_all_steps_without_posting(): void
    {
        $this->connect();

        $steps = $this->rehearsal()->run($this->brand, $this->photo);

        $this->assertCount(7, $steps);
        $this->assertSame([true, true, true, true, true, true, true], array_column($steps, 'ok'));
        $this->assertStringContainsString('25 Jan 2027', $steps[0]['detail']);
        $this->assertStringContainsString('2', $steps[5]['detail']);
        $this->assertSame('Stopped before posting: nothing was published.', $steps[6]['step']);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && str_contains($r->url(), '/dms-uploads/d') && str_starts_with($r->body(), '%PDF-')
            && preg_match_all('#/Type /Page\s+/Parent#', $r->body()) === 2);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/rest/posts'));
        $this->assertTrue(Setting::get('rehearsal.linkedin.last')['ok']);
        foreach ($steps as $step) {
            $this->assertStringNotContainsString('li-key', $step['detail']);
        }
    }

    public function test_rehearsal_reports_processing_failed(): void
    {
        $this->connect();
        $this->documentStatuses = ['PROCESSING', 'PROCESSING_FAILED'];

        $steps = $this->rehearsal()->run($this->brand, $this->photo);

        $last = end($steps);
        $this->assertFalse($last['ok']);
        $this->assertSame('PDF ready at LinkedIn', $last['step']);
        $this->assertStringContainsString('PROCESSING_FAILED', $last['detail']);
        $this->assertFalse(Setting::get('rehearsal.linkedin.last')['ok']);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/rest/posts'));
    }

    public function test_rehearsal_hidden_when_linkedin_not_connected(): void
    {
        $this->actingAs(User::where('email', User::LOCAL_OWNER_EMAIL)->firstOrFail());
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->brand);

        Livewire::test(TestSend::class)->assertActionHidden('runLinkedIn');
        $this->connect();
        Livewire::test(TestSend::class)->assertActionVisible('runLinkedIn');
    }
}
