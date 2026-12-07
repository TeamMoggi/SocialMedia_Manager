<?php

namespace Tests\Unit;

use App\Domain\Websites\PostLink;
use PHPUnit\Framework\TestCase;

class PostLinkTest extends TestCase
{
    public function test_instagram_reel_and_p_links_are_the_same_post(): void
    {
        $this->assertSame('instagram:DfmcFRfK5gN', PostLink::key('https://www.instagram.com/reel/DfmcFRfK5gN/'));
        $this->assertSame('instagram:DfmcFRfK5gN', PostLink::key('https://instagram.com/p/DfmcFRfK5gN?igsh=x'));
        $this->assertSame('instagram:DfmcFRfK5gN', PostLink::key('https://m.instagram.com/p/DfmcFRfK5gN'));
    }

    public function test_facebook_link_keeps_its_path(): void
    {
        $this->assertSame('facebook:/1510742765451658/posts/122101275717554223', PostLink::key('https://www.facebook.com/1510742765451658/posts/122101275717554223/?ref=x'));
        $this->assertSame('facebook:/1510742765451658/posts/122101275717554223', PostLink::key('https://m.facebook.com/1510742765451658/posts/122101275717554223'));
    }

    public function test_other_links_have_no_key(): void
    {
        $this->assertNull(PostLink::key('https://example.com/p/ABC/'));
        $this->assertNull(PostLink::key('not a link'));
    }
}
