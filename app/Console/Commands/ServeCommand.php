<?php

namespace App\Console\Commands;

use App\Domain\System\IdleWatch;
use App\Domain\Websites\WebsiteSender;
use Throwable;
use Illuminate\Console\Command;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the app on 127.0.0.1 only while it is used: starts PHP's built-in server, and stops it
 * (and itself) once nobody has used the app for --idle minutes, or when the server ends.
 */
class ServeCommand extends Command
{
    protected $signature = 'smm:serve {--port= : Port (default SMM_PORT)} {--idle= : Minutes without use before stopping (default 30)}';

    protected $description = 'Run the app until it has not been used for a while';

    /** PHP's server logs every address; the LinkedIn sign-in code and state in it are hidden (SM-011). */
    public static function redact(string $output): string
    {
        return (string) preg_replace('/([?&](?:code|state)=)[^&\s]+/', '$1[hidden]', $output);
    }

    public function handle(): int
    {
        $port = (int) ($this->option('port') ?: config('smm.port'));
        $idle = (int) ($this->option('idle') ?: config('smm.idle_minutes'));
        $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;
        $router = base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');

        // PHP's server must start inside the public folder, with Laravel's router given by full path.
        $server = new Process([$php, '-S', "127.0.0.1:{$port}", $router], public_path(), null, null, null);
        $log = fopen(app('smm.data_dir').DIRECTORY_SEPARATOR.'logs'.DIRECTORY_SEPARATOR.'server.log', 'ab');
        $server->start(function (string $type, string $output) use ($log): void {
            fwrite($log, self::redact($output));
        });

        IdleWatch::touch();
        $this->info("SocialMedia Manager runs at http://127.0.0.1:{$port} and stops after {$idle} minutes without use.");

        $publisher = null;
        $publisherStarted = 0;
        $websites = null;
        $websitesStarted = 0;
        while ($server->isRunning()) {
            sleep(15);
            clearstatcache();
            // While the app is open, due posts are sent from here once a minute (its own process, never a web request).
            if (($publisher === null || ! $publisher->isRunning()) && time() - $publisherStarted >= 60) {
                $publisher = new Process([$php, 'artisan', 'smm:publish-due', '--no-interaction'], base_path(), null, null, 3600);
                $publisher->start();
                $publisherStarted = time();
            }
            // Picked posts go to the websites from here too, only when there is something to do (SM-012).
            if (self::shouldStartWebsites(self::websitesHaveWork(), $websites !== null && $websites->isRunning(), $websitesStarted, time())) {
                $websites = new Process([$php, 'artisan', 'smm:websites:send', '--no-interaction'], base_path(), null, null, 3600);
                $websites->start();
                $websitesStarted = time();
            }
            $last = @filemtime(IdleWatch::activityFile()) ?: time();
            if (IdleWatch::shouldStop($last, time(), $idle)) {
                $this->info('Not used for '.$idle.' minutes: stopping.');
                // A publish pass still working (for example a video being prepared) is allowed to finish.
                if ($publisher !== null && $publisher->isRunning()) {
                    $publisher->wait();
                }
                if ($websites !== null && $websites->isRunning()) {
                    $websites->wait();
                }
                $server->stop(5);
                break;
            }
        }
        fclose($log);

        return self::SUCCESS;
    }

    /** A website pass starts when there is work, none is running, and a minute has passed since the last one. */
    public static function shouldStartWebsites(bool $hasWork, bool $running, int $lastStart, int $now): bool
    {
        return $hasWork && ! $running && $now - $lastStart >= 60;
    }

    private static function websitesHaveWork(): bool
    {
        try {
            return WebsiteSender::hasWork();
        } catch (Throwable) {
            // A database hiccup must never stop the app; the daily run catches up.
            return false;
        }
    }
}
