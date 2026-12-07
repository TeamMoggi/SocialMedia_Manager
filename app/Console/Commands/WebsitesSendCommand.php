<?php

namespace App\Console\Commands;

use App\Domain\Websites\WebsiteSender;
use Illuminate\Console\Command;

/** Sends picked posts to the websites and takes unpicked ones off (SM-012). Run by the open app and the daily run. */
class WebsitesSendCommand extends Command
{
    protected $signature = 'smm:websites:send {--compare : also compare with what each site holds (daily run)}';

    protected $description = 'Send the posts picked for the websites, and take unpicked ones off';

    public function handle(): int
    {
        $sender = $this->laravel->bound(WebsiteSender::class) ? $this->laravel->make(WebsiteSender::class) : WebsiteSender::make();
        $stats = $sender->run(compare: (bool) $this->option('compare'));
        $this->line("Website posts: {$stats['sent']} sent, {$stats['removed']} taken off, {$stats['failed']} failed".
            ($stats['skipped'] > 0 ? ", {$stats['skipped']} site(s) without a key" : '').'.');

        return self::SUCCESS;
    }
}
