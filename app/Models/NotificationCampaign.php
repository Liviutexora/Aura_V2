<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NotificationCampaign extends Model
{
    use HasFactory, HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['push_requested' => 'boolean', 'selector' => 'array', 'published_at' => 'immutable_datetime', 'preview_version' => 'integer',
            'recipient_count' => 'integer', 'preparation_cursor' => 'integer', 'upper_user_id' => 'integer'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_user_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(NotificationOutbox::class, 'campaign_id');
    }
}
