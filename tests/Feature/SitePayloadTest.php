<?php

namespace Tests\Feature;

use App\Domain\Websites\SitePayload;
use App\Enums\Network;
use App\Models\Brand;
use App\Models\NetworkPost;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SitePayloadTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function row(array $extra = []): NetworkPost
    {
        return NetworkPost::create(array_merge([
            'brand_id' => Brand::where('slug', 'moggies-international')->value('id'),
            'network' => Network::Instagram, 'external_id' => '1789', 'permalink' => 'https://www.instagram.com/p/AAA/',
            'posted_at' => CarbonImmutable::parse('2026-11-13 06:13:00', 'UTC'), 'kind' => 'photo',
            'caption' => "Raisins from Sangli. Sorted by hand.\n\n#raisins #export #india", 'picture_url' => 'https://cdn.example/1.jpg?oh=1', 'ai' => false,
        ], $extra));
    }

    public function test_caption_removes_hashtags_and_collapses_spaces(): void
    {
        $this->assertSame('Raisins from Sangli. Sorted by hand.', SitePayload::caption($this->row()));
    }

    public function test_website_caption_wins_and_is_cleaned_too(): void
    {
        $this->assertSame('Our raisins', SitePayload::caption($this->row(['website_caption' => 'Our  raisins #tag'])));
    }

    public function test_caption_cut_at_600_on_a_word(): void
    {
        $long = trim(str_repeat('golden raisins ', 60));

        $caption = SitePayload::caption($this->row(['caption' => $long]));

        $this->assertLessThanOrEqual(600, mb_strlen($caption));
        $this->assertStringEndsWith('…', $caption);
        $this->assertStringNotContainsString('raisin…', $caption.' ');
        $this->assertMatchesRegularExpression('/(golden|raisins)…$/', $caption);
    }

    /** The receivers count the limits in bytes (strlen), so emoji, curly quotes and Hindi must fit in bytes. */
    public function test_caption_and_alt_fit_the_receiver_byte_limits(): void
    {
        $caption = trim(str_repeat('Raisins 🍇 shipped “fresh” to Doha ₹ निर्यात ', 40));
        $post = $this->row(['caption' => $caption, 'alt' => str_repeat('Cartons “on” pallets 🍇 ', 30)]);

        $this->assertLessThanOrEqual(600, strlen(SitePayload::caption($post)));
        $this->assertStringEndsWith('…', SitePayload::caption($post));
        $this->assertLessThanOrEqual(250, strlen(SitePayload::alt($post)));
        $this->assertTrue(mb_check_encoding(SitePayload::caption($post), 'UTF-8'));

        $ascii = $this->row(['external_id' => '1790', 'caption' => str_repeat('x', 900)]);
        $this->assertLessThanOrEqual(600, strlen(SitePayload::caption($ascii)));
    }

    public function test_hashtag_only_caption_falls_back(): void
    {
        $this->assertSame('Moggies International on Instagram', SitePayload::caption($this->row(['caption' => '#raisins #export'])));
        $this->assertSame('Moggies International on Facebook', SitePayload::caption($this->row(['caption' => null, 'network' => Network::FacebookPage, 'external_id' => '1_2'])));
    }

    public function test_alt_default_and_own(): void
    {
        $this->assertSame('Moggies International post: Raisins from Sangli.', SitePayload::alt($this->row()));
        $this->assertSame('A bowl of raisins', SitePayload::alt($this->row(['external_id' => '2', 'alt' => ' A bowl of raisins '])));
        $this->assertLessThanOrEqual(250, mb_strlen(SitePayload::alt($this->row(['external_id' => '3', 'caption' => str_repeat('word ', 200)]))));
    }

    public function test_date_uses_india_day(): void
    {
        $body = SitePayload::body($this->row(['posted_at' => CarbonImmutable::parse('2026-11-29 20:00:00', 'UTC')]), 'WEBP');

        $this->assertSame('2026-11-30', $body['date']);
    }

    public function test_body_has_the_receiver_fields(): void
    {
        $body = SitePayload::body($this->row(['kind' => 'reel', 'ai' => true]), 'RIFFxxxxWEBP');

        $this->assertSame(['id', 'network', 'reel', 'link', 'date', 'caption', 'alt', 'ai', 'image'], array_keys($body));
        $this->assertSame('ig-1789', $body['id']);
        $this->assertSame('Instagram', $body['network']);
        $this->assertTrue($body['reel']);
        $this->assertTrue($body['ai']);
        $this->assertSame(base64_encode('RIFFxxxxWEBP'), $body['image']);
        $this->assertSame('Facebook', SitePayload::body($this->row(['network' => Network::FacebookPage, 'external_id' => '1_2']), 'x')['network']);
    }

    public function test_fingerprint_ignores_picture_link_but_sees_caption_change(): void
    {
        $row = $this->row();
        $before = SitePayload::fingerprint($row);

        $row->picture_url = 'https://cdn.example/1.jpg?oh=2';
        $this->assertSame($before, SitePayload::fingerprint($row));

        // Meta's picture links change between reads (new CDN path); a published post's picture does not.
        $row->picture_url = 'https://scontent-other.cdninstagram.com/v/t51/999_n.jpg?stp=x';
        $this->assertSame($before, SitePayload::fingerprint($row));

        $row->website_caption = 'Different';
        $this->assertNotSame($before, SitePayload::fingerprint($row));
    }
}
