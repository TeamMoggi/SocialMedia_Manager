<?php

namespace Tests\Unit;

use App\Domain\Websites\SiteError;
use App\Domain\Websites\SitePicture;
use App\Domain\Websites\SitePictureExpired;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SitePictureTest extends TestCase
{
    private function jpeg(int $w, int $h, bool $noise = false): string
    {
        $image = imagecreatetruecolor($w, $h);
        if ($noise) {
            for ($y = 0; $y < $h; $y += 2) {
                for ($x = 0; $x < $w; $x += 2) {
                    imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, random_int(0, 0xFFFFFF));
                }
            }
        } else {
            imagefilledrectangle($image, 0, 0, $w, $h, 0x2266AA);
        }
        ob_start();
        imagejpeg($image, null, 95);

        return (string) ob_get_clean();
    }

    public function test_landscape_jpeg_becomes_600_square_webp(): void
    {
        $webp = SitePicture::fromBytes($this->jpeg(1600, 900));

        $this->assertSame('RIFF', substr($webp, 0, 4));
        $this->assertSame('WEBP', substr($webp, 8, 4));
        $size = getimagesizefromstring($webp);
        $this->assertSame([600, 600], [$size[0], $size[1]]);
        $this->assertLessThanOrEqual(409600, strlen($webp));
    }

    public function test_noisy_picture_never_comes_back_oversize(): void
    {
        try {
            $webp = SitePicture::fromBytes($this->jpeg(2000, 2000, noise: true));
            $this->assertLessThanOrEqual(409600, strlen($webp));
        } catch (SiteError $e) {
            $this->assertSame('The picture is too large for the website even at low quality.', $e->plain());
        }
    }

    public function test_png_with_transparency_ok(): void
    {
        $image = imagecreatetruecolor(800, 1000);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $size = getimagesizefromstring(SitePicture::fromBytes($png));
        $this->assertSame([600, 600], [$size[0], $size[1]]);
    }

    public function test_unreadable_bytes_fail_plainly(): void
    {
        $this->expectException(SiteError::class);
        $this->expectExceptionMessage('The picture from Meta could not be read.');

        SitePicture::fromBytes('not a picture');
    }

    public function test_download_expired_link_is_its_own_error(): void
    {
        Http::fake(['cdn.example/*' => Http::response('Forbidden', 403)]);

        $this->expectException(SitePictureExpired::class);
        SitePicture::download('https://cdn.example/1.jpg?oh=1');
    }

    public function test_download_returns_bytes(): void
    {
        Http::fake(['cdn.example/*' => Http::response('JPEGBYTES', 200)]);

        $this->assertSame('JPEGBYTES', SitePicture::download('https://cdn.example/1.jpg'));
    }
}
