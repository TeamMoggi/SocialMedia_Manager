<?php

namespace App\Domain\Websites;

/**
 * A post link reduced to what identifies the post, so links written in different forms match:
 * Instagram /p/<code> and /reel/<code> are the same post; host (www., m.), trailing slash and query are ignored.
 */
final class PostLink
{
    public static function key(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = (string) preg_replace('/^(www\.|m\.)/', '', $host);
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        if ($host === 'instagram.com' && preg_match('#^/(?:p|reel|reels|tv)/([A-Za-z0-9_-]+)$#', $path, $m)) {
            return 'instagram:'.$m[1];
        }
        if ($host === 'facebook.com' && $path !== '') {
            return 'facebook:'.$path;
        }

        return null;
    }
}
