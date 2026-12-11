<?php

namespace App\Domain\Websites;

use App\Enums\Network;
use App\Enums\PickState;
use App\Enums\TargetState;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Post;
use App\Models\Website;
use App\Models\WebsitePick;
use App\Support\Bell;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sends the picked posts to each website and takes unpicked ones off (SM-012, #50). Runs while the app is open
 * (at most once a minute, only when there is work), in the 09:00 daily run (with a compare against what each
 * site holds) and on "Send now". A site still on its hand-made list gets its first posts in one pass, only once
 * every picked post's picture is ready, so it never shows a half-filled section.
 */
final class WebsiteSender
{
    /** How long the open app keeps looking for a just-published post that Meta has not returned yet. */
    public const WAIT_FOR_META_MINUTES = 60;

    private CarbonImmutable $now;

    private bool $daily = false;

    /** @var array{sent: int, removed: int, failed: int, skipped: int} */
    private array $stats = ['sent' => 0, 'removed' => 0, 'failed' => 0, 'skipped' => 0];

    public function __construct(private readonly SiteClient $client, private readonly NetworkPostSync $sync) {}

    public static function make(): self
    {
        return new self(SiteClient::make(), NetworkPostSync::make());
    }

    /** @return array{sent: int, removed: int, failed: int, skipped: int} */
    public function run(?CarbonImmutable $now = null, bool $compare = false): array
    {
        $this->now = $now ?? CarbonImmutable::now();
        $this->daily = $compare;
        $this->stats = ['sent' => 0, 'removed' => 0, 'failed' => 0, 'skipped' => 0];
        $lock = Cache::lock('smm-websites-send', 3600);
        if (! $lock->get()) {
            return $this->stats;
        }
        try {
            foreach (Brand::query()->whereHas('websites')->get() as $brand) {
                $this->readJustPublished($brand);
                Picks::adopt($brand);
                $this->takeOffGone($brand);
                foreach ($brand->websites()->orderBy('id')->get() as $site) {
                    if (! $site->hasKey()) {
                        $this->stats['skipped']++;

                        continue;
                    }
                    if ($compare) {
                        $this->compare($site);
                    }
                    $this->removals($site);
                    $this->sends($site);
                }
            }
        } finally {
            $lock->release();
        }

        return $this->stats;
    }

    /** A cheap check: is there anything to send, take off or read now? */
    public static function hasWork(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        $withKey = Website::query()->whereNotNull('key')->select('id');
        $picks = WebsitePick::query()->whereIn('website_id', $withKey);

        if ((clone $picks)->whereNotNull('network_post_id')->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('wanted', true)->where('state', PickState::Waiting))
            ->orWhere(fn ($q) => $q->where('state', PickState::Removing)->where(fn ($q) => $q->whereNull('next_attempt_at')->where('attempts', 0)->orWhere('next_attempt_at', '<=', $now)))
            ->orWhere(fn ($q) => $q->where('wanted', true)->where('state', PickState::Failed)->where('next_attempt_at', '<=', $now))
        )->exists()) {
            return true;
        }
        // A refused key that was saved again since.
        foreach ((clone $picks)->where('state', PickState::Failed)->whereNull('next_attempt_at')->with('website')->get() as $pick) {
            if ($pick->website->key_saved_at !== null && $pick->website->key_saved_at->greaterThan($pick->updated_at)) {
                return true;
            }
        }
        // A tick on a post that went live in the last hour but whose live row is not read yet. After an hour
        // (Meta may never return it) the daily run keeps trying, so the open app does not start a send every minute.
        $waitingPosts = (clone $picks)->where('wanted', true)->whereNotNull('post_id')->whereNull('network_post_id')->pluck('post_id');
        $since = $now->subMinutes(self::WAIT_FOR_META_MINUTES);

        return Post::query()->whereIn('id', $waitingPosts)
            ->whereHas('targets', fn ($q) => $q->where('state', TargetState::Published)->where(fn ($q) => $q
                ->where('published_at', '>=', $since)
                ->orWhere(fn ($q) => $q->whereNull('published_at')->where('updated_at', '>=', $since))))
            ->exists();
    }

    private function readJustPublished(Brand $brand): void
    {
        $postIds = WebsitePick::query()->whereNotNull('post_id')->whereNull('network_post_id')->where('wanted', true)
            ->whereIn('website_id', $brand->websites()->select('id'))->distinct()->pluck('post_id');
        foreach (Post::query()->whereIn('id', $postIds)->with('targets')->get() as $post) {
            if (Picks::liveRow($post) !== null) {
                continue;
            }
            $targets = $post->targets->where('state', TargetState::Published)->filter(fn ($t) => filled($t->external_id))
                ->sortBy(fn ($t) => $t->network === Network::Instagram ? 0 : 1);
            foreach ($targets as $target) {
                try {
                    if ($this->sync->syncOne($target) !== null) {
                        break;
                    }
                } catch (Throwable) {
                    // Meta not reachable now: the tick waits for the next pass.
                }
            }
        }
    }

    private function takeOffGone(Brand $brand): void
    {
        $gone = NetworkPost::query()->where('brand_id', $brand->id)->whereNotNull('gone_at')
            ->whereHas('picks', fn ($q) => $q->where('wanted', true))->with('picks.website')->get();
        foreach ($gone as $post) {
            $sites = [];
            foreach ($post->picks->where('wanted', true) as $pick) {
                $sites[] = $pick->website->short_name;
                $pick->update(['wanted' => false, 'state' => $pick->sent_at !== null ? PickState::Removing : PickState::Off, 'attempts' => 0, 'next_attempt_at' => null]);
            }
            $network = $post->network === Network::Instagram ? 'Instagram' : 'Facebook';
            $day = $post->posted_at?->setTimezone('Asia/Kolkata')->format('j M Y') ?? 'an earlier day';
            $this->bell($brand, 'Website post taken off', "{$network} post of {$day} was deleted, so it was taken off ".implode(' and ', $sites).'.', 'warning');
        }
    }

    private function compare(Website $site): void
    {
        try {
            $held = $this->client->list($site);
        } catch (SiteError) {
            return;
        }
        $picks = $site->picks()->whereNotNull('network_post_id')->with('networkPost')->get()
            ->keyBy(fn (WebsitePick $p): string => $p->networkPost->siteId());
        foreach ($held as $id) {
            $pick = $picks->get($id);
            if (! preg_match('/^(ig|fb)-/', $id) || ($pick !== null && ($pick->wanted || $pick->state === PickState::Removing))) {
                continue;
            }
            try {
                $this->client->remove($site, $id);
                $this->stats['removed']++;
            } catch (SiteError) {
                // Tried again in the next daily run.
            }
        }
        foreach ($picks as $id => $pick) {
            if ($pick->state === PickState::OnSite && ! in_array($id, $held, true)) {
                $pick->update(['state' => PickState::Waiting]);
            }
        }
    }

    private function removals(Website $site): void
    {
        $due = $site->picks()->where('state', PickState::Removing)->whereNotNull('network_post_id')->with('networkPost')->get()
            ->filter(fn (WebsitePick $p): bool => $this->due($p, $site));
        foreach ($due as $pick) {
            try {
                $this->client->remove($site, $pick->networkPost->siteId());
                $pick->update(['state' => PickState::Off, 'wanted' => false, 'sent_at' => null, 'sent_fingerprint' => null,
                    'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null, 'notified' => false]);
                $this->stats['removed']++;
            } catch (SiteError $e) {
                $this->failed($pick, $site, $e->plain(), $e->keyRefused(), PickState::Removing);
            }
        }
    }

    private function sends(Website $site): void
    {
        $wanted = $site->picks()->where('wanted', true)->whereNotNull('network_post_id')->with('networkPost')->get();
        $due = $wanted->filter(fn (WebsitePick $p): bool => match ($p->state) {
            PickState::OnSite => $p->sent_fingerprint !== SitePayload::fingerprint($p->networkPost),
            PickState::Waiting => true,
            PickState::Failed => $this->due($p, $site),
            default => false,
        })->sortBy(fn (WebsitePick $p) => $p->networkPost->posted_at?->getTimestamp() ?? 0)->values();
        if ($due->isEmpty()) {
            return;
        }

        $onSite = $wanted->where('state', PickState::OnSite)->count();
        if ($onSite < (int) config('smm.websites.switch_at', 3)) {
            $this->switchOver($site, $due);

            return;
        }
        foreach ($due as $pick) {
            try {
                $this->put($site, $pick, $this->picture($pick->networkPost));
            } catch (Throwable $e) {
                $this->failedFrom($pick, $site, $e);
            }
        }
    }

    /** The site still shows its hand-made list: prepare every picture first, then send them all in one pass. */
    private function switchOver(Website $site, Collection $due): void
    {
        $pictures = [];
        $broken = null;
        foreach ($due as $pick) {
            try {
                $pictures[$pick->id] = $this->picture($pick->networkPost);
            } catch (Throwable $e) {
                $broken = $pick;
                $this->failedFrom($pick, $site, $e);
                break;
            }
        }
        if ($broken !== null) {
            $day = $broken->networkPost->posted_at?->setTimezone('Asia/Kolkata')->format('j M');
            foreach ($due as $pick) {
                if ($pick->id !== $broken->id) {
                    $this->failed($pick, $site, "Held back: the picture of the {$day} post could not be prepared, and the site switches from its hand-made list only when every picked post is ready.", false, PickState::Failed, notify: false);
                }
            }

            return;
        }
        foreach ($due as $pick) {
            try {
                $this->put($site, $pick, $pictures[$pick->id]);
            } catch (Throwable $e) {
                $this->failedFrom($pick, $site, $e);
            }
        }
    }

    private function put(Website $site, WebsitePick $pick, string $webp): void
    {
        $post = $pick->networkPost;
        $this->client->put($site, SitePayload::body($post, $webp));
        $pick->update(['state' => PickState::OnSite, 'sent_at' => $this->now, 'sent_fingerprint' => SitePayload::fingerprint($post),
            'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null, 'notified' => false]);
        $this->stats['sent']++;
    }

    /** The 600 px WebP; an expired Meta link is read again once. */
    private function picture(NetworkPost $post): string
    {
        if (blank($post->picture_url)) {
            throw SiteError::plainProblem('Meta gave no picture for this post.');
        }
        try {
            $bytes = SitePicture::download((string) $post->picture_url);
        } catch (SitePictureExpired) {
            $this->sync->refreshPicture($post);
            $post->refresh();
            $bytes = SitePicture::download((string) $post->picture_url);
        }

        return SitePicture::fromBytes($bytes);
    }

    private function due(WebsitePick $pick, Website $site): bool
    {
        if ($pick->state === PickState::Removing && $pick->attempts === 0) {
            return true;
        }
        if ($pick->next_attempt_at !== null) {
            return $pick->next_attempt_at->lessThanOrEqualTo($this->now);
        }
        $keySavedSince = $site->key_saved_at !== null && $site->key_saved_at->greaterThan($pick->updated_at);

        return $keySavedSince || ($this->daily && ! str_contains((string) $pick->last_error, 'save the key again'));
    }

    private function failedFrom(WebsitePick $pick, Website $site, Throwable $e): void
    {
        match (true) {
            $e instanceof SiteError => $this->failed($pick, $site, $e->plain(), $e->keyRefused()),
            $e instanceof SitePictureExpired, $e instanceof SitePictureUnreachable => $this->failed($pick, $site, $e->getMessage(), false),
            default => $this->failed($pick, $site, 'Meta could not be reached for this post\'s picture: it will be tried again.', false),
        };
    }

    /** Retries after 1, 5 and 15 minutes, then the next daily run; a refused key waits until the key is saved again. */
    private function failed(WebsitePick $pick, Website $site, string $why, bool $keyRefused, PickState $state = PickState::Failed, bool $notify = true): void
    {
        $attempts = $pick->attempts + 1;
        $steps = (array) config('smm.websites.retry_minutes', [1, 5, 15]);
        $next = (! $keyRefused && isset($steps[$attempts - 1])) ? $this->now->addMinutes((int) $steps[$attempts - 1]) : null;
        $first = ! $pick->notified;
        $pick->update(['state' => $state, 'attempts' => $attempts, 'next_attempt_at' => $next, 'last_error' => $why, 'notified' => $pick->notified || $notify]);
        $this->stats['failed']++;
        if ($notify && $first) {
            $this->bell($site->brand, 'Website post problem', "{$site->short_name}: {$why}", 'danger');
        }
    }

    private function bell(Brand $brand, string $title, string $text, string $status): void
    {
        Bell::send(Notification::make()->title($title)->body($text)->status($status), $brand->users);
    }
}
