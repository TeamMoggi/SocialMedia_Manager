<?php

namespace App\Domain\Websites;

use App\Enums\Network;
use App\Models\NetworkPost;

/** What a website receives for one post, in the receiver's format (social-receiver.php, WEB-144 / MI-055). */
final class SitePayload
{
    private const CAPTION_MAX = 600;

    private const ALT_MAX = 250;

    /** The website caption: the owner's own text, or the network caption, without hashtags, on one line, at most 600 characters. */
    public static function caption(NetworkPost $post): string
    {
        $text = filled($post->website_caption) ? (string) $post->website_caption : (string) $post->caption;
        $text = (string) preg_replace('/(^|\s)#[\p{L}\p{N}_]+/u', '$1', strip_tags($text));
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return 'Moggies International on '.self::networkName($post);
        }

        return self::cut($text, self::CAPTION_MAX);
    }

    /** What the picture shows, for screen readers: the owner's text, or "Moggies International post:" and the caption's first sentence. */
    public static function alt(NetworkPost $post): string
    {
        if (filled($post->alt)) {
            return self::cut(trim((string) $post->alt), self::ALT_MAX);
        }
        $first = preg_split('/(?<=[.!?])\s/u', self::caption($post), 2)[0] ?? '';

        return self::cut('Moggies International post: '.$first, self::ALT_MAX);
    }

    public static function body(NetworkPost $post, string $webp): array
    {
        return [
            'id' => $post->siteId(),
            'network' => self::networkName($post),
            'reel' => $post->isReel(),
            'link' => (string) $post->permalink,
            'date' => self::date($post),
            'caption' => self::caption($post),
            'alt' => self::alt($post),
            'ai' => (bool) $post->ai,
            'image' => base64_encode($webp),
        ];
    }

    /**
     * Changes whenever what the site shows would change. The picture link is left out: Meta gives a new link on
     * every read, while a published post's picture stays the same.
     */
    public static function fingerprint(NetworkPost $post): string
    {
        return hash('sha256', implode('|', [
            $post->siteId(), self::networkName($post), $post->isReel() ? '1' : '0', (string) $post->permalink,
            self::date($post), self::caption($post), self::alt($post), $post->ai ? '1' : '0',
        ]));
    }

    private static function date(NetworkPost $post): string
    {
        return $post->posted_at?->setTimezone('Asia/Kolkata')->format('Y-m-d') ?? now('Asia/Kolkata')->format('Y-m-d');
    }

    private static function networkName(NetworkPost $post): string
    {
        return $post->network === Network::Instagram ? 'Instagram' : 'Facebook';
    }

    /**
     * Cuts to at most $max BYTES (the receivers count with strlen), on a word where one is near, with "…".
     * mb_strcut never splits a character.
     */
    private static function cut(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }
        $part = mb_strcut($text, 0, $max - strlen('…'), 'UTF-8');
        $space = strrpos($part, ' ');
        if ($space !== false && $space > $max / 2) {
            $part = substr($part, 0, $space);
        }

        return rtrim($part, " ,;:-").'…';
    }
}
