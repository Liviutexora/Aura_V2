<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;

class NotificationOutbox extends Model
{
    use HasFactory;

    protected $table = 'notification_outbox';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'available_at' => 'immutable_datetime', 'recorded_at' => 'immutable_datetime'];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NotificationCampaign::class);
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(DatabaseNotification::class, 'notification_id');
    }

    public function pushDeliveries(): HasMany
    {
        return $this->hasMany(PushDelivery::class, 'notification_id', 'notification_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'În așteptare', 'recorded' => 'Înregistrată în inbox',
            'skipped' => 'Omisă', 'failed' => 'Eșuată', default => $this->status,
        };
    }
}
