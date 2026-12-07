<?php

namespace App\Console\Commands;

use App\Domain\Websites\Picks;
use App\Domain\Websites\PostLink;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Website;
use Illuminate\Console\Command;

/**
 * One-time import of the posts the websites show today from their hand-made lists (SM-012, #47).
 * Runs after the first "Refresh from Meta". A site with any link not found gets no picks at all, so it keeps
 * its hand-made list until that is fixed. Running it again changes nothing.
 */
class WebsitesImportPicksCommand extends Command
{
    protected $signature = 'smm:websites:import-picks {file : the JSON file of picks} {--brand=moggies-international}';

    protected $description = 'Bring in the posts the websites show today from their hand-made lists';

    public function handle(): int
    {
        $brand = Brand::where('slug', (string) $this->option('brand'))->first();
        if ($brand === null) {
            $this->error('No brand '.$this->option('brand').'.');

            return self::FAILURE;
        }
        $entries = json_decode((string) @file_get_contents((string) $this->argument('file')), true);
        if (! is_array($entries)) {
            $this->error('The file could not be read as a list of picks.');

            return self::FAILURE;
        }

        /** @var array<string, NetworkPost> $rows the brand's listed posts by link key */
        $rows = [];
        foreach (NetworkPost::query()->where('brand_id', $brand->id)->listed()->get() as $row) {
            if (($key = PostLink::key((string) $row->permalink)) !== null) {
                $rows[$key] ??= $row;
            }
        }
        $sites = $brand->websites()->get()->keyBy('short_name');

        $matched = [];
        $blocked = [];
        foreach ($entries as $entry) {
            $link = (string) ($entry['link'] ?? '');
            $shorts = array_values(array_filter((array) ($entry['sites'] ?? []), fn ($s) => $sites->has($s)));
            $row = ($key = PostLink::key($link)) !== null ? ($rows[$key] ?? null) : null;
            if ($row === null) {
                $this->line("NOT FOUND {$link}");
                foreach ($shorts as $short) {
                    $blocked[$short] = true;
                }

                continue;
            }
            $this->line("matched {$row->siteId()} for ".implode(', ', $shorts));
            $matched[] = [$row, $entry, $shorts];
        }

        foreach ($matched as [$row, $entry, $shorts]) {
            $open = array_values(array_filter($shorts, fn (string $s): bool => ! isset($blocked[$s])));
            if ($open === []) {
                continue;
            }
            $this->applyDetails($row, $entry);
            foreach ($open as $short) {
                /** @var Website $site */
                $site = $sites[$short];
                if (! $row->picks()->where('website_id', $site->id)->where('wanted', true)->exists()) {
                    Picks::set($row, $site, true, 'import');
                }
            }
        }

        foreach (array_keys($blocked) as $short) {
            $this->warn("Nothing picked for {$short}: run Refresh from Meta, then import again.");
        }

        return $blocked === [] ? self::SUCCESS : self::FAILURE;
    }

    /** Sets the website caption, picture description and AI tick, only when they differ (so a re-run changes nothing). */
    private function applyDetails(NetworkPost $row, array $entry): void
    {
        $caption = filled($entry['caption'] ?? null) ? trim((string) $entry['caption']) : null;
        $alt = filled($entry['alt'] ?? null) ? trim((string) $entry['alt']) : null;
        $ai = (bool) ($entry['ai'] ?? false);
        if ($row->website_caption !== $caption || $row->alt !== $alt || (bool) $row->ai !== $ai || $row->ai === null) {
            Picks::details($row, $caption, $alt, $ai, 'import');
        }
    }
}
