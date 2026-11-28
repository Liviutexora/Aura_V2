<?php

namespace Database\Factories;

use App\Models\PushSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

class PushDeliveryFactory extends Factory
{
    public function definition(): array
    {
        return ['push_subscription_id' => PushSubscription::factory(),
            'binding_id' => fn (array $attributes): string => PushSubscription::findOrFail($attributes['push_subscription_id'])->binding_id,
            'purpose' => 'challenge', 'payload' => ['schema_version' => 1],
            'available_at' => now(), 'expires_at' => now()->addMinutes(5)];
    }
}
