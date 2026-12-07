<?php

namespace App\Domain\Websites;

use RuntimeException;

/** A website's receiver said no, could not be reached, or the test copy may not send to it. Never holds the key. */
final class SiteError extends RuntimeException
{
    private function __construct(string $plain, private readonly int $status, private readonly bool $transient)
    {
        parent::__construct($plain);
    }

    public static function offline(string $host): self
    {
        return new self("Could not reach {$host} (no connection).", 0, true);
    }

    public static function dryRun(string $host): self
    {
        return new self("Test copy: sending to {$host} is switched off (dry run).", 0, false);
    }

    /** A plain problem found before sending (for example a picture that cannot be used). */
    public static function plainProblem(string $text): self
    {
        return new self($text, 0, false);
    }

    public static function fromResponse(int $status, array $json, string $host): self
    {
        $message = trim((string) ($json['message'] ?? ''));

        return match (true) {
            $status === 401 => new self('The site refused the key: save the key again on the Websites page.', 401, false),
            $status === 404 => new self("{$host} has no post receiver at this address (404): check the address, and that the site's plugin is up to date.", 404, false),
            $status === 408, $status === 429 => new self("{$host} is busy ({$status}); it will be tried again.", $status, true),
            $status >= 500 => new self("{$host} had a problem ({$status})".($message !== '' ? ": {$message}" : '').'; it will be tried again.', $status, true),
            default => new self("{$host} refused the post ({$status})".($message !== '' ? ": {$message}" : '.'), $status, false),
        };
    }

    public function status(): int
    {
        return $this->status;
    }

    public function keyRefused(): bool
    {
        return $this->status === 401;
    }

    public function transient(): bool
    {
        return $this->transient;
    }

    public function plain(): string
    {
        return $this->getMessage();
    }
}
