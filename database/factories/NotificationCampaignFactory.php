<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class NotificationCampaignFactory extends Factory
{
    public function definition(): array
    {
        return ['creator_user_id' => User::factory()->state(['role' => 'super_admin']),
            'request_key' => (string) Str::uuid(), 'request_fingerprint' => hash('sha256', 'fixture'), 'title' => fake()->sentence(3), 'body' => fake()->sentence(),
            'category' => 'announcement', 'audience' => 'all', 'selector' => [], 'status' => 'draft'];
    }
}
