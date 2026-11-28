<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\DatabaseNotification;

class PushDelivery extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['payload', 'lease_token'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'available_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime', 'lease_expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime', 'attempts' => 'integer'];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PushSubscription::class, 'push_subscription_id');
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(DatabaseNotification::class, 'notification_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'În așteptare', 'processing' => 'În procesare', 'accepted' => 'Acceptată de serviciul Push',
            'failed' => 'Eșuată', 'expired' => 'Dispozitiv invalid / expirat', 'skipped' => 'Omisă', default => $this->status,
        };
    }
}
