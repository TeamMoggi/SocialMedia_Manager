<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of a brand's websites with its own receiver key (WordPress > Settings > Social posts). The key is
 * encrypted with the app key and never shown again after saving (SM-012, tracker #47).
 */
class Website extends Model
{
    /** The Moggies International brand's two websites, added without keys. */
    public const MOGGIES = [
        ['name' => 'moggiesinternational.com', 'short_name' => '.com', 'address' => 'https://moggiesinternational.com'],
        ['name' => 'moggies.in', 'short_name' => 'moggies.in', 'address' => 'https://moggies.in'],
    ];

    protected $fillable = ['brand_id', 'name', 'short_name', 'address', 'key', 'key_saved_at', 'last_test_at', 'last_test_result'];

    protected $hidden = ['key'];

    protected function casts(): array
    {
        return [
            'key' => 'encrypted',
            'key_saved_at' => 'immutable_datetime',
            'last_test_at' => 'immutable_datetime',
        ];
    }

    public function hasKey(): bool
    {
        return filled($this->attributes['key'] ?? null);
    }

    /** The host part of the address, e.g. moggies.in or moggies.local. */
    public function host(): string
    {
        return strtolower((string) parse_url($this->address, PHP_URL_HOST));
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function picks(): HasMany
    {
        return $this->hasMany(WebsitePick::class);
    }
}
