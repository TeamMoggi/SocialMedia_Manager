<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HelpPagesTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->actingAs(User::where('email', User::LOCAL_OWNER_EMAIL)->firstOrFail());
    }

    public function test_the_side_menu_links_to_the_guide_and_the_log_in_a_new_tab(): void
    {
        $html = $this->get('/moggies-international')->assertOk()->getContent();

        $this->assertStringContainsString('How to use', $html);
        $this->assertStringContainsString('Development log', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*/how-to-use/guide"[^>]*target="_blank"#', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*/how-to-use/log"[^>]*target="_blank"#', $html);
    }

    public function test_the_guide_is_the_how_to_use_file_from_the_docs_folder(): void
    {
        $this->get('/how-to-use/guide')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('LinkedIn posts')
            ->assertSee('src="assets/moggies-international-logo.png"', false);
    }

    public function test_the_guide_pictures_are_served_next_to_it(): void
    {
        $response = $this->get('/how-to-use/assets/moggies-international-logo.png')->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
    }

    public function test_only_files_in_the_docs_assets_folder_are_served(): void
    {
        $this->get('/how-to-use/assets/..%2F..%2F.env')->assertNotFound();
        $this->get('/how-to-use/assets/missing.png')->assertNotFound();
    }

    public function test_the_log_is_shown_as_a_readable_page_with_the_newest_entry(): void
    {
        $this->get('/how-to-use/log')
            ->assertOk()
            ->assertSee('<title>Development log</title>', false)
            ->assertSee('SM-013');
    }

    public function test_other_computers_cannot_open_the_guide_or_the_log(): void
    {
        auth()->logout();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);

        $this->get('/how-to-use/guide')->assertForbidden();
        $this->get('/how-to-use/log')->assertForbidden();
    }
}
