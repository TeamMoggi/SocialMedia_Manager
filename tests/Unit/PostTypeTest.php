<?php

namespace Tests\Unit;

use App\Enums\Network;
use App\Enums\PostType;
use PHPUnit\Framework\TestCase;

class PostTypeTest extends TestCase
{
    public function test_linkedin_kinds_map_to_linkedin_network(): void
    {
        foreach ([PostType::LinkedInText, PostType::LinkedInPhoto, PostType::LinkedInDocument, PostType::LinkedInVideo] as $type) {
            $this->assertSame(Network::LinkedInOrganization, $type->network());
            $this->assertTrue($type->isLinkedIn());
        }
        $this->assertSame(Network::FacebookPage, PostType::FacebookVideo->network());
        $this->assertSame(Network::Instagram, PostType::InstagramStory->network());
        $this->assertFalse(PostType::InstagramCarousel->isLinkedIn());
        $this->assertSame([
            'linkedin_text' => 'Text',
            'linkedin_photo' => 'Photo',
            'linkedin_document' => 'Document (the photos as swipeable pages)',
            'linkedin_video' => 'Video',
        ], PostType::forNetwork(Network::LinkedInOrganization));
    }
}
