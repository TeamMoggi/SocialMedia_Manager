<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The owner's guide (docs/HOW_TO_USE.html) and the development log (docs/DEVELOPMENT_LOG.md),
 * opened from "How to use" and "Development log" in the side menu. Both are read from the app's
 * own docs folder, so they always match the version of the app that is running.
 */
class HelpController extends Controller
{
    public function guide(): Response
    {
        $path = base_path('docs/HOW_TO_USE.html');
        abort_unless(is_file($path), 404);

        return response((string) file_get_contents($path), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /** The guide's pictures: only plain file names from docs/assets, nothing outside it. */
    public function asset(string $file): BinaryFileResponse
    {
        abort_unless(preg_match('/^[A-Za-z0-9._-]+\.(png|jpe?g|svg|webp)$/', $file) === 1 && ! str_contains($file, '..'), 404);
        $path = base_path('docs/assets/'.$file);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=86400']);
    }

    public function log(): Response
    {
        $path = base_path('docs/DEVELOPMENT_LOG.md');
        abort_unless(is_file($path), 404);
        $body = Str::markdown((string) file_get_contents($path), ['html_input' => 'escape', 'allow_unsafe_links' => false]);

        return response(view('help.log', ['body' => $body])->render(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
