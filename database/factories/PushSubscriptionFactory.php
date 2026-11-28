<?php

namespace Database\Factories;

use App\Models\User;
use App\Services\PushSubscriptionService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;

class PushSubscriptionFactory extends Factory
{
    public function definition(): array
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.Str::random(48);
        $keys = VAPID::createVapidKeys();

        return ['user_id' => User::factory()->state(['status' => 'active', 'role' => 'user']),
            'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => $keys['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'key_id' => 'primary', 'binding_id' => (string) Str::uuid(),
            'session_fingerprint' => hash('sha256', 'test-session'),
            'security_fingerprint' => fn (array $attributes): string => app(PushSubscriptionService::class)->securityFingerprint(User::findOrFail($attributes['user_id'])),
            'status' => 'active', 'expires_at' => now()->addDays(30), 'last_seen_at' => now(), 'activated_at' => now()];
    }
}
