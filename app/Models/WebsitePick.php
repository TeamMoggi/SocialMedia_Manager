<?php

namespace App\Models;

use App\Enums\PickState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One post picked (wanted) or unpicked for one website, and where its sending stands. A pick made on a post
 * that is not live yet holds post_id; it moves to the live row (network_post_id) once Meta returns it.
 */
class WebsitePick extends Model
{
    protected $fillable = [
        'website_id', 'network_post_id', 'post_id', 'wanted', 'state', 'sent_fingerprint', 'attempts',
        'next_attempt_at', 'last_error', 'notified', 'sent_at',
    ];

    protected $attributes = ['state' => 'off', 'wanted' => false];

    protected function casts(): array
    {
        return [
            'state' => PickState::class,
            'wanted' => 'boolean',
            'notified' => 'boolean',
            'next_attempt_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
        ];
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function networkPost(): BelongsTo
    {
        return $this->belongsTo(NetworkPost::class);
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
