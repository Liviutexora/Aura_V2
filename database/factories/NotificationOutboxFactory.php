<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class NotificationOutboxFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'source_key' => 'test:'.Str::uuid(), 'source_type' => 'test',
            'notification_id' => (string) Str::uuid(), 'available_at' => now(),
            'payload' => ['schema_version' => 1, 'title' => fake()->sentence(3), 'body' => fake()->sentence(),
                'category' => 'system', 'target_type' => null, 'target_id' => null]];
    }
}
