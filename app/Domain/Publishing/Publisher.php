<?php

namespace App\Domain\Publishing;

use App\Domain\LinkedIn\LinkedInApi;
use App\Domain\LinkedIn\LinkedInError;
use App\Domain\Meta\MetaError;
use App\Domain\Meta\MetaGraph;
use App\Domain\Meta\PublishBlocked;
use App\Domain\Posts\Approval;
use App\Domain\Posts\ApprovalRefused;
use App\Domain\Relay\RelayFolder;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\TargetState;
use App\Models\Activity;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * One pass over everything that is due (smm:publish-due). For each network version of an approved post it asks the
 * TargetPlanner what to do, checks the approval gate first, does it, and records the result. In dry-run (always in
 * Dev) it sends nothing to Meta or LinkedIn and only writes "dry run: would ..." lines. A LinkedIn version has its own
 * approval (SM-013): while it is not approved it waits, and the rest of the post goes on without it.
 */
final class Publisher
{
    private const LABELS = [
        'hand_to_facebook' => 'hand to Facebook', 'publish_facebook_now' => 'publish on Facebook',
        'prepare_instagram' => 'prepare Instagram', 'publish_instagram' => 'publish to Instagram',
        'prepare_linkedin' => 'prepare LinkedIn', 'publish_linkedin' => 'publish to LinkedIn',
        'retry_now' => 'try again', 'mark_late' => 'mark it late', 'catch_up' => 'try again (next-day catch-up)',
        'give_up' => 'mark it missed',
    ];

    public function __construct(
        private readonly TargetPlanner $planner,
        private readonly ?FacebookSender $facebook,
        private readonly ?InstagramSender $instagram,
        private readonly Approval $approval,
        private readonly Notifier $notifier,
        private readonly bool $live,
        private readonly ?LinkedInSender $linkedin = null,
    ) {
        // Right before the final send of a long prepare: stop if the owner changed or withdrew the post meanwhile.
        $gate = fn (PostTarget $t): bool => $this->approval->stillApproved($t->post->fresh());
        $this->facebook?->setGate($gate);
        $this->instagram?->setGate($gate);
        $this->linkedin?->setGate(fn (PostTarget $t): bool => $gate($t) && $this->approval->linkedInApproved($t->fresh()));
    }

    public static function make(): self
    {
        $graph = MetaGraph::make();
        $relay = RelayFolder::fromSettings();

        return new self(
            new TargetPlanner,
            new FacebookSender($graph),
            $relay === null ? null : new InstagramSender($graph, $relay),
            app(Approval::class),
            new Notifier,
            $graph->mode() === 'live',
            new LinkedInSender(LinkedInApi::make()),
        );
    }

    /** @return array{done: int, failed: int, late: int, missed: int, locked: bool, lines: list<string>} */
    public function run(?CarbonImmutable $now = null): array
    {
        $fixed = $now;
        $stats = ['done' => 0, 'failed' => 0, 'late' => 0, 'missed' => 0, 'locked' => false, 'lines' => []];
        $lock = $this->lock();
        if ($lock === null) {
            $stats['locked'] = true;
            $stats['lines'][] = 'Another publish run is working.';

            return $stats;
        }
        try {
            $targets = PostTarget::query()
                ->whereIn('state', [TargetState::Waiting, TargetState::Queued, TargetState::HandedToFacebook, TargetState::Failed, TargetState::Late])
                ->whereHas('post', fn ($q) => $q->whereNotNull('scheduled_at'))
                ->with(['post.brand', 'post.media', 'connectedAccount'])
                ->get()
                ->sortBy(fn (PostTarget $t) => $t->post->scheduled_at->timestamp);
            foreach ($targets as $target) {
                try {
                    // A long prepare must not freeze the clock for the targets after it (unless a time was given).
                    $this->process($target, $fixed ?? CarbonImmutable::now(), $stats);
                } catch (Throwable $e) {
                    $stats['lines'][] = "Post {$target->post_id} ({$target->network->label()}): {$e->getMessage()}";
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $stats;
    }

    /** "Post now" from the Missed list: send at once, whatever the planned time was. */
    public function postNow(PostTarget $target, string $by): void
    {
        if ($target->post->state !== PostState::Approved) {
            throw new ApprovalRefused('Approve the post again first.');
        }
        if ($target->network === Network::LinkedInOrganization && ! $this->approval->linkedInApproved($target->fresh())) {
            throw new ApprovalRefused('Approve the LinkedIn version first: open the post and press "Approve LinkedIn version".');
        }
        if (! $this->reset($target, true)) {
            return;
        }
        Activity::record($target->post->brand, $target->post, 'post now chosen', ['network' => $target->network->value], $by);
    }

    /** "New time" from the Missed list: a new time for the post; its unsent versions start again. */
    public function newTime(PostTarget $target, CarbonImmutable $utc, string $by): void
    {
        $this->approval->reschedule($target->post, $utc, $by);
        foreach ($target->post->targets()->whereIn('state', [TargetState::Failed, TargetState::Late, TargetState::Missed])->get() as $each) {
            $each->setRelation('post', $target->post);
            $this->reset($each, false);
        }
    }

    /** @param array{done: int, failed: int, late: int, missed: int, locked: bool, lines: list<string>} $stats */
    private function process(PostTarget $target, CarbonImmutable $now, array &$stats): void
    {
        $post = $target->post;
        $holding = in_array($target->state, [TargetState::HandedToFacebook, TargetState::Queued], true);

        if (! $this->live) {
            $this->dryRun($target, $now, $stats);

            return;
        }
        if ($post->state !== PostState::Approved) {
            if ($holding) {
                $this->takeBack($target, 'the post is no longer approved');
            }

            return;
        }
        if (! $this->approval->stillApproved($post)) {
            $this->takeBack($target, 'approval changed: not sent');
            $this->withdrawApproval($target);
            $stats['lines'][] = "Post {$post->id} ({$target->network->label()}): not sent, its approval changed.";

            return;
        }
        if (! $this->linkedInCleared($target)) {
            // The LinkedIn version waits for its own approval; the post and its other versions are not touched.
            if ($target->state === TargetState::Queued) {
                $this->takeBack($target, 'LinkedIn version not approved: not sent');
            }

            return;
        }
        if ($target->state === TargetState::HandedToFacebook) {
            if (! $this->facebookCopyMatches($target, $now)) {
                // Facebook holds an old copy (taken back or moved just now): plan again from the new state.
                $target->refresh()->load('post.brand', 'post.media');
                if ($target->state === TargetState::HandedToFacebook) {
                    return;
                }
            } else {
                $this->confirmFacebook($target, $now, $stats);

                return;
            }
        }

        for ($step = 0; $step < 2; $step++) {
            $action = $this->planner->plan($target, $now);
            if ($action === Action::Nothing) {
                return;
            }
            $stats['lines'][] = "Post {$post->id} ({$target->network->label()}): {$action->value}";
            if (! $this->perform($target, $action, $now, $stats)) {
                return;
            }
            $target->refresh()->load('post.brand', 'post.media');
        }
    }

    /** Returns true when the state changed in a way that is worth planning again (it went late). */
    private function perform(PostTarget $target, Action $action, CarbonImmutable $now, array &$stats): bool
    {
        switch ($action) {
            case Action::MarkLate:
                $this->markLate($target, $now, $stats);

                return true;
            case Action::GiveUp:
                $this->giveUp($target, $stats);

                return false;
            case Action::HandToFacebook:
                $this->attempt($target, $now, $stats, false, fn () => $this->facebook->handOver($target, $target->post->scheduled_at));
                break;
            case Action::PublishFacebookNow:
                $this->attempt($target, $now, $stats, false, fn () => $this->facebook->publishNow($target));
                break;
            case Action::PrepareInstagram:
                $this->attempt($target, $now, $stats, false, fn () => $this->prepareInstagram($target, $now));
                break;
            case Action::PublishInstagram:
                $this->attempt($target, $now, $stats, false, fn () => $this->instagramSender()->publish($target));
                break;
            case Action::PrepareLinkedIn:
            case Action::PublishLinkedIn:
                $this->attempt($target, $now, $stats, false, fn () => $this->sendLinkedIn($target, $now));
                break;
            case Action::RetryNow:
                $this->attempt($target, $now, $stats, false, fn () => $this->sendNow($target, $now));
                break;
            case Action::CatchUp:
                $target->update(['late_days' => $target->late_days + 1]);
                if ($target->network === Network::Instagram) {
                    $this->instagramSender()->abandon($target);
                }
                if ($target->network === Network::LinkedInOrganization) {
                    $this->linkedin?->abandon($target);
                }
                $this->attempt($target, $now, $stats, true, fn () => $this->sendNow($target, $now));
                break;
            case Action::Nothing:
                break;
        }

        return false;
    }

    private function attempt(PostTarget $target, CarbonImmutable $now, array &$stats, bool $catchUp, callable $send): void
    {
        $post = $target->post;
        try {
            $send();
        } catch (PublishBlocked) {
            return;
        } catch (SendCancelled) {
            $this->takeBack($target->refresh(), 'approval changed while sending');
            // Only the LinkedIn approval lapsed: the LinkedIn version waits for it again, the post stays approved.
            if ($target->network !== Network::LinkedInOrganization || ! $this->approval->stillApproved($post->fresh())) {
                $this->withdrawApproval($target);
            }

            return;
        } catch (Throwable $e) {
            $this->failure($target, $e, $now, $stats, $catchUp);

            return;
        }
        $target->refresh();
        if ($target->state !== TargetState::Failed && ($target->attempts > 0 || $target->next_attempt_at !== null)) {
            $target->update(['attempts' => 0, 'next_attempt_at' => null]);
        }
        Activity::record($post->brand, $post, 'send step done', ['network' => $target->network->value, 'state' => $target->state->value], 'publisher');
        if ($target->state === TargetState::Published) {
            $stats['done']++;
            $label = $target->network->label();
            $late = $target->late_days > 0 ? ' late' : '';
            Activity::record($post->brand, $post, 'published', ['network' => $target->network->value, 'link' => $target->permalink, 'late_days' => $target->late_days], 'publisher');
            $this->notifier->published($target, "{$label}: published{$late}.".($target->permalink ? " {$target->permalink}" : ''));
        }
    }

    private function sendNow(PostTarget $target, CarbonImmutable $now): void
    {
        if ($target->network === Network::FacebookPage) {
            $post = $target->post;
            $postNow = ($target->work['post_now'] ?? false) === true;
            if ($now->lessThan($post->scheduled_at) && ! $postNow) {
                $this->facebook->handOver($target, $post->scheduled_at);
            } else {
                $this->facebook->publishNow($target);
            }

            return;
        }
        if ($target->network === Network::LinkedInOrganization) {
            $this->sendLinkedIn($target, $now);

            return;
        }
        if (blank($target->container_id)) {
            $this->prepareInstagram($target, $now);

            return;
        }
        $this->instagramSender()->publish($target);
    }

    /** Prepares Instagram, and publishes straight away when the post time has come. */
    private function prepareInstagram(PostTarget $target, CarbonImmutable $now): void
    {
        if (blank($target->container_id)) {
            $this->instagramSender()->prepare($target);
        }
        $target->refresh();
        $due = $now->greaterThanOrEqualTo($target->post->scheduled_at) || ($target->work['post_now'] ?? false) === true;
        if ($due && $target->state === TargetState::Queued) {
            $this->instagramSender()->publish($target);
        }
    }

    /** Uploads LinkedIn's file when it is not ready (or no longer current), and creates the post once it is due. */
    private function sendLinkedIn(PostTarget $target, CarbonImmutable $now): void
    {
        $sender = $this->linkedInSender();
        if (! $sender->prepared($target)) {
            $sender->prepare($target);
        }
        $target->refresh();
        $due = $now->greaterThanOrEqualTo($target->post->scheduled_at) || ($target->work['post_now'] ?? false) === true;
        // A retry or catch-up finds the version Failed or Late rather than Queued: due is due.
        if ($due && $target->state !== TargetState::Published) {
            $sender->publish($target);
        }
    }

    /** False for a LinkedIn version whose own approval is missing or no longer matches; true for every other version. */
    private function linkedInCleared(PostTarget $target): bool
    {
        return $target->network !== Network::LinkedInOrganization || $this->approval->linkedInApproved($target->fresh());
    }

    private function failure(PostTarget $target, Throwable $e, CarbonImmutable $now, array &$stats, bool $catchUp): void
    {
        $post = $target->post;
        $transient = $e instanceof MetaError || $e instanceof LinkedInError ? $e->transient() : $e instanceof TemporaryFailure;
        $text = $e instanceof MetaError || $e instanceof LinkedInError ? $e->plain() : $e->getMessage();
        $work = $target->fresh()->work ?? [];
        Activity::record($post->brand, $post, 'send failed', ['network' => $target->network->value, 'error' => $text, 'transient' => $transient, 'catch_up' => $catchUp], 'publisher');

        if ($transient && $catchUp) {
            $next = $this->planner->dayStart($target, $now)->addDay()->utc();
            $target->update(['state' => TargetState::Late, 'last_error' => $text, 'next_attempt_at' => $next]);
            if ($next->greaterThanOrEqualTo($this->planner->windowEnd($target))) {
                $this->giveUp($target, $stats);
            }

            return;
        }
        if ($transient) {
            $attempts = $target->attempts + 1;
            $next = $this->planner->nextRetryAt($attempts, $now);
            // Out of quick retries but the post time is still ahead: keep trying every 30 minutes, it is not late.
            if ($next === null && $now->lessThan($post->scheduled_at)) {
                $next = $now->addMinutes(30);
            }
            $target->update(['state' => TargetState::Failed, 'attempts' => $attempts, 'last_error' => $text, 'next_attempt_at' => $next]);

            return;
        }
        $this->instagram?->cleanRelay($target);
        $work['permanent'] = true;
        $target->update(['state' => TargetState::Failed, 'last_error' => $text, 'next_attempt_at' => null, 'work' => $work]);
        $stats['failed']++;
        $this->notifier->failed($target, "{$target->network->label()}: {$text}");
    }

    private function markLate(PostTarget $target, CarbonImmutable $now, array &$stats): void
    {
        $post = $target->post;
        $this->abandonPrepared($target);
        $target->update(['state' => TargetState::Late, 'next_attempt_at' => null]);
        $stats['late']++;
        Activity::record($post->brand, $post, 'not sent on time', ['network' => $target->network->value], 'publisher');
        if ($now->lessThan($this->planner->windowEnd($target))) {
            $this->notifier->late($target, "{$target->network->label()}: the post was not sent on time. The app will try again from the next day, for up to {$this->days()} days.");
        }
    }

    private function giveUp(PostTarget $target, array &$stats): void
    {
        $post = $target->post;
        $this->abandonPrepared($target);
        $target->update(['state' => TargetState::Missed, 'next_attempt_at' => null]);
        $stats['missed']++;
        Activity::record($post->brand, $post, 'missed', ['network' => $target->network->value, 'late_days' => $target->late_days], 'publisher');
        $this->notifier->missed($target, "{$target->network->label()}: the post could not be sent in {$this->days()} days. Open Missed posts to post it now or choose a new time.");
    }

    /** Facebook publishes a handed-over post itself; this notices that it did, or that it did not. */
    private function confirmFacebook(PostTarget $target, CarbonImmutable $now, array &$stats): void
    {
        $at = $target->post->scheduled_at;
        if ($now->lessThan($at->addMinutes(5))) {
            return;
        }
        $overdue = $now->greaterThanOrEqualTo($at->addMinutes(60));
        $info = ['public' => false, 'permalink' => null];
        $error = null;
        try {
            $info = $this->facebook->status($target);
        } catch (Throwable $e) {
            $error = $e instanceof MetaError ? $e->plain() : $e->getMessage();
        }
        // Facebook could not be asked (no connection yet after waking, for example): the post is not failed, ask again next pass.
        if ($error !== null) {
            $target->update(['last_error' => "Could not check Facebook yet: {$error}"]);

            return;
        }
        $public = $info['public'];
        if ($public) {
            $target->update(['state' => TargetState::Published, 'permalink' => $info['permalink'], 'published_at' => $at, 'last_error' => null]);
            $stats['done']++;
            Activity::record($target->post->brand, $target->post, 'published', ['network' => 'facebook_page', 'link' => $info['permalink']], 'publisher');
            $this->notifier->published($target, 'Facebook: published.'.($info['permalink'] ? " {$info['permalink']}" : ''));

            return;
        }
        if ($overdue) {
            $work = $target->work ?? [];
            $work['permanent'] = true;
            $text = 'Facebook has not published the scheduled post an hour after its time: check the Page.';
            $target->update(['state' => TargetState::Failed, 'last_error' => $text, 'work' => $work]);
            $stats['failed']++;
            $this->notifier->failed($target, "Facebook: {$text}");
        }
    }

    /**
     * Whether what Facebook holds still matches the approved post. A copy made from older content is taken back,
     * one with an old time is moved; either way the old copy never publishes unnoticed.
     */
    private function facebookCopyMatches(PostTarget $target, CarbonImmutable $now): bool
    {
        $held = $target->work['fb_held'] ?? null;
        if (! is_array($held) || $this->facebook === null) {
            return true;
        }
        $post = $target->post;
        if (($held['fingerprint'] ?? null) !== $this->approval->fingerprint($post)) {
            $this->takeBack($target, 'what Facebook holds no longer matches the post');

            return false;
        }
        if (($held['at'] ?? null) !== $post->scheduled_at->utc()->toIso8601String()) {
            try {
                $this->facebook->reschedule($target, $post->scheduled_at);
            } catch (Throwable) {
                $this->takeBack($target, 'the time on Facebook could not be moved');

                return false;
            }
        }

        return true;
    }

    private function takeBack(PostTarget $target, string $why): void
    {
        $post = $target->post;
        try {
            if ($target->state === TargetState::HandedToFacebook && $this->facebook !== null) {
                $this->facebook->withdraw($target);
            } elseif ($target->state === TargetState::Queued) {
                $this->abandonPrepared($target);
            }
        } catch (Throwable $e) {
            $target->update(['last_error' => 'Could not take the post back from '.$target->network->label().': check the Page.']);
        }
        Activity::record($post->brand, $post, $why, ['network' => $target->network->value], 'publisher');
    }

    /** The approval no longer covers what would be sent: back to "waiting for approval", with a notice. */
    private function withdrawApproval(PostTarget $target): void
    {
        $post = $target->post->fresh();
        if ($post->state !== PostState::Approved) {
            return;
        }
        if (! $this->approval->reopenIfChanged($post, 'publisher')) {
            $reason = collect($this->approval->problems($post, checkTime: false))->first(fn ($p) => $p->blocks())?->message ?? 'it can no longer be sent';
            $this->approval->withdraw($post, 'publisher', $reason);
        }
        $this->notifier->failed($target, "{$target->network->label()}: the post was not sent because it changed or can no longer be sent. Approve it again.");
    }

    /** @return bool false when the version turned out to be published already (nothing to resend) */
    private function reset(PostTarget $target, bool $postNow): bool
    {
        // A Facebook copy that is already public must not be posted again; a scheduled one is taken back first.
        if ($target->network === Network::FacebookPage && filled($target->external_id) && $this->facebook !== null) {
            try {
                $this->facebook->withdraw($target);
            } catch (Throwable $e) {
                throw new ApprovalRefused('Facebook could not be checked just now: try again in a minute.');
            }
            if ($target->refresh()->state === TargetState::Published) {
                return false;
            }
        }
        $work = $target->work ?? [];
        // The owner has read the "check" message: the double-post guards are cleared on purpose.
        unset($work['permanent'], $work['publish_started_at'], $work['fb_started_at'], $work['post_now'], $work['post_now_at'], $work['fb_held']);
        if ($postNow) {
            $work['post_now'] = true;
            $work['post_now_at'] = CarbonImmutable::now()->toIso8601String();
        }
        $target->update([
            'state' => TargetState::Waiting, 'attempts' => 0, 'late_days' => 0, 'next_attempt_at' => null,
            'last_error' => null, 'work' => $work,
        ]);
        $this->abandonPrepared($target);

        return true;
    }

    /** Forgets what Instagram or LinkedIn prepared for this version (nothing public exists yet). */
    private function abandonPrepared(PostTarget $target): void
    {
        match ($target->network) {
            Network::Instagram => $this->instagram?->abandon($target),
            Network::LinkedInOrganization => $this->linkedin?->abandon($target),
            default => null,
        };
    }

    private function dryRun(PostTarget $target, CarbonImmutable $now, array &$stats): void
    {
        $post = $target->post;
        if ($post->state !== PostState::Approved || ! $this->linkedInCleared($target)) {
            return;
        }
        $action = $this->planner->plan($target, $now);
        if ($action === Action::Nothing) {
            return;
        }
        $line = 'dry run: would '.self::LABELS[$action->value];
        $subject = $target->network->label();
        $exists = Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->where('action', $line)->exists();
        $stats['lines'][] = "Post {$post->id} ({$subject}): {$line}";
        if (! $exists) {
            Activity::record($post->brand, $post, $line, ['network' => $target->network->value], 'publisher');
        }
    }

    private function instagramSender(): InstagramSender
    {
        return $this->instagram ?? throw new \RuntimeException('Set up the Hostinger folder first: Instagram posts go through it.');
    }

    private function linkedInSender(): LinkedInSender
    {
        return $this->linkedin ?? throw new \RuntimeException('LinkedIn sending is not set up in this app.');
    }

    private function days(): int
    {
        return (int) config('smm.publishing.catch_up_days');
    }

    /** @return resource|null */
    private function lock()
    {
        $dir = app('smm.data_dir').DIRECTORY_SEPARATOR.'run';
        File::ensureDirectoryExists($dir);
        $handle = fopen($dir.DIRECTORY_SEPARATOR.'publish.lock', 'c');
        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            return null;
        }

        return $handle;
    }
}
