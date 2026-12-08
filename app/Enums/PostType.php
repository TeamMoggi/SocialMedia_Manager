<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** What a post's version on one network is: the kinds the app can publish (spec §2). */
enum PostType: string implements HasLabel
{
    case FacebookText = 'facebook_text';
    case FacebookLink = 'facebook_link';
    case FacebookPhotos = 'facebook_photos';
    case FacebookVideo = 'facebook_video';
    case InstagramPhoto = 'instagram_photo';
    case InstagramCarousel = 'instagram_carousel';
    case InstagramReel = 'instagram_reel';
    case InstagramStory = 'instagram_story';
    case LinkedInText = 'linkedin_text';
    case LinkedInPhoto = 'linkedin_photo';
    case LinkedInDocument = 'linkedin_document';
    case LinkedInVideo = 'linkedin_video';

    public function network(): Network
    {
        return match (true) {
            str_starts_with($this->value, 'facebook_') => Network::FacebookPage,
            str_starts_with($this->value, 'linkedin_') => Network::LinkedInOrganization,
            default => Network::Instagram,
        };
    }

    public function isLinkedIn(): bool
    {
        return $this->network() === Network::LinkedInOrganization;
    }

    public function label(): string
    {
        return match ($this) {
            self::FacebookText => 'Text',
            self::FacebookLink => 'Link',
            self::FacebookPhotos => 'Photo or photos',
            self::FacebookVideo => 'Video',
            self::InstagramPhoto => 'Photo',
            self::InstagramCarousel => 'Carousel (2 to 20 photos or videos)',
            self::InstagramReel => 'Reel',
            self::InstagramStory => 'Story',
            self::LinkedInText => 'Text',
            self::LinkedInPhoto => 'Photo',
            self::LinkedInDocument => 'Document (the photos as swipeable pages)',
            self::LinkedInVideo => 'Video',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    /** @return array<string, string> value => label, for one network */
    public static function forNetwork(Network $network): array
    {
        $out = [];
        foreach (self::cases() as $case) {
            if ($case->network() === $network) {
                $out[$case->value] = $case->label();
            }
        }

        return $out;
    }
}
