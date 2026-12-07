<?php

namespace App\Console\Commands;

use App\Domain\System\SystemHealth;
use App\Models\Brand;
use App\Enums\PostState;
use App\Enums\TargetState;
use App\Models\MediaItem;
use App\Models\PostTarget;
use App\Models\Setting;
use App\Models\Website;
use App\Support\PublishGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Throwable;
use ZipArchive;

class DoctorCommand extends Command
{
    protected $signature = 'smm:doctor';

    protected $description = 'Check that this copy of SocialMedia Manager is set up correctly';

    /** @var array<int, array{0: string, 1: string}> */
    private array $results = [];

    public function handle(Migrator $migrator): int
    {
        $this->checkPhp();
        $this->checkExtensions();
        $this->checkDataFolder();
        $this->checkAppKey();
        $this->checkDatabase($migrator);
        $this->checkZipEncryption();
        $this->checkPublishMode();
        $this->checkTimedJobs();
        $this->checkWakeTimers();
        $this->checkBackupPassword();
        $this->checkLibrary();
        $this->checkWebsites();

        foreach ($this->results as [$level, $message]) {
            $this->line(str_pad($level, 6).$message);
        }

        return collect($this->results)->contains(fn ($r) => $r[0] === 'FAIL') ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $level, string $message): void
    {
        $this->results[] = [$level, $message];
    }

    /** The Library's folders (Markting Social Media): read only; a missing one means no new files are found. */
    private function checkLibrary(): void
    {
        try {
            foreach (Brand::all() as $brand) {
                foreach ($brand->librarySources() as $source) {
                    is_dir($source)
                        ? $this->add('OK', "Library folder found: {$source} (".MediaItem::where('brand_id', $brand->id)->whereNull('missing_since')->count().' files known)')
                        : $this->add('WARN', "Library folder not found: {$source} (no new photos or videos are found until it is back)");
                }
            }
        } catch (Throwable) {
            // The database is not ready; the database check above already says so.
        }
    }

    /** Website posts (SM-012): each site needs its key from WordPress before anything is sent to it. Never prints the key. */
    private function checkWebsites(): void
    {
        try {
            foreach (Website::query()->orderBy('brand_id')->orderBy('id')->get() as $site) {
                $site->hasKey()
                    ? $this->add('OK', "Website {$site->short_name}: key saved")
                    : $this->add('WARN', "Website {$site->short_name}: no key yet (open Websites in the app; nothing is sent to it until then)");
            }
        } catch (Throwable) {
            // The database is not ready; the database check above already says so.
        }
    }

    private function checkPhp(): void
    {
        $ok = version_compare(PHP_VERSION, '8.3.0', '>=');
        $this->add($ok ? 'OK' : 'FAIL', 'PHP '.PHP_VERSION.($ok ? '' : ' (Laravel 13 needs 8.3 or newer)'));
    }

    private function checkExtensions(): void
    {
        $missing = array_values(array_filter(config('smm.required_extensions'), fn ($e) => ! extension_loaded($e)));
        $missing
            ? $this->add('FAIL', 'PHP extensions missing: '.implode(', ', $missing).' (switch them on in php.ini)')
            : $this->add('OK', 'PHP extensions: all '.count(config('smm.required_extensions')).' loaded');
    }

    private function checkDataFolder(): void
    {
        $dir = app('smm.data_dir');
        is_dir($dir) && is_writable($dir)
            ? $this->add('OK', "Data folder: {$dir}")
            : $this->add('FAIL', "Data folder: {$dir} is missing or read-only");
    }

    private function checkAppKey(): void
    {
        filled(config('app.key'))
            ? $this->add('OK', 'App key is set')
            : $this->add('FAIL', 'App key is missing (run setup.ps1 again)');
    }

    private function checkDatabase(Migrator $migrator): void
    {
        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $this->add('FAIL', 'Database cannot be opened: '.$e->getMessage());

            return;
        }

        $files = array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')])));
        $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
        $pending = array_diff($files, $ran);

        $pending
            ? $this->add('FAIL', count($pending).' database update(s) waiting: run php artisan migrate')
            : $this->add('OK', 'Database: up to date');
    }

    private function checkZipEncryption(): void
    {
        class_exists(ZipArchive::class) && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)
            ? $this->add('OK', 'Encrypted backups: supported')
            : $this->add('FAIL', 'Encrypted backups: this PHP cannot make AES-256 zip files');
    }

    private function checkPublishMode(): void
    {
        $configured = (string) config('smm.publish_mode');
        if ($configured === 'live' && ! PublishGuard::allowsLive(base_path())) {
            $this->add('FAIL', 'Publish mode: Live posting is only allowed in the App folder (this copy is '.basename(base_path()).')');

            return;
        }
        $this->add('OK', 'Publish mode: '.PublishGuard::effectiveMode($configured, base_path()));
    }

    /**
     * Posts wake the laptop at their time through "wake timers"; while plugged in they must be on (the 21 Nov 2026
     * wake-up test). Only matters while an approved post is waiting.
     */
    private function checkWakeTimers(): void
    {
        $read = app()->bound('smm.powercfg')
            ? app('smm.powercfg')
            : (PHP_OS_FAMILY === 'Windows' && ! app()->runningUnitTests()
                ? fn (): string => (string) shell_exec('powercfg /query SCHEME_CURRENT SUB_SLEEP RTCWAKE 2>NUL')
                : null);
        if ($read === null) {
            return;
        }
        try {
            $waiting = PostTarget::query()
                ->whereIn('state', [TargetState::Waiting, TargetState::Queued])
                ->whereHas('post', fn ($q) => $q->where('state', PostState::Approved)->where('scheduled_at', '>', now()))
                ->exists();
        } catch (Throwable) {
            return; // the database check above already reported the problem
        }
        if (! $waiting) {
            return;
        }
        $on = preg_match('/AC Power Setting Index:\s*0x([0-9a-fA-F]+)/', $read(), $m) === 1 && hexdec($m[1]) === 1;
        $on
            ? $this->add('OK', 'Wake timers are on while plugged in')
            : $this->add('WARN', 'Wake timers are off while plugged in: the laptop will not wake for posts (powercfg /setacvalueindex SCHEME_CURRENT SUB_SLEEP RTCWAKE 1, then /setactive SCHEME_CURRENT)');
    }

    private function checkBackupPassword(): void
    {
        try {
            $set = Setting::getSecret('backup_password') !== null;
        } catch (Throwable) {
            return; // the database or key check above already reported the problem
        }
        $set
            ? $this->add('OK', 'Backup password is set')
            : $this->add('WARN', 'Backup password not set: open Backups in the app (no backups until then)');
    }

    private function checkTimedJobs(): void
    {
        try {
            $health = SystemHealth::current();
        } catch (Throwable) {
            return; // the database check above already reported the problem
        }
        $now = CarbonImmutable::now();
        $health->schedulerIsStale($now)
            ? $this->add('WARN', 'Daily jobs have not run in the last '.intdiv((int) config('smm.heartbeat_stale_minutes'), 60).' hours (is the Windows task installed and the laptop on at times?)')
            : $this->add('OK', $health->describe($now));
    }
}
