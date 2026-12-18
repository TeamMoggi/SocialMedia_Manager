<?php

namespace App\Models;

use App\Domain\Publishing\TargetCleanup;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\TargetState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\File;

/**
 * A post: one main caption, a version per network (targets), its photos and videos in order (media), and a
 * time (stored in UTC, shown in the brand's time zone). Nothing is sent without the owner's approval.
 */
class Post extends Model
{
    protected $fillable = ['brand_id', 'caption', 'state', 'scheduled_at', 'approved_at', 'approved_by', 'checklist', 'approved_fingerprint', 'website_caption', 'website_alt', 'website_ai'];

    protected $attributes = ['state' => 'draft'];

    protected function casts(): array
    {
        return [
            'state' => PostState::class,
            'scheduled_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'checklist' => 'array',
            'website_ai' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // The copies of the post's photos and videos go with it; the files in the Library's folders stay.
        static::deleting(function (Post $post): ?bool {
            // Facebook's scheduled copy and the Hostinger files go too (published versions are left alone).
            $cleanup = app(TargetCleanup::class);
            foreach ($post->targets()->get() as $target) {
                $cleanup->release($target->setRelation('post', $post));
            }
            // A copy Facebook still holds that could not be taken back: keep the post (and its record) instead of
            // deleting the only trace of something that will still be published.
            if ($post->targets()->where('state', TargetState::HandedToFacebook->value)->exists()) {
                return false;
            }
            $post->media()->get()->each->delete();
            File::deleteDirectory($post->mediaDir());

            return null;
        });
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(PostTarget::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(PostMedia::class)->orderBy('position');
    }

    public function target(Network $network): ?PostTarget
    {
        return $this->targets->first(fn (PostTarget $target): bool => $target->network === $network);
    }

    /** Posted: approved, and every network's version is published (a post with any version still to go is not). */
    public function isPosted(): bool
    {
        return $this->state === PostState::Approved
            && $this->targets->isNotEmpty()
            && $this->targets->every(fn (PostTarget $target): bool => $target->state === TargetState::Published);
    }

    /** The same rule as isPosted(), for list filters. */
    public function scopePosted(Builder $query): void
    {
        $query->where('state', PostState::Approved->value)
            ->whereHas('targets')
            ->whereDoesntHave('targets', fn (Builder $q) => $q->where('state', '!=', TargetState::Published->value));
    }

    /** Approved but not posted yet: at least one version is still to go out (or did not go out). */
    public function scopeApprovedNotPosted(Builder $query): void
    {
        $query->where('state', PostState::Approved->value)
            ->where(fn (Builder $q) => $q->doesntHave('targets')
                ->orWhereHas('targets', fn (Builder $t) => $t->where('state', '!=', TargetState::Published->value)));
    }

    public function mediaDir(): string
    {
        return app('smm.data_dir').DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR.'posts'.DIRECTORY_SEPARATOR.$this->id;
    }
}
