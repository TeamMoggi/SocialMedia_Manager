<?php

namespace App\Domain\Posts;

use App\Domain\Publishing\TargetCleanup;
use App\Domain\Publishing\WakeTasks;
use App\Enums\AccountStatus;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\TargetState;
use App\Models\Activity;
use App\Models\ConnectedAccount;
use App\Models\MediaItem;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;

/**
 * Every change of a post's approval: checking it, sending it for approval, approving it against the brand
 * rules, withdrawing it, and changing its time. Nothing is sent without approval (spec §4). Changing the
 * content of an approved post sends it back for approval; changing only its time does not.
 */
final class Approval
{
    /**
     * @param  bool|null  $linkedIn  null: every version; false: leave the LinkedIn version out (the Facebook and Instagram
     *                               gate); true: only the LinkedIn version's own problems plus the post's
     * @return list<Problem>
     */
    public function problems(Post $post, bool $checkTime = true, ?bool $linkedIn = null, bool $linkedInAccount = true): array
    {
        $post->load(['targets', 'media.mediaItem']);
        $problems = [];

        if ($post->targets->isEmpty()) {
            $problems[] = Problem::block('Choose at least one network.');
        }

        if ($post->scheduled_at === null) {
            $problems[] = Problem::block('Pick a time for the post.');
        } elseif ($checkTime && $post->scheduled_at->lessThanOrEqualTo(CarbonImmutable::now())) {
            $problems[] = Problem::block('The time has passed; pick a time in the future.');
        }

        foreach (AiLabel::unanswered($post) as $item) {
            /** @var MediaItem $item */
            $problems[] = Problem::block("Answer 'shows people' for '{$item->fileName()}' in the Library (it is AI-made).");
        }

        $files = $post->media->map(fn (PostMedia $media): array => $media->toRuleFile())->all();
        foreach ($post->targets as $target) {
            /** @var PostTarget $target */
            $isLinkedIn = $target->network === Network::LinkedInOrganization;
            if ($linkedIn !== null && $isLinkedIn !== $linkedIn) {
                continue;
            }
            $prefix = self::prefix($target->network);
            if ($isLinkedIn) {
                if ($linkedInAccount) {
                    array_push($problems, ...$this->linkedInAccountProblems($post, $prefix));
                }
            } elseif (! $this->connected($post, $target->network)) {
                $what = $target->network === Network::FacebookPage ? 'the Facebook Page' : 'Instagram';
                $problems[] = Problem::block("{$prefix}connect {$what} on the Meta page first.");
            }
            $target->setRelation('post', $post);
            foreach (MediaRules::check($target->type, $files, CaptionBuilder::for($target), $target->link, $target->title) as $problem) {
                $problems[] = $problem->withPrefix($prefix);
            }
        }

        return $problems;
    }

    public function submit(Post $post, string $by): void
    {
        if ($post->state !== PostState::Draft) {
            return;
        }
        $post->update(['state' => PostState::AwaitingApproval]);
        Activity::record($post->brand, $post, 'sent for approval', [], $by);
    }

    /** @param list<string> $ticked the checklist items the owner ticked */
    public function approve(Post $post, array $ticked, string $by): void
    {
        if (! in_array($post->state, [PostState::Draft, PostState::AwaitingApproval], true)) {
            throw new ApprovalRefused('Only a draft or a post waiting for approval can be approved.');
        }
        $required = $this->requireChecklist($post, $ticked);
        foreach ($this->problems($post) as $problem) {
            if ($problem->blocks()) {
                throw new ApprovalRefused("This post can't be approved yet: {$problem->message}");
            }
        }

        $post->update([
            'state' => PostState::Approved,
            'approved_at' => CarbonImmutable::now(),
            'approved_by' => $by,
            'checklist' => array_map(fn (string $item): array => ['item' => $item, 'ticked' => true], $required),
            'approved_fingerprint' => $this->fingerprint($post),
        ]);
        $this->stampLinkedIn($post, $by);
        Activity::record($post->brand, $post, 'approved', ['checklist' => $required], $by);
        app(WakeTasks::class)->sync();
    }

    public function withdraw(Post $post, string $by, string $reason): void
    {
        if ($post->state !== PostState::Approved) {
            return;
        }
        $post->update([
            'state' => PostState::AwaitingApproval,
            'approved_at' => null,
            'approved_by' => null,
            'checklist' => null,
            'approved_fingerprint' => null,
        ]);
        // A post already handed to Facebook or prepared on Instagram is taken back (SM-010).
        $cleanup = app(TargetCleanup::class);
        foreach ($post->targets()->get() as $target) {
            $cleanup->release($target->setRelation('post', $post));
        }
        // The LinkedIn version's own approval goes with the post's.
        $post->targets()->where('network', Network::LinkedInOrganization)
            ->update(['approved_fingerprint' => null, 'approved_at' => null, 'approved_by' => null]);
        Activity::record($post->brand, $post, 'approval withdrawn', ['reason' => $reason], $by);
        app(WakeTasks::class)->sync();
    }

    /**
     * Sends an approved post back for approval if its content changed since it was approved. When only its LinkedIn
     * version changed, only that version waits for approval again; Facebook and Instagram are untouched (spec §7.3).
     *
     * @return bool true when something went back for approval
     */
    public function reopenIfChanged(Post $post, string $by): bool
    {
        if ($post->state !== PostState::Approved) {
            return false;
        }
        if ($this->fingerprint($post) !== $post->approved_fingerprint) {
            $this->withdraw($post, $by, 'the post changed');

            return true;
        }
        $linkedin = $this->linkedInTarget($post);
        if ($linkedin === null || $linkedin->approved_fingerprint === null
            || hash_equals($linkedin->approved_fingerprint, (string) $this->linkedInFingerprint($post))) {
            return false;
        }
        $linkedin->update(['approved_fingerprint' => null, 'approved_at' => null, 'approved_by' => null]);
        app(TargetCleanup::class)->release($linkedin->setRelation('post', $post));
        Activity::record($post->brand, $post, 'LinkedIn version changed, waiting for approval', [], $by);
        app(WakeTasks::class)->sync();

        return true;
    }

    /**
     * Approves the LinkedIn version of an approved post on its own, against the same brand rules (spec §7.3): used when
     * the version was added or changed after the post was approved.
     *
     * @param  list<string>  $ticked
     */
    public function approveLinkedIn(Post $post, array $ticked, string $by): void
    {
        if ($post->state !== PostState::Approved) {
            throw new ApprovalRefused('Approve the post first: its LinkedIn version is approved with it.');
        }
        if ($this->linkedInTarget($post) === null) {
            throw new ApprovalRefused('This post has no LinkedIn version.');
        }
        $required = $this->requireChecklist($post, $ticked);
        foreach ($this->problems($post, true, linkedIn: true) as $problem) {
            if ($problem->blocks()) {
                throw new ApprovalRefused("The LinkedIn version can't be approved yet: {$problem->message}");
            }
        }
        $this->stampLinkedIn($post, $by);
        Activity::record($post->brand, $post, 'LinkedIn version approved', ['checklist' => $required], $by);
        app(WakeTasks::class)->sync();
    }

    /** The LinkedIn gate: the post is still approved and its LinkedIn version is exactly what was approved. */
    public function linkedInApproved(PostTarget $target): bool
    {
        if ($target->network !== Network::LinkedInOrganization || $target->approved_fingerprint === null) {
            return false;
        }
        $post = Post::find($target->post_id);

        return $post !== null
            && $this->stillApproved($post)
            && hash_equals($target->approved_fingerprint, (string) $this->linkedInFingerprint($post))
            // The account is left out on purpose: a key that ended must fail loudly when sending (a pop-up and the
            // Missed list), not leave the version silently "waiting for approval" (final review, 8 Dec 2026).
            && ! MediaRules::hasBlock($this->problems($post, checkTime: false, linkedIn: true, linkedInAccount: false));
    }

    /** What the LinkedIn version's approval covers: the media in order, the AI label, and the version as it will be sent. */
    public function linkedInFingerprint(Post $post): ?string
    {
        $post->load(['targets', 'media']);
        $target = $this->linkedInTarget($post);
        if ($target === null) {
            return null;
        }
        $target->setRelation('post', $post);

        return hash('sha256', (string) json_encode([
            $this->mediaList($post), AiLabel::applies($post),
            $target->type->value, (string) $target->caption, (string) $target->title, CaptionBuilder::for($target),
        ]));
    }

    /** The post is approved and has a LinkedIn version that still waits for its own approval (added or changed later). */
    public function linkedInWaiting(Post $post): bool
    {
        if ($post->state !== PostState::Approved) {
            return false;
        }
        $target = $this->linkedInTarget($post);

        return $target !== null && $target->state !== TargetState::Published && ! $this->linkedInApproved($target);
    }

    public function linkedInTarget(Post $post): ?PostTarget
    {
        $post->loadMissing('targets');

        return $post->targets->first(fn (PostTarget $t): bool => $t->network === Network::LinkedInOrganization);
    }

    /** Changes only the time; an approved post stays approved. */
    public function reschedule(Post $post, CarbonImmutable $utc, string $by): void
    {
        if ($utc->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw new ApprovalRefused('Pick a time in the future.');
        }
        $zone = $post->brand->timezone ?: (string) config('smm.display_timezone');
        $from = $post->scheduled_at?->setTimezone($zone)->format('j M Y, H:i');
        $post->update(['scheduled_at' => $utc]);
        // Facebook gets the new time (or the scheduled copy is taken back); Instagram is prepared again later.
        $cleanup = app(TargetCleanup::class);
        foreach ($post->targets()->get() as $target) {
            $cleanup->moved($target->setRelation('post', $post), $utc);
        }
        Activity::record($post->brand, $post, 'time changed', ['from' => $from, 'to' => $utc->setTimezone($zone)->format('j M Y, H:i')], $by);
        app(WakeTasks::class)->sync();
    }

    /**
     * What the post's approval covers: the caption, the Facebook and Instagram versions as they will be sent (final
     * caption, with the AI line) and the media in order, plus whether the AI label applies. Not the time, and not the
     * LinkedIn version, which has its own fingerprint (linkedInFingerprint, spec §7.3).
     */
    public function fingerprint(Post $post): string
    {
        $post->load(['targets', 'media']);
        $targets = $post->targets
            ->reject(fn (PostTarget $t): bool => $t->network === Network::LinkedInOrganization)
            ->sortBy(fn (PostTarget $t): string => $t->network->value)
            ->map(function (PostTarget $t) use ($post): array {
                $t->setRelation('post', $post);

                return [$t->network->value, $t->type->value, (string) $t->caption, (string) $t->link, CaptionBuilder::for($t)];
            })
            ->values()
            ->all();

        return hash('sha256', json_encode([(string) $post->caption, $targets, $this->mediaList($post), AiLabel::applies($post)]));
    }

    /**
     * The gate the publisher (part 3) checks right before handing a post over or publishing it: approved, nothing
     * changed since, and nothing that blocks it now (its time passing is not a reason). LinkedIn problems never stop
     * Facebook and Instagram; the LinkedIn version has its own gate, linkedInApproved().
     */
    public function stillApproved(Post $post): bool
    {
        return $post->state === PostState::Approved
            && $post->approved_fingerprint !== null
            && hash_equals($post->approved_fingerprint, $this->fingerprint($post))
            && ! MediaRules::hasBlock($this->problems($post, checkTime: false, linkedIn: false));
    }

    /**
     * After a Library file's labels change: every approved post using it whose content changed (for example the AI
     * line) or that is now blocked (for example "shows people" not answered) goes back for approval.
     *
     * @return int how many posts went back
     */
    public function recheckFor(MediaItem $item, string $by): int
    {
        $count = 0;
        $posts = Post::query()
            ->where('state', PostState::Approved)
            ->whereHas('media', fn ($q) => $q->where('media_item_id', $item->id))
            ->get();
        foreach ($posts as $post) {
            if (! $this->stillApproved($post)) {
                $this->withdraw($post, $by, "a Library file it uses changed: '{$item->fileName()}'");
                $count++;
            }
        }

        return $count;
    }

    private function connected(Post $post, Network $network): bool
    {
        return ConnectedAccount::query()
            ->where('brand_id', $post->brand_id)
            ->where('network', $network)
            ->whereIn('status', [AccountStatus::Connected, AccountStatus::Expiring])
            ->exists();
    }

    public static function prefix(Network $network): string
    {
        return match ($network) {
            Network::FacebookPage => 'Facebook: ',
            Network::Instagram => 'Instagram: ',
            Network::LinkedInOrganization => 'LinkedIn: ',
        };
    }

    /**
     * @param  list<string>  $ticked
     * @return list<string> the brand rules, all ticked
     */
    private function requireChecklist(Post $post, array $ticked): array
    {
        $required = $post->brand->approvalChecklist();
        $given = array_values(array_unique(array_map('strval', $ticked)));
        sort($given);
        $wanted = $required;
        sort($wanted);
        if ($given !== $wanted) {
            throw new ApprovalRefused('Tick every brand rule before approving.');
        }

        return $required;
    }

    /** @return list<array{0: ?int, 1: ?string}> the media in order, as both fingerprints see them */
    private function mediaList(Post $post): array
    {
        return $post->media->sortBy('position')->map(fn (PostMedia $m): array => [$m->media_item_id, $m->hash])->values()->all();
    }

    private function stampLinkedIn(Post $post, string $by): void
    {
        $fresh = $post->fresh();
        $this->linkedInTarget($fresh)?->update([
            'approved_fingerprint' => $this->linkedInFingerprint($fresh),
            'approved_at' => CarbonImmutable::now(),
            'approved_by' => $by,
        ]);
    }

    /** @return list<Problem> the LinkedIn page must be connected, and its key should last until the post time */
    private function linkedInAccountProblems(Post $post, string $prefix): array
    {
        $account = ConnectedAccount::query()
            ->where('brand_id', $post->brand_id)
            ->where('network', Network::LinkedInOrganization)
            ->whereIn('status', [AccountStatus::Connected, AccountStatus::Expiring])
            ->first();
        if ($account === null) {
            return [Problem::block("{$prefix}connect LinkedIn on the LinkedIn page first.")];
        }
        if ($post->scheduled_at !== null && $account->token_expires_at !== null && $account->token_expires_at->lessThan($post->scheduled_at)) {
            $zone = $post->brand->timezone ?: (string) config('smm.display_timezone');

            return [Problem::warn("{$prefix}the LinkedIn key ends on {$account->token_expires_at->setTimezone($zone)->format('j M Y')}, before this post: reconnect LinkedIn first.")];
        }

        return [];
    }
}
