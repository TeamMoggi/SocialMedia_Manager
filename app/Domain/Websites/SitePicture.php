<?php

namespace App\Domain\Websites;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The picture a website shows for a post: the post's first picture (a Reel's cover), centre-cropped to a square,
 * 600 x 600, WebP, at most 400 KB, as the receivers require. Made here so the websites need no image library.
 */
final class SitePicture
{
    private const QUALITIES = [82, 76, 70, 64, 60];

    public static function download(string $url): string
    {
        try {
            $response = Http::timeout(60)->get($url);
        } catch (ConnectionException) {
            throw new SitePictureUnreachable('Could not download the picture from Meta (no connection).');
        }
        if (in_array($response->status(), [403, 404, 410], true)) {
            throw new SitePictureExpired('The picture link from Meta has expired.');
        }
        if (! $response->successful()) {
            throw new SitePictureUnreachable("Could not download the picture from Meta ({$response->status()}).");
        }

        return $response->body();
    }

    public static function fromBytes(string $bytes): string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw SiteError::plainProblem('The picture from Meta could not be read.');
        }
        imagepalettetotruecolor($source);
        $w = imagesx($source);
        $h = imagesy($source);
        $side = min($w, $h);
        $px = (int) config('smm.websites.picture_px', 600);

        $square = imagecreatetruecolor($px, $px);
        imagealphablending($square, false);
        imagesavealpha($square, true);
        imagecopyresampled($square, $source, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $px, $px, $side, $side);

        $max = (int) config('smm.websites.max_bytes', 409600);
        foreach (self::QUALITIES as $quality) {
            ob_start();
            imagewebp($square, null, $quality);
            $webp = (string) ob_get_clean();
            if (strlen($webp) <= $max) {
                return $webp;
            }
        }

        throw SiteError::plainProblem('The picture is too large for the website even at low quality.');
    }
}

