<?php

namespace App\Domain\Websites;

use App\Enums\Network;
use App\Enums\PickState;
use App\Enums\TargetState;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Post;
use App\Models\Website;
use App\Models\WebsitePick;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The owner's website ticks and website details (SM-012, #48/#49). Nothing is ticked by itself. A tick on a post
 * that is not live yet waits on the post and moves to its live row (Instagram first) once Meta returns it.
 * Website details are not part of the social post, so they never reopen its approval.
 */
final class Picks
{
    public static function set(NetworkPost $post, Website $site, bool $wanted, string $by): WebsitePick
    {
        $pick = WebsitePick::firstOrNew(['website_id' => $site->id, 'network_post_id' => $post->id]);
        self::apply($pick, $wanted);
        $pick->save();
        Activity::record($post->brand, $post, $wanted ? 'website.pick' : 'website.unpick', ['site' => $site->short_name, 'post' => $post->siteId()], $by);

        return $pick;
    }

    /** Ticks on a post that is not live yet: wanted for $websiteIds, not wanted for the brand's other websites. */
    public static function setForPost(Post $post, array $websiteIds, string $by): void
    {
        $wanted = array_map('intval', $websiteIds);
        foreach ($post->brand->websites as $site) {
            $pick = WebsitePick::firstOrNew(['website_id' => $site->id, 'post_id' => $post->id]);
            $on = in_array($site->id, $wanted, true);
            if ($pick->exists && $pick->wanted === $on) {
                continue;
            }
            self::apply($pick, $on);
            $pick->save();
            Activity::record($post->brand, $post, $on ? 'website.pick' : 'website.unpick', ['site' => $site->short_name], $by);
        }
    }

    /** The website caption, picture description and AI tick; empty text means "use the default". */
    public static function details(NetworkPost $post, ?string $caption, ?string $alt, ?bool $ai, string $by): void
    {
        $post->update([
            'website_caption' => self::nullIfBlank($caption),
            'alt' => self::nullIfBlank($alt),
            'ai' => (bool) $ai,
        ]);
        $print = SitePayload::fingerprint($post);
        $post->picks()->where('wanted', true)->whereIn('state', [PickState::OnSite, PickState::Failed])->get()
            ->filter(fn (WebsitePick $pick): bool => $pick->sent_fingerprint !== $print)
            ->each(fn (WebsitePick $pick) => $pick->update(['state' => PickState::Waiting, 'attempts' => 0, 'next_attempt_at' => null, 'notified' => false]));
        Activity::record($post->brand, $post, 'website.details', ['post' => $post->siteId()], $by);
    }

    /** Moves ticks made on posts that were not live yet onto their live rows. @return int how many moved */
    public static function adopt(Brand $brand): int
    {
        $moved = 0;
        $picks = WebsitePick::query()->whereNotNull('post_id')->whereNull('network_post_id')
            ->whereIn('website_id', $brand->websites()->select('id'))->with('post')->get();
        foreach ($picks->groupBy('post_id') as $postPicks) {
            $post = $postPicks->first()->post;
            $row = $post === null ? null : self::liveRow($post);
            if ($row === null) {
                continue;
            }
            DB::transaction(function () use ($post, $row, $postPicks, &$moved): void {
                $row->update(array_filter([
                    'website_caption' => $row->website_caption ?? $post->website_caption,
                    'alt' => $row->alt ?? $post->website_alt,
                ], fn ($v) => $v !== null) + ($post->website_ai !== null ? ['ai' => $post->website_ai] : []));
                foreach ($postPicks as $pick) {
                    $existing = WebsitePick::query()->where('website_id', $pick->website_id)->where('network_post_id', $row->id)->first();
                    if ($existing !== null) {
                        self::apply($existing, $pick->wanted);
                        $existing->save();
                        $pick->delete();
                    } else {
                        $pick->update(['network_post_id' => $row->id, 'post_id' => null]);
                    }
                    $moved++;
                }
            });
        }

        return $moved;
    }

    /** Where a post stands on the websites, e.g. "On .com ✓ · moggies.in waiting". */
    public static function stateLine(NetworkPost|Post $subject): string
    {
        if ($subject instanceof Post) {
            $row = self::liveRow($subject);
            $picks = $row !== null ? $row->picks()->with('website')->get() : WebsitePick::query()->where('post_id', $subject->id)->with('website')->get();
        } else {
            $picks = $subject->picks()->with('website')->get();
        }
        $parts = self::sorted($picks)
            ->map(function (WebsitePick $pick): ?string {
                $site = $pick->website->short_name;

                return match (true) {
                    $pick->state === PickState::Removing => "{$site} being taken off",
                    ! $pick->wanted => null,
                    $pick->state === PickState::OnSite => "On {$site} ✓",
                    $pick->state === PickState::Failed => "{$site} failed: {$pick->last_error}",
                    default => "{$site} waiting",
                };
            })
            ->filter()
            ->values();

        return $parts->isEmpty() ? 'Not on a website' : $parts->implode(' · ');
    }

    /** The live row a website shows for an app post: its Instagram row, else its Facebook row. */
    public static function liveRow(Post $post): ?NetworkPost
    {
        $rows = NetworkPost::query()->listed()->whereIn('post_target_id', $post->targets()->select('id'))->get();
        $instagram = $rows->firstWhere('network', Network::Instagram);
        if ($instagram !== null) {
            return $instagram;
        }
        // Facebook often publishes first (it posts its own scheduled copy). While the Instagram version may still
        // go out, wait for it, so the site gets the ig- id and never a Facebook copy that is hidden later.
        $instagramPending = $post->targets()->where('network', Network::Instagram)
            ->whereNotIn('state', [TargetState::Failed, TargetState::Missed])->exists();

        return $instagramPending ? null : $rows->firstWhere('network', Network::FacebookPage);
    }

    private static function apply(WebsitePick $pick, bool $wanted): void
    {
        $pick->wanted = $wanted;
        if ($wanted) {
            $pick->fill(['state' => PickState::Waiting, 'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null, 'notified' => false]);
        } else {
            // A post that reached the site is taken off it; one that never got there simply stops.
            $pick->fill(['state' => $pick->sent_at !== null ? PickState::Removing : PickState::Off, 'attempts' => 0, 'next_attempt_at' => null, 'notified' => false]);
        }
    }

    /** @param Collection<int, WebsitePick> $picks */
    private static function sorted(Collection $picks): Collection
    {
        return $picks->sortBy('website_id')->values();
    }

    private static function nullIfBlank(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
