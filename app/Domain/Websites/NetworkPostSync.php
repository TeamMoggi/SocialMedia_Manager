<?php

namespace App\Domain\Websites;

use App\Domain\Meta\MetaError;
use App\Domain\Meta\MetaGraph;
use App\Domain\Posts\AiLabel;
use App\Enums\Network;
use App\Enums\TargetState;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\NetworkPost;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;

/**
 * Reads the brand's live Instagram and Facebook posts from Meta (read only) into network_posts, whoever made
 * them. Links the app's own posts, hides the Facebook twin of an app post shown as its Instagram row, copies the
 * AI tick once, never touches the website details, and marks a post gone only after a complete read (SM-012).
 */
final class NetworkPostSync
{
    public const IG_FIELDS = 'id,timestamp,caption,media_type,media_product_type,permalink,media_url,thumbnail_url,children{media_url,media_type,thumbnail_url}';

    public const FB_FIELDS = 'id,created_time,message,permalink_url,full_picture,status_type';

    public function __construct(private readonly MetaGraph $graph) {}

    public static function make(): self
    {
        return new self(MetaGraph::make());
    }

    /** @return array{new: int, updated: int, gone: int} */
    public function syncBrand(Brand $brand): array
    {
        $result = ['new' => 0, 'updated' => 0, 'gone' => 0];
        foreach ([Network::Instagram, Network::FacebookPage] as $network) {
            $account = $this->account($brand, $network);
            if ($account === null) {
                continue;
            }
            $seen = [];
            // A failing page throws here: what was read so far is kept, nothing is marked gone.
            foreach ($this->readAll($account) as $item) {
                $row = $this->store($brand, $network, $item, $result);
                $seen[] = $row->id;
            }
            // An empty read (another account connected, a Meta hiccup) never marks posts gone: that would take
            // every post off the websites at once. A post really deleted is still caught at the next normal read.
            if ($seen === []) {
                continue;
            }
            $result['gone'] += NetworkPost::query()
                ->where('brand_id', $brand->id)->where('network', $network)
                ->whereNull('gone_at')->whereNotIn('id', $seen)
                ->update(['gone_at' => now()]);
        }
        $this->linkTwins($brand);

        return $result;
    }

    /** Reads one published app post by its id; null when Meta does not return it (yet). */
    public function syncOne(PostTarget $target): ?NetworkPost
    {
        $brand = $target->post->brand;
        $account = $this->account($brand, $target->network);
        if ($account === null || blank($target->external_id)) {
            return null;
        }
        try {
            $item = $this->graph->get((string) $target->external_id, ['fields' => $this->fields($target->network)], (string) $account->access_token);
        } catch (MetaError $e) {
            if ($e->code() === 100) {
                return null;
            }
            throw $e;
        }
        if (! isset($item['id'])) {
            return null;
        }
        $result = ['new' => 0, 'updated' => 0, 'gone' => 0];
        $row = $this->store($brand, $target->network, $item, $result, $target);
        $this->linkTwins($brand);

        return $row->fresh();
    }

    /** Meta's picture links expire: read a fresh one for this post. */
    public function refreshPicture(NetworkPost $post): void
    {
        $account = $this->account($post->brand, $post->network);
        if ($account === null) {
            return;
        }
        $item = $this->graph->get($post->external_id, ['fields' => $this->fields($post->network)], (string) $account->access_token);
        $post->update(['picture_url' => $this->picture($post->network, $item)]);
    }

    /** @return iterable<array> */
    private function readAll(ConnectedAccount $account): iterable
    {
        $instagram = $account->network === Network::Instagram;
        $path = $account->external_id.($instagram ? '/media' : '/posts');
        $query = ['fields' => $this->fields($account->network), 'limit' => $instagram ? 50 : 100];
        for ($guard = 0; $guard < 100; $guard++) {
            $page = $this->graph->get($path, $query, (string) $account->access_token);
            foreach ((array) ($page['data'] ?? []) as $item) {
                yield $item;
            }
            $after = $page['paging']['cursors']['after'] ?? null;
            if (empty($page['paging']['next']) || $after === null) {
                return;
            }
            $query['after'] = $after;
        }
    }

    private function store(Brand $brand, Network $network, array $item, array &$result, ?PostTarget $target = null): NetworkPost
    {
        $values = [
            'brand_id' => $brand->id,
            'permalink' => $item['permalink'] ?? $item['permalink_url'] ?? null,
            'posted_at' => $this->time($item['timestamp'] ?? $item['created_time'] ?? null),
            'kind' => $this->kind($network, $item),
            'caption' => $item['caption'] ?? $item['message'] ?? null,
            'picture_url' => $this->picture($network, $item),
            'gone_at' => null,
        ];
        $target ??= $this->appTarget($network, (string) $item['id'], $values['permalink']);
        if ($target !== null) {
            $values['post_target_id'] = $target->id;
        }

        $row = NetworkPost::query()->where('network', $network)->where('external_id', (string) $item['id'])->first();
        if ($row === null) {
            // The AI tick is copied once: the app's own rule for its posts, off for posts made elsewhere.
            $values['ai'] = $target !== null && AiLabel::applies($target->post);
            $row = NetworkPost::create($values + ['network' => $network, 'external_id' => (string) $item['id']]);
            $result['new']++;
        } else {
            $row->update($values);
            $result['updated']++;
        }

        return $row;
    }

    /** The app's published version of this post, matched by id or (Facebook photo ids differ from post ids) by link. */
    private function appTarget(Network $network, string $id, ?string $permalink): ?PostTarget
    {
        $query = PostTarget::query()->where('network', $network)->where('state', TargetState::Published);
        $byId = (clone $query)->where('external_id', $id)->first();
        if ($byId !== null || $permalink === null) {
            return $byId;
        }
        $key = PostLink::key($permalink);

        return $key === null ? null : (clone $query)->whereNotNull('permalink')->get()
            ->first(fn (PostTarget $t): bool => PostLink::key((string) $t->permalink) === $key);
    }

    /** An app post shown on Instagram and Facebook is listed once, as its Instagram row. */
    private function linkTwins(Brand $brand): void
    {
        $facebook = NetworkPost::query()->with('target')->where('brand_id', $brand->id)
            ->where('network', Network::FacebookPage)->whereNotNull('post_target_id')->get();
        foreach ($facebook as $row) {
            $postId = $row->target?->post_id;
            $twin = $postId === null ? null : NetworkPost::query()
                ->where('network', Network::Instagram)
                ->whereIn('post_target_id', PostTarget::query()->where('post_id', $postId)->select('id'))
                ->first();
            if ($row->twin_of_id !== $twin?->id) {
                $row->update(['twin_of_id' => $twin?->id]);
            }
        }
    }

    private function kind(Network $network, array $item): string
    {
        if ($network === Network::FacebookPage) {
            return filled($item['full_picture'] ?? null) ? 'photo' : 'text';
        }
        if (($item['media_product_type'] ?? '') === 'REELS') {
            return 'reel';
        }

        return match ($item['media_type'] ?? '') {
            'CAROUSEL_ALBUM' => 'carousel',
            'VIDEO' => 'video',
            default => 'photo',
        };
    }

    private function picture(Network $network, array $item): ?string
    {
        if ($network === Network::FacebookPage) {
            return $item['full_picture'] ?? null;
        }
        if (($item['media_type'] ?? '') === 'CAROUSEL_ALBUM') {
            $children = (array) ($item['children']['data'] ?? []);
            foreach ($children as $child) {
                if (($child['media_type'] ?? '') === 'IMAGE' && filled($child['media_url'] ?? null)) {
                    return $child['media_url'];
                }
            }

            return $children[0]['thumbnail_url'] ?? $children[0]['media_url'] ?? null;
        }
        if (($item['media_type'] ?? '') === 'VIDEO') {
            return $item['thumbnail_url'] ?? null;
        }

        return $item['media_url'] ?? null;
    }

    private function time(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc();
    }

    private function fields(Network $network): string
    {
        return $network === Network::Instagram ? self::IG_FIELDS : self::FB_FIELDS;
    }

    private function account(Brand $brand, Network $network): ?ConnectedAccount
    {
        return ConnectedAccount::query()->where('brand_id', $brand->id)->where('network', $network)->first();
    }
}
