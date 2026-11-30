<?php

namespace Tests\Feature;

use App\Contracts\PushDnsResolver;
use App\Jobs\SendWebPushDelivery;
use App\Models\NotificationPreference;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WebPushConfirmationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['notifications.enabled' => true, 'webpush.enabled' => true, 'pwa.enabled' => true,
            'pwa.worker_enabled' => true, 'pwa.worker_retirement' => false,
            'webpush.vapid.public_key' => 'configured', 'webpush.vapid.private_key' => 'configured',
            'webpush.vapid.subject' => 'mailto:push@example.test']);
        $this->app->instance(PushDnsResolver::class, new class implements PushDnsResolver
        {
            public function resolve(string $host): array
            {
                return ['8.8.8.8'];
            }
        });
        $this->withCookie(config('session.cookie'), str_repeat('a', 40));
        $this->withCredentials();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_worker_can_get_current_csrf_and_confirm_without_a_settings_page_and_duplicate_is_single_use(): void
    {
        [$user, $device, $challenge] = $this->registerDevice();
        $context = $this->getJson($this->contextUrl($device))->assertOk()->assertJsonPath('status', 'pending')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')->json();
        $this->assertArrayNotHasKey('challenge', $context);
        $this->assertArrayNotHasKey('endpoint', $context);
        $this->assertSame(['status', 'binding_id', 'csrf_token'], array_keys($context));
        $originalEnvironment = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge, 'binding_id' => $device->binding_id])->assertStatus(419);
            $this->withHeader('X-CSRF-TOKEN', $context['csrf_token'])
                ->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge, 'binding_id' => $device->binding_id])->assertOk();
        } finally {
            $this->app['env'] = $originalEnvironment;
        }
        $activated = $device->fresh()->activated_at->toIso8601String();
        NotificationPreference::where('user_id', $user->id)->update(['push_enabled' => false]);
        $this->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge, 'binding_id' => $device->binding_id])->assertConflict();
        $this->getJson($this->contextUrl($device))->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame($activated, $device->fresh()->activated_at->toIso8601String());
        $this->assertFalse(NotificationPreference::where('user_id', $user->id)->sole()->push_enabled);
        $this->assertNull($device->fresh()->challenge_digest);
        $this->assertNull(PushDelivery::sole()->payload);
    }

    public function test_reload_recovers_pending_binding_and_expiry_only_for_the_current_session(): void
    {
        [, $device, $challenge] = $this->registerDevice();
        $this->get('/settings')->assertOk();
        $this->get('/settings')->assertOk();
        $this->getJson('/settings/push/devices')->assertOk()->assertJsonPath('devices.0.binding_id', $device->binding_id)
            ->assertJsonPath('devices.0.challenge_expires_at', $device->challenge_expires_at->toIso8601String());
        $this->withCookie(config('session.cookie'), str_repeat('b', 40));
        $this->getJson('/settings/push/devices')->assertOk()->assertJsonPath('devices.0.binding_id', null)
            ->assertJsonPath('devices.0.challenge_expires_at', null);
        $this->getJson($this->contextUrl($device))->assertConflict();
        $this->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge, 'binding_id' => $device->binding_id])->assertConflict();
        $this->assertSame('pending', $device->fresh()->status);
    }

    #[TestWith(['expired'])]
    #[TestWith(['rebound'])]
    #[TestWith(['security_changed'])]
    public function test_expired_changed_or_rebound_proof_cannot_be_confirmed(string $reason): void
    {
        $this->freezeTime();
        [$user, $device, $challenge] = $this->registerDevice();
        $originalBinding = $device->binding_id;
        if ($reason === 'expired') {
            $this->travel(301)->seconds();
            $this->getJson('/settings/push/devices')->assertOk()->assertJsonPath('devices.0.status', 'expired');
        } elseif ($reason === 'rebound') {
            $device->update(['binding_id' => (string) Str::uuid()]);
        } else {
            $user->update(['password' => 'changed-password-123']);
        }
        $expectedStatus = $reason === 'security_changed' ? 401 : 409;
        $this->getJson($this->contextUrl($device, $originalBinding))->assertStatus($expectedStatus);
        $this->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge, 'binding_id' => $originalBinding])->assertStatus($expectedStatus);
        $this->assertSame('pending', $device->fresh()->status);
    }

    public function test_logout_between_context_and_post_and_account_switch_cannot_confirm(): void
    {
        [$user, $device, $challenge] = $this->registerDevice();
        $this->getJson($this->contextUrl($device))->assertOk();
        $this->post('/logout')->assertRedirect();
        $this->getJson($this->contextUrl($device))->assertUnauthorized();
        $this->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge])->assertUnauthorized();
        $this->actingAs($user)->getJson($this->contextUrl($device))->assertConflict();
        $this->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge])->assertConflict();
        $other = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $this->actingAs($other)->getJson($this->contextUrl($device))->assertNotFound();
        $this->postJson('/push/subscriptions/'.$device->id.'/confirm', ['challenge' => $challenge])->assertNotFound();
        $this->assertSame('revoked', $device->fresh()->status);
    }

    public function test_challenge_dispatch_waits_for_commit_and_uses_an_async_priority_queue_even_with_sync_default(): void
    {
        Queue::fake();
        DB::beginTransaction();
        try {
            [, $device] = $this->registerDevice();
            Queue::assertNothingPushed();
            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }
        Queue::assertPushedOn('webpush-confirmations', SendWebPushDelivery::class, fn ($job) => $job->deliveryId === PushDelivery::sole()->id
            && $job->connection === 'database' && $job->afterCommit);
        $this->assertSame('pending', $device->fresh()->status);
    }

    public function test_rollback_discards_confirmation_dispatch_and_persistent_rows(): void
    {
        Queue::fake();
        DB::beginTransaction();
        $this->registerDevice();
        DB::rollBack();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('push_subscriptions', 0);
        $this->assertDatabaseCount('push_deliveries', 0);
    }

    public function test_scheduler_recovers_a_lost_challenge_job_before_ordinary_notifications(): void
    {
        $this->freezeTime();
        Queue::fake();
        PushDelivery::factory()->create(['purpose' => 'notification']);
        [, $device] = $this->registerDevice();
        $challengeId = PushDelivery::where('purpose', 'challenge')->sole()->id;
        $this->travel(121)->seconds();
        Queue::fake();
        config()->set('webpush.batch_size', 1);
        $this->artisan('webpush:process')->assertSuccessful();
        Queue::assertPushedOn('webpush-confirmations', SendWebPushDelivery::class, fn ($job) => $job->deliveryId === $challengeId);
        Queue::assertPushed(SendWebPushDelivery::class, 1);
        $this->assertSame('pending', $device->fresh()->status);
    }

    public function test_queue_failure_keeps_a_sanitized_recoverable_delivery_without_failing_registration(): void
    {
        $this->freezeTime();
        $dispatcher = app(Dispatcher::class);
        $this->mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('sensitive-queue-diagnostic'));
        });
        try {
            [, $device] = $this->registerDevice();
        } finally {
            $this->app->instance(Dispatcher::class, $dispatcher);
        }
        $this->assertSame('queue_unavailable', PushDelivery::sole()->error_code);
        $this->assertSame('pending', PushDelivery::sole()->status);
        $this->travel(121)->seconds();
        Queue::fake();
        $this->artisan('webpush:process')->assertSuccessful();
        Queue::assertPushedOn('webpush-confirmations', SendWebPushDelivery::class);
        $this->assertSame('pending', $device->fresh()->status);
    }

    /** @return array{User, PushSubscription, string} */
    private function registerDevice(): array
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $browser = PushSubscription::factory()->make(['user_id' => $user->id]);
        $response = $this->actingAs($user)->postJson('/push/subscriptions', ['endpoint' => $browser->endpoint,
            'keys' => ['p256dh' => $browser->p256dh, 'auth' => $browser->auth]])->assertCreated();
        $device = PushSubscription::findOrFail($response->json('id'));

        return [$user, $device, PushDelivery::where('push_subscription_id', $device->id)->sole()->payload['challenge']];
    }

    private function contextUrl(PushSubscription $device, ?string $binding = null): string
    {
        return '/push/subscriptions/'.$device->id.'/confirmation?binding_id='.($binding ?? $device->binding_id);
    }
}
