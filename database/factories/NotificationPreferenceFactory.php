<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class NotificationPreferenceFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'mission_updates' => true, 'announcements' => false];
    }
}
