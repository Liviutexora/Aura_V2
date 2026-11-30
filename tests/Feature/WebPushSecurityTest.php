<?php

namespace Tests\Feature;

use App\Contracts\PushDnsResolver;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushEndpointGuard;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WebPushSecurityTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['notifications.enabled' => true, 'webpush.enabled' => true, 'pwa.enabled' => true,
            'pwa.worker_enabled' => true, 'pwa.worker_retirement' => false, 'webpush.vapid.public_key' => 'configured-public',
            'webpush.vapid.private_key' => 'configured-private', 'webpush.vapid.subject' => 'mailto:push@example.test']);
        $this->app->instance(PushDnsResolver::class, new class implements PushDnsResolver
        {
            public function resolve(string $host): array
            {
                return ['8.8.8.8'];
            }
        });
    }

    #[TestWith(['http://fcm.googleapis.com/fcm/send/test'])]
    #[TestWith(['https://127.0.0.1/test'])]
    #[TestWith(['https://[::1]/test'])]
    #[TestWith(['https://fcm.googleapis.com.evil.example/test'])]
    #[TestWith(['https://evil.push.apple.com.attacker.test/test'])]
    #[TestWith(['https://user:pass@fcm.googleapis.com/fcm/send/test'])]
    #[TestWith(['https://fcm.googleapis.com:444/fcm/send/test'])]
    #[TestWith(['https://fcm.googleapis.com/fcm/send/test#fragment'])]
    #[TestWith(['https://fcm.googleapis.com/fcm/send/%0d%0aheader'])]
    #[TestWith(['https://fcm.googleapis.com\@127.0.0.1/test'])]
    public function test_endpoint_boundary_rejects_non_provider_or_ambiguous_urls(string $endpoint): void
    {
        $this->expectException(ValidationException::class);
        app(PushEndpointGuard::class)->validate($endpoint);
    }

    #[TestWith(['127.0.0.1'])]
    #[TestWith(['10.2.3.4'])]
    #[TestWith(['169.254.169.254'])]
    #[TestWith(['100.64.0.1'])]
    #[TestWith(['198.18.0.1'])]
    #[TestWith(['224.0.0.1'])]
    #[TestWith(['0.0.0.0'])]
    #[TestWith(['::1'])]
    #[TestWith(['fe80::1'])]
    #[TestWith(['fc00::1'])]
    #[TestWith(['::ffff:127.0.0.1'])]
    #[TestWith(['2001:db8::1'])]
    public function test_dns_boundary_rejects_private_reserved_and_mixed_answers(string $address): void
    {
        $this->app->instance(PushDnsResolver::class, new class($address) implements PushDnsResolver
        {
            public function __construct(private string $address) {}

            public function resolve(string $host): array
            {
                return ['8.8.8.8', $this->address];
            }
        });

        $this->expectException(ValidationException::class);
        app(PushEndpointGuard::class)->validate('https://fcm.googleapis.com/fcm/send/test');
    }

    public function test_authentication_verification_and_csrf_are_required(): void
    {
        $this->getJson('/settings/push/devices')->assertUnauthorized();
        $this->postJson('/push/subscriptions', [])->assertUnauthorized();
        $suspended = User::factory()->create(['status' => 'suspended']);
        $this->actingAs($suspended)->getJson('/push/public-key')->assertForbidden();
        $unverified = User::factory()->unverified()->create(['status' => 'active']);
        $this->actingAs($unverified)->postJson('/push/subscriptions', [])->assertForbidden();
        $user = User::factory()->create(['status' => 'active']);
        $original = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->actingAs($user)->postJson('/push/subscriptions', [])->assertStatus(419);
            $this->patchJson('/settings/push/preferences', ['push_enabled' => true])->assertStatus(419);
        } finally {
            $this->app['env'] = $original;
        }
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_subscription_keys_and_server_owned_fields_are_validated(): void
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $device = PushSubscription::factory()->make(['user_id' => $user->id]);
        $this->actingAs($user)->postJson('/push/subscriptions', ['endpoint' => $device->endpoint,
            'keys' => ['p256dh' => str_repeat('A', 87), 'auth' => str_repeat('A', 22)]])->assertUnprocessable()->assertJsonValidationErrors('keys');
        $this->postJson('/push/subscriptions', ['endpoint' => $device->endpoint, 'keys' => ['p256dh' => $device->p256dh, 'auth' => $device->auth],
            'user_id' => 999, 'status' => 'active'])->assertCreated()->assertJsonPath('status', 'pending');
        $this->assertDatabaseHas('push_subscriptions', ['user_id' => $user->id, 'status' => 'pending']);
    }

    public function test_registration_is_rate_limited_and_private_key_never_appears_in_public_config(): void
    {
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        $this->actingAs($user)->getJson('/push/public-key')->assertOk()->assertJsonMissingPath('private_key')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        for ($index = 0; $index < 3; $index++) {
            $this->postJson('/push/subscriptions', [])->assertUnprocessable();
        }
        $this->postJson('/push/subscriptions', [])->assertTooManyRequests();
        $this->get('/settings')->assertOk()->assertSee('data-pwa-install-panel', false)->assertDontSee('configured-private', false);
        $this->get('/settings?section=preferences')->assertOk()->assertSee('Notificări pe dispozitiv')
            ->assertDontSee('configured-private', false);
    }
}
