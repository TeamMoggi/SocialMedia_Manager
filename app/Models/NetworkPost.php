<?php

namespace App\Models;

use App\Enums\Network;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One live Instagram or Facebook post of a brand, read from Meta whoever made it (in the app, on the phone,
 * in Business Suite or Metricool), with the details the websites show (SM-012). The statistics (#27) reuse it.
 */
class NetworkPost extends Model
{
    protected $fillable = [
        'brand_id', 'network', 'external_id', 'permalink', 'posted_at', 'kind', 'caption', 'picture_url',
        'post_target_id', 'twin_of_id', 'gone_at', 'website_caption', 'alt', 'ai',
    ];

    protected function casts(): array
    {
        return [
            'network' => Network::class,
            'posted_at' => 'immutable_datetime',
            'gone_at' => 'immutable_datetime',
            'ai' => 'boolean',
        ];
    }

    /** Rows the owner picks from: still live, and not the Facebook twin of an app post shown as its Instagram row. */
    public function scopeListed(Builder $query): Builder
    {
        return $query->whereNull('twin_of_id')->whereNull('gone_at');
    }

    /** The id the websites know this post by: stays the same in every copy of the app. */
    public function siteId(): string
    {
        return ($this->network === Network::Instagram ? 'ig-' : 'fb-').$this->external_id;
    }

    public function isReel(): bool
    {
        return in_array($this->kind, ['reel', 'video'], true);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(PostTarget::class, 'post_target_id');
    }

    public function twin(): BelongsTo
    {
        return $this->belongsTo(self::class, 'twin_of_id');
    }

    public function picks(): HasMany
    {
        return $this->hasMany(WebsitePick::class);
    }
}
