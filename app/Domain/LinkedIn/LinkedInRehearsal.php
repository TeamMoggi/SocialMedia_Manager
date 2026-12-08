<?php

namespace App\Domain\LinkedIn;

use App\Domain\Publishing\LinkedInSender;
use App\Enums\Network;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Test send for LinkedIn (SM-013 spec §7.8): checks the key, uploads one photo and a 2-page PDF made from it, waits
 * until LinkedIn has processed both, reads back the page's newest posts, and stops. It never creates a post, so it is
 * allowed in Dev and in App. Unused uploads are not shown anywhere and expire at LinkedIn.
 */
final class LinkedInRehearsal
{
    private const POLL_EVERY = 10;

    private const POLL_LIMIT = 180;

    private readonly Closure $sleep;

    /** @var list<array{step: string, ok: bool, detail: string}> */
    private array $steps = [];

    public function __construct(private readonly LinkedInApi $api, ?Closure $sleep = null)
    {
        $this->sleep = $sleep ?? fn (int $seconds) => sleep($seconds);
    }

    /** @return list<array{step: string, ok: bool, detail: string}> the steps in order; it stops at the first one that fails */
    public function run(Brand $brand, string $photoPath): array
    {
        $this->steps = [];
        $pdf = sys_get_temp_dir().DIRECTORY_SEPARATOR.'smm-li-test-'.bin2hex(random_bytes(4)).'.pdf';
        try {
            $this->steps($brand, $photoPath, $pdf);
        } finally {
            File::delete($pdf);
        }
        Setting::put('rehearsal.linkedin.last', [
            'ok' => array_reduce($this->steps, fn (bool $all, array $s): bool => $all && $s['ok'], true),
            'at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'copy' => basename(base_path()),
            'steps' => $this->steps,
        ]);

        return $this->steps;
    }

    private function steps(Brand $brand, string $photoPath, string $pdf): void
    {
        /** @var ConnectedAccount|null $account */
        $account = $brand->connectedAccounts()->where('network', Network::LinkedInOrganization)->first();
        if ($account === null) {
            $this->step('Key valid', false, 'Connect LinkedIn on the LinkedIn page first.');

            return;
        }
        if (! is_file($photoPath) || ! in_array(strtolower(pathinfo($photoPath, PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true)) {
            $this->step('Key valid', false, 'Pick a .jpg photo that exists.');

            return;
        }
        $key = (string) $account->access_token;
        $owner = LinkedInSender::author((string) $account->external_id);

        $ok = $this->attempt('Key valid', function () use ($account, $key): string {
            if (! in_array((string) $account->external_id, $this->api->adminOrganizations($key), true)) {
                throw new RuntimeException('The key works, but it is not an Administrator key for this company page: press Reconnect LinkedIn.');
            }

            return $account->token_expires_at !== null ? 'Valid until '.$account->token_expires_at->format('j M Y').'.' : 'Valid.';
        });
        $image = null;
        $ok = $ok && $this->attempt('Photo uploaded', function () use ($photoPath, $owner, $key, &$image): string {
            $upload = $this->api->initializeUpload('images', $owner, $key);
            $this->api->putFile($upload['uploadUrl'], $photoPath, $key);
            $image = $upload['urn'];

            return basename($photoPath);
        });
        $ok = $ok && $this->attempt('Photo ready at LinkedIn', fn (): string => $this->waitUntilAvailable((string) $image, $key));
        $document = null;
        $ok = $ok && $this->attempt('Two-page PDF made and uploaded', function () use ($photoPath, $pdf, $owner, $key, &$document): string {
            LinkedInDocument::fromFiles([$photoPath, $photoPath], $pdf);
            $upload = $this->api->initializeUpload('documents', $owner, $key);
            $this->api->putFile($upload['uploadUrl'], $pdf, $key);
            $document = $upload['urn'];

            return number_format((int) filesize($pdf) / 1024, 0).' KB';
        });
        $ok = $ok && $this->attempt('PDF ready at LinkedIn', fn (): string => $this->waitUntilAvailable((string) $document, $key));
        $ok = $ok && $this->attempt('Latest page posts read back', fn (): string => count($this->api->recentPosts($owner, $key)).' post(s) read (this is how a lost answer is checked before sending again).');
        if ($ok) {
            $this->step('Stopped before posting: nothing was published.', true, 'The post itself is only created at a post\'s time, by the publisher in App.');
        }
    }

    private function waitUntilAvailable(string $urn, string $key): string
    {
        for ($waited = 0; ; $waited += self::POLL_EVERY) {
            $status = $this->api->assetStatus($urn, $key);
            if ($status === 'AVAILABLE') {
                return "AVAILABLE after about {$waited} s.";
            }
            if ($status === 'PROCESSING_FAILED') {
                throw new RuntimeException('LinkedIn could not process the file (PROCESSING_FAILED).');
            }
            if ($waited >= self::POLL_LIMIT) {
                throw new RuntimeException("LinkedIn still shows {$status} after ".self::POLL_LIMIT.' s.');
            }
            ($this->sleep)(self::POLL_EVERY);
        }
    }

    /** Runs one step and records it; false when it failed. Error text is LinkedIn's plain wording, never the key. */
    private function attempt(string $step, Closure $work): bool
    {
        try {
            $this->step($step, true, (string) $work());

            return true;
        } catch (LinkedInError $e) {
            $this->step($step, false, $e->plain());
        } catch (Throwable $e) {
            $this->step($step, false, $e->getMessage());
        }

        return false;
    }

    private function step(string $step, bool $ok, string $detail): void
    {
        $this->steps[] = ['step' => $step, 'ok' => $ok, 'detail' => $detail];
    }
}
