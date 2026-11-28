<?php

namespace Tests\Feature;

use App\Contracts\PushDnsResolver;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushSubscriptionService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

class WebPushSubscriptionTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $keys = VAPID::createVapidKeys();
        config()->set(['notifications.enabled' => true, 'webpush.enabled' => true, 'pwa.enabled' => true,
            'pwa.worker_enabled' => true, 'pwa.worker_retirement' => false,
            'webpush.vapid.public_key' => $keys['publicKey'], 'webpush.vapid.private_key' => $keys['privateKey'],
            'webpush.vapid.subject' => 'mailto:push@example.test']);
        $this->app->instance(PushDnsResolver::class, new class implements PushDnsResolver
        {
            public function resolve(string $host): array
            {
                return ['8.8.8.8'];
            }
        });
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withCookie(config('session.cookie'), str_repeat('a', 40));
        $this->withCredentials();
    }

    public function test_registration_requires_device_possession_and_never_exposes_secrets(): void
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $payload = $this->payload($user);
        $response = $this->actingAs($user)->postJson('/push/subscriptions', $payload)->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonMissingPath('challenge')->assertJsonMissingPath('endpoint');
        $id = $response->json('id');
        $challenge = PushDelivery::sole()->payload['challenge'];
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'status' => 'pending']);
        $this->assertStringNotContainsString($payload['endpoint'], DB::table('push_subscriptions')->sole()->endpoint);
        $this->assertStringNotContainsString($challenge, DB::table('push_deliveries')->sole()->payload);
        $this->postJson('/push/subscriptions/'.$id.'/confirm', ['challenge' => str_repeat('0', 64)])->assertConflict();

        $this->postJson('/push/subscriptions/'.$id.'/confirm', ['challenge' => $challenge])->assertOk()->assertJsonPath('status', 'active');

        $this->assertDatabaseHas('notification_preferences', ['user_id' => $user->id, 'push_enabled' => true]);
        $this->assertNull(PushDelivery::sole()->payload);
        $this->postJson('/push/subscriptions/'.$id.'/confirm', ['challenge' => $challenge])->assertConflict();
        $this->getJson('/settings/push/devices')->assertOk()->assertJsonPath('devices.0.status', 'active')
            ->assertJsonMissingPath('devices.0.endpoint')->assertJsonMissingPath('devices.0.auth');
    }

    public function test_active_registration_is_idempotent_and_multiple_devices_are_independent(): void
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $payload = $this->payload($user);
        $id = $this->actingAs($user)->postJson('/push/subscriptions', $payload)->assertCreated()->json('id');
        $this->postJson('/push/subscriptions/'.$id.'/confirm', ['challenge' => PushDelivery::sole()->payload['challenge']])->assertOk();
        $this->postJson('/push/subscriptions', $payload)->assertCreated()->assertJsonPath('id', $id)->assertJsonPath('status', 'active');
        $second = $this->postJson('/push/subscriptions', $this->payload($user))->assertCreated()->json('id');

        $this->deleteJson('/push/subscriptions/'.$id)->assertOk();

        $this->assertDatabaseCount('push_subscriptions', 2);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'status' => 'revoked']);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $second, 'status' => 'pending']);
    }

    public function test_account_switch_cannot_take_over_an_endpoint_or_access_other_devices(): void
    {
        $owner = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $other = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $payload = $this->payload($owner);
        $id = $this->actingAs($owner)->postJson('/push/subscriptions', $payload)->assertCreated()->json('id');
        $challenge = PushDelivery::sole()->payload['challenge'];

        $this->actingAs($other)->postJson('/push/subscriptions', $payload)->assertConflict();
        $this->postJson('/push/subscriptions/'.$id.'/confirm', ['challenge' => $challenge])->assertNotFound();
        $this->deleteJson('/push/subscriptions/'.$id)->assertNotFound();
        $this->getJson('/settings/push/devices')->assertOk()->assertJsonCount(0, 'devices');
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'user_id' => $owner->id]);
    }

    public function test_logout_revokes_the_current_session_even_when_push_is_disabled(): void
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $id = $this->actingAs($user)->postJson('/push/subscriptions', $this->payload($user))->assertCreated()->json('id');
        $otherDevice = PushSubscription::factory()->create(['user_id' => $user->id]);
        config()->set('webpush.enabled', false);

        $this->post('/logout')->assertRedirectToRoute('aura.login');

        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'status' => 'revoked']);
        $this->assertSame('active', $otherDevice->fresh()->status);
        $this->assertDatabaseHas('push_deliveries', ['push_subscription_id' => $id, 'status' => 'skipped']);
    }

    public function test_expired_challenge_cannot_activate_and_new_confirmation_rotates_the_binding(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $payload = $this->payload($user);
        $response = $this->actingAs($user)->postJson('/push/subscriptions', $payload)->assertCreated();
        $old = $response->json('binding_id');
        $id = $response->json('id');
        $challenge = PushDelivery::sole()->payload['challenge'];
        $this->travel(6)->minutes();

        $this->postJson('/push/subscriptions/'.$id.'/confirm', ['challenge' => $challenge])->assertConflict();
        $new = $this->postJson('/push/subscriptions', $payload)->assertCreated()->json('binding_id');

        $this->assertNotSame($old, $new);
        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->assertSame(1, PushDelivery::where('status', 'pending')->count());
    }

    public function test_disabled_or_retired_worker_prevents_subscription_but_keeps_inbox_available(): void
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        config()->set('pwa.worker_retirement', true);

        $this->actingAs($user)->postJson('/push/subscriptions', $this->payload($user))->assertConflict();
        $this->get('/notifications')->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    private function payload(User $user): array
    {
        $device = PushSubscription::factory()->make(['user_id' => $user->id]);

        return ['endpoint' => $device->endpoint, 'keys' => ['p256dh' => $device->p256dh, 'auth' => $device->auth]];
    }

    public function test_subscription_update_honors_browser_expiry_without_extending_the_binding_lease(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $payload = $this->payload($user);
        $id = $this->actingAs($user)->postJson('/push/subscriptions', $payload)->assertCreated()->json('id');
        $this->postJson('/push/subscriptions/'.$id.'/confirm', ['challenge' => PushDelivery::sole()->payload['challenge']])->assertOk();
        $payload['expirationTime'] = now()->addHour()->timestamp * 1000;

        $this->postJson('/push/subscriptions', $payload)->assertCreated()->assertJsonPath('status', 'active');

        $this->assertSame(now()->addHour()->timestamp, PushSubscription::sole()->expires_at->timestamp);
        $this->assertDatabaseCount('push_deliveries', 1);
    }

    public function test_logout_without_devices_blocks_an_already_authorized_registration_using_the_old_session(): void
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $payload = $this->payload($user);
        $this->actingAs($user)->get('/notifications')->assertOk();
        $fingerprint = app(PushSubscriptionService::class)->sessionFingerprint(str_repeat('a', 40));

        $this->post('/logout')->assertRedirectToRoute('aura.login');
        $this->assertDatabaseHas('push_session_revocations', ['session_fingerprint' => $fingerprint, 'user_id' => $user->id]);
        $this->actingAs($user)->postJson('/push/subscriptions', $payload)->assertConflict();

        $this->assertDatabaseCount('push_subscriptions', 0);
    }
}
