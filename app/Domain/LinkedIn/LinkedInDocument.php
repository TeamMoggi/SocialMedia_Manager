<?php

namespace App\Domain\LinkedIn;

use App\Models\Post;
use App\Models\PostMedia;
use FPDF;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The LinkedIn document of a carousel post: its photos in order, one photo per page, each page the photo's own shape
 * and no margins (owner's choice 8 Dec 2026; spec §7.4). Kept beside the post's media copies, so the backup carries it,
 * and made again only when the media change.
 */
final class LinkedInDocument
{
    /** Absolute path of the post's PDF, made now if the current one is missing. */
    public static function for(Post $post): string
    {
        $media = $post->media()->orderBy('position')->get();
        if ($media->isEmpty()) {
            throw new RuntimeException('A LinkedIn document needs at least one photo.');
        }
        $folder = app('smm.data_dir').DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR.'posts'.DIRECTORY_SEPARATOR.$post->id;
        File::ensureDirectoryExists($folder);
        $key = substr(hash('sha256', (string) json_encode($media->map(fn (PostMedia $m): array => [$m->media_item_id, $m->hash])->values()->all())), 0, 8);
        $path = $folder.DIRECTORY_SEPARATOR."linkedin-{$key}.pdf";

        foreach (File::glob($folder.DIRECTORY_SEPARATOR.'linkedin-*.pdf') as $old) {
            if ($old !== $path) {
                File::delete($old);
            }
        }
        if (! is_file($path)) {
            self::fromFiles($media->map(fn (PostMedia $m): string => $m->fullPath())->values()->all(), $path);
        }

        return $path;
    }

    /** The name LinkedIn shows for the document: the title with only plain characters, at most 100, plus ".pdf". */
    public static function fileName(string $title): string
    {
        $safe = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $title)));
        $safe = trim(mb_substr($safe, 0, 100), ' .');

        return ($safe === '' ? 'document' : $safe).'.pdf';
    }

    /**
     * Writes a PDF of the given photos, one per page, each page the photo's own shape (also used by Test send).
     *
     * @param  list<string>  $files
     */
    public static function fromFiles(array $files, string $path): void
    {
        $pdf = new FPDF('P', 'pt');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        $temporary = [];
        try {
            foreach ($files as $file) {
                $size = @getimagesize($file);
                if ($size === false) {
                    throw new RuntimeException("The copy of '".basename($file)."' could not be read for the LinkedIn document.");
                }
                [$width, $height] = [$size[0] * 0.75, $size[1] * 0.75];
                if ($size[2] !== IMAGETYPE_JPEG) {
                    $file = $temporary[] = self::asJpeg($file);
                }
                $pdf->AddPage($width > $height ? 'L' : 'P', [$width, $height]);
                $pdf->Image($file, 0, 0, $width, $height, 'JPG');
            }
            $part = $path.'.part';
            $pdf->Output('F', $part);
            File::move($part, $path);
        } finally {
            foreach ($temporary as $file) {
                File::delete($file);
            }
        }
    }

    /** FPDF reads JPEG best; anything else (a PNG with transparency, say) goes through GD first. */
    private static function asJpeg(string $file): string
    {
        $image = @imagecreatefromstring((string) file_get_contents($file));
        if ($image === false) {
            throw new RuntimeException('A photo could not be read for the LinkedIn document.');
        }
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        $out = tempnam(sys_get_temp_dir(), 'smm-li').'.jpg';
        imagejpeg($flat, $out, 90);

        return $out;
    }
}
