<?php

namespace App\Domain\Publishing;

use App\Domain\LinkedIn\LinkedInApi;
use App\Domain\LinkedIn\LinkedInDocument;
use App\Domain\LinkedIn\LinkedInError;
use App\Domain\LinkedIn\LittleText;
use App\Domain\Meta\PublishBlocked;
use App\Domain\Posts\Approval;
use App\Domain\Posts\CaptionBuilder;
use App\Enums\AccountStatus;
use App\Enums\PostType;
use App\Enums\TargetState;
use App\Models\ConnectedAccount;
use App\Models\PostMedia;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;

/**
 * LinkedIn sending (SM-013 spec §7.5): upload the photo, document or video ahead and wait until LinkedIn has
 * processed it (prepare), then create the post at the post time (publish). LinkedIn has no scheduling, so the post
 * is created at the time; a text post needs no upload.
 *
 * The double-post guard: `publish_started_at` is saved the moment before POST /rest/posts. A later attempt that
 * finds it without a result reads the page's newest posts twice, 60 s apart, and adopts one with the same text made
 * from 1 minute before to 30 minutes after that moment, before it would ever send again.
 */
final class LinkedInSender
{
    private const POLL_EVERY = 10;

    private const READ_BACK_WAIT = 60;

    private readonly Closure $sleep;

    private ?Closure $gate = null;

    public function __construct(private readonly LinkedInApi $api, ?Closure $sleep = null)
    {
        $this->sleep = $sleep ?? fn (int $seconds) => sleep($seconds);
    }

    /** A check made right before the post is created: false cancels it (the approval changed meanwhile). */
    public function setGate(?Closure $gate): void
    {
        $this->gate = $gate;
    }

    public function prepare(PostTarget $target): void
    {
        $this->requireLive();
        $target->loadMissing('post.media');
        $account = $this->account($target);
        $key = (string) $account->access_token;
        $post = $target->post;
        // Taken before the upload, from the same photos the upload uses (linkedInFingerprint reloads them on $post).
        $approval = app(Approval::class);
        $readyFingerprint = $approval->linkedInFingerprint($post);
        if ($account->token_expires_at !== null && $post->scheduled_at !== null && $account->token_expires_at->lessThan($post->scheduled_at)) {
            throw new LinkedInError('The LinkedIn key ends on '.$account->token_expires_at->format('j M Y').', before this post: press Reconnect LinkedIn on the LinkedIn page.');
        }
        $owner = self::author((string) $account->external_id);

        $asset = match ($target->type) {
            PostType::LinkedInText => null,
            PostType::LinkedInPhoto => $this->uploadFile('images', $this->firstMedia($target)->fullPath(), $owner, $key),
            PostType::LinkedInDocument => $this->uploadFile('documents', LinkedInDocument::for($post), $owner, $key),
            PostType::LinkedInVideo => $this->uploadVideo($this->firstMedia($target)->fullPath(), $owner, $key),
            default => throw new RuntimeException('This is not a LinkedIn version.'),
        };
        if ($asset !== null) {
            $this->waitUntilAvailable($asset, $key, $target->type === PostType::LinkedInVideo ? 600 : 180);
        }

        // The owner may have changed the version during the upload: then this upload is not the approved one.
        if ($readyFingerprint === null || ! hash_equals($readyFingerprint, (string) $approval->linkedInFingerprint($post->fresh()))) {
            throw new TemporaryFailure('The LinkedIn version changed while it was being uploaded: preparing it again.');
        }
        $work = $target->fresh()->work ?? [];
        $work['li_asset'] = $asset;
        $work['li_ready_fp'] = $readyFingerprint;
        $target->update(['state' => TargetState::Queued, 'work' => $work, 'last_error' => null]);
    }

    /** The LinkedIn page's account; a key that ended or was refused stops here with a reconnect message (a pop-up). */
    private function account(PostTarget $target): ConnectedAccount
    {
        $account = TargetAccount::for($target);
        if (! in_array($account->status, [AccountStatus::Connected, AccountStatus::Expiring], true)) {
            throw new LinkedInError('LinkedIn is not connected any more (its key ended or was refused): press Reconnect LinkedIn on the LinkedIn page, then use Post now or New time in Missed posts.');
        }

        return $account;
    }

    /** True when the upload made by prepare still belongs to the version as it is now. */
    public function prepared(PostTarget $target): bool
    {
        $ready = $target->work['li_ready_fp'] ?? null;
        $post = $target->post()->first();

        return is_string($ready) && $post !== null && hash_equals($ready, (string) app(Approval::class)->linkedInFingerprint($post));
    }

    public function publish(PostTarget $target): void
    {
        $this->requireLive();
        $target->loadMissing('post.media');
        $account = $this->account($target);
        $key = (string) $account->access_token;
        $author = self::author((string) $account->external_id);
        $work = $target->work ?? [];

        // An earlier attempt may have created the post even though its answer was lost: look twice before sending.
        if (filled($work['publish_started_at'] ?? null) && blank($target->external_id)) {
            if ($this->adopted($target, $author, $key, CarbonImmutable::parse($work['publish_started_at']))) {
                return;
            }
            unset($work['publish_started_at']);
            $target->update(['work' => $work]);
        }

        $asset = $work['li_asset'] ?? null;
        if ($target->type !== PostType::LinkedInText && blank($asset)) {
            throw new TemporaryFailure('This post was not prepared on LinkedIn yet.');
        }
        if (filled($asset) && $this->api->assetStatus((string) $asset, $key) !== 'AVAILABLE') {
            unset($work['li_ready_fp']);
            $target->update(['work' => $work]);
            throw new TemporaryFailure('LinkedIn no longer has the uploaded file: preparing it again.');
        }

        if ($this->gate !== null && ! ($this->gate)($target)) {
            throw new SendCancelled('The post changed while it was being prepared.');
        }
        $work['publish_started_at'] = CarbonImmutable::now()->toIso8601String();
        $target->update(['work' => $work]);
        try {
            $urn = $this->api->createPost($this->body($target, $author, $asset), $key);
        } catch (LinkedInError $e) {
            if ($e->status() >= 400 && $e->status() < 500 && $e->status() !== 429) {
                // LinkedIn answered with a refusal: nothing was posted, so a retry may send.
                unset($work['publish_started_at']);
                $target->update(['work' => $work]);
            }
            throw $e;
        }
        $this->finish($target, $urn);
    }

    /** Takes a prepared version back to "not sent yet". Nothing at LinkedIn is deleted (unused uploads expire there). */
    public function abandon(PostTarget $target): void
    {
        $target = $target->fresh();
        $work = $target->work ?? [];
        // publish_started_at stays: a post that may already be out is always looked for before sending again.
        unset($work['li_asset'], $work['li_ready_fp']);
        $target->update(['work' => $work] + ($target->state === TargetState::Published ? [] : ['state' => TargetState::Waiting]));
    }

    public static function author(string $organizationId): string
    {
        return 'urn:li:organization:'.$organizationId;
    }

    /** @return array<string, mixed> the POST /rest/posts body */
    private function body(PostTarget $target, string $author, ?string $asset): array
    {
        $body = [
            'author' => $author,
            'commentary' => LittleText::escape(CaptionBuilder::for($target)),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ];
        if ($asset !== null) {
            $body['content'] = ['media' => ['id' => $asset]
                + ($target->type === PostType::LinkedInDocument ? ['title' => LinkedInDocument::fileName((string) $target->title)] : [])];
        }

        return $body;
    }

    private function adopted(PostTarget $target, string $author, string $key, CarbonImmutable $started): bool
    {
        $expected = LittleText::normalise(LittleText::escape(CaptionBuilder::for($target)));
        for ($read = 0; $read < 2; $read++) {
            if ($read > 0) {
                ($this->sleep)(self::READ_BACK_WAIT);
            }
            try {
                $posts = $this->api->recentPosts($author, $key);
            } catch (LinkedInError $e) {
                throw new TemporaryFailure('Could not check LinkedIn for the earlier send: '.$e->plain());
            }
            foreach ($posts as $post) {
                if ($post['urn'] !== ''
                    && $post['createdAt']->betweenIncluded($started->subMinute(), $started->addMinutes(30))
                    && LittleText::normalise($post['text']) === $expected) {
                    $this->finish($target, $post['urn']);

                    return true;
                }
            }
        }

        return false;
    }

    private function finish(PostTarget $target, string $urn): void
    {
        $work = $target->fresh()->work ?? [];
        unset($work['publish_started_at']);
        $target->update([
            'state' => TargetState::Published, 'external_id' => $urn, 'permalink' => "https://www.linkedin.com/feed/update/{$urn}/",
            'published_at' => CarbonImmutable::now(), 'last_error' => null, 'work' => $work,
        ]);
    }

    private function firstMedia(PostTarget $target): PostMedia
    {
        return $target->post->media->sortBy('position')->first() ?? throw new RuntimeException('This post has no photo or video.');
    }

    private function uploadFile(string $kind, string $path, string $owner, string $key): string
    {
        $upload = $this->api->initializeUpload($kind, $owner, $key);
        $this->api->putFile($upload['uploadUrl'], $path, $key);

        return $upload['urn'];
    }

    /** Sends the video in the parts LinkedIn asks for, in order, then finishes the upload with their ETags. */
    private function uploadVideo(string $path, string $owner, string $key): string
    {
        $upload = $this->api->initializeVideoUpload($owner, (int) filesize($path), $key);
        $handle = fopen($path, 'rb') ?: throw new RuntimeException('The video copy could not be read.');
        try {
            $etags = [];
            foreach ($upload['parts'] as $part) {
                fseek($handle, $part['first']);
                $etags[] = $this->api->putPart($part['url'], (string) fread($handle, $part['last'] - $part['first'] + 1), $key);
            }
        } finally {
            fclose($handle);
        }
        $this->api->finalizeVideoUpload($upload['urn'], $upload['token'], $etags, $key);

        return $upload['urn'];
    }

    private function waitUntilAvailable(string $urn, string $key, int $limit): void
    {
        for ($waited = 0; ; $waited += self::POLL_EVERY) {
            $status = $this->api->assetStatus($urn, $key);
            if ($status === 'AVAILABLE') {
                return;
            }
            if ($status === 'PROCESSING_FAILED') {
                throw new RuntimeException('LinkedIn could not process the file (PROCESSING_FAILED): check the photo or video and try again.');
            }
            if ($waited >= $limit) {
                throw new TemporaryFailure('LinkedIn took over '.intdiv($limit, 60).' minute(s) to process the file.');
            }
            ($this->sleep)(self::POLL_EVERY);
        }
    }

    private function requireLive(): void
    {
        if ($this->api->mode() !== 'live') {
            throw new PublishBlocked;
        }
    }
}
