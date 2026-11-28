<?php

namespace Tests\Feature;

use App\Contracts\WebPushTransport;
use App\Models\NotificationPreference;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PushDeliveryService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WebPushDeliveryTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['notifications.enabled' => true, 'webpush.enabled' => true, 'pwa.enabled' => true,
            'pwa.worker_enabled' => true, 'pwa.worker_retirement' => false]);
    }

    #[TestWith(['/dashboard', 'aura.dashboard'])]
    #[TestWith([null, 'aura.notifications'])]
    public function test_push_click_uses_only_the_inbox_resolver_and_the_server_resolves_the_configured_link(?string $link, string $routeName): void
    {
        $fake = $this->fake();
        $user = User::factory()->create(['status' => 'active', 'role' => 'user']);
        PushSubscription::factory()->create(['user_id' => $user->id]);
        NotificationPreference::factory()->create(['user_id' => $user->id, 'push_enabled' => true]);
        $outbox = app(NotificationService::class)->enqueue($user, 'push-click:1', [
            'title' => 'Titlu privat', 'body' => 'Text privat', 'category' => 'system', 'internal_link' => $link,
        ]);
        app(NotificationService::class)->process($outbox->id);

        app(PushDeliveryService::class)->process(PushDelivery::sole()->id);

        $this->assertCount(1, $fake->sent);
        $this->assertSame($link ? '/notifications/'.$outbox->notification_id.'/open' : '/notifications', $fake->sent[0]['url']);
        $this->assertSame(['schema_version', 'type', 'binding_id', 'notification_id', 'url', 'unread_count', 'state_version'], array_keys($fake->sent[0]));
        $this->actingAs($user);
        if ($link) {
            $this->get($fake->sent[0]['url'])->assertRedirectToRoute($routeName);
        } else {
            $this->get($fake->sent[0]['url'])->assertOk();
            $this->get('/notifications/'.$outbox->notification_id.'/open')->assertRedirectToRoute($routeName);
        }
        $this->assertNull($user->notifications()->sole()->read_at);
    }

    public function test_one_inbox_fans_out_to_two_devices_and_transport_failure_preserves_it(): void
    {
        $fake = $this->fake([['status' => 202, 'retry_after' => 0, 'error' => null], ['status' => 503, 'retry_after' => 0, 'error' => null]]);
        [$user, $outbox] = $this->notification(2);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('push_deliveries', 2);

        foreach (PushDelivery::all() as $delivery) {
            app(PushDeliveryService::class)->process($delivery->id);
        }

        $this->assertSame(1, PushDelivery::where('status', 'accepted')->count());
        $this->assertSame(1, PushDelivery::where('status', 'pending')->count());
        $this->assertSame(1, $user->notifications()->count());
        $this->assertCount(2, $fake->sent);
        $this->assertArrayNotHasKey('title', $fake->sent[0]);
        $this->assertArrayNotHasKey('body', $fake->sent[0]);
        $this->assertSame(1, $fake->sent[0]['unread_count']);
        app(NotificationService::class)->process($outbox->id);
        $this->assertDatabaseCount('push_deliveries', 2);
    }

    #[TestWith([404, 'expired'])]
    #[TestWith([410, 'expired'])]
    #[TestWith([400, 'failed'])]
    #[TestWith([401, 'failed'])]
    #[TestWith([403, 'failed'])]
    #[TestWith([302, 'failed'])]
    #[TestWith([500, 'pending'])]
    public function test_classifies_push_results_without_deleting_healthy_subscriptions(int $status, string $expected): void
    {
        $fake = $this->fake([['status' => $status, 'retry_after' => 0, 'error' => null]]);
        [$user] = $this->notification();
        app(PushDeliveryService::class)->process(PushDelivery::sole()->id);

        $this->assertSame($expected, PushDelivery::sole()->status);
        $this->assertSame(in_array($status, [404, 410]) ? 'expired' : 'active', PushSubscription::sole()->status);
        $this->assertSame(1, $user->notifications()->count());
        $this->assertCount(1, $fake->sent);
    }

    public function test_retry_after_lease_and_retry_limit_prevent_immediate_or_unbounded_retries(): void
    {
        $this->freezeTime();
        $fake = $this->fake(array_fill(0, 5, ['status' => 429, 'retry_after' => 300, 'error' => null]));
        $this->notification();
        $delivery = PushDelivery::sole();
        app(PushDeliveryService::class)->process($delivery->id);
        app(PushDeliveryService::class)->process($delivery->id);
        $this->assertCount(1, $fake->sent);
        $this->assertSame(now()->addSeconds(300)->timestamp, $delivery->fresh()->available_at->timestamp);
        for ($attempt = 1; $attempt < 5; $attempt++) {
            $this->travelTo($delivery->fresh()->available_at);
            app(PushDeliveryService::class)->process($delivery->id);
        }
        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertSame(5, $delivery->fresh()->attempts);
    }

    public function test_disabled_push_and_changed_security_or_preferences_skip_delivery(): void
    {
        $fake = $this->fake();
        [$user] = $this->notification();
        $id = PushDelivery::sole()->id;
        config()->set('webpush.enabled', false);
        app(PushDeliveryService::class)->process($id);
        $this->assertSame('pending', PushDelivery::sole()->status);
        config()->set('webpush.enabled', true);
        $user->forceFill(['password' => 'new-security-password'])->save();

        app(PushDeliveryService::class)->process($id);

        $this->assertSame('skipped', PushDelivery::sole()->status);
        $this->assertCount(0, $fake->sent);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_read_and_revoked_or_rebound_deliveries_are_not_sent(): void
    {
        $fake = $this->fake();
        [$user] = $this->notification();
        app(NotificationService::class)->markRead($user);
        app(PushDeliveryService::class)->process(PushDelivery::sole()->id);

        $this->assertSame('skipped', PushDelivery::sole()->status);
        $this->assertCount(0, $fake->sent);
    }

    public function test_internal_only_and_opt_out_create_no_push_deliveries(): void
    {
        $fake = $this->fake();
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        PushSubscription::factory()->create(['user_id' => $user->id]);
        NotificationPreference::factory()->create(['user_id' => $user->id, 'push_enabled' => true]);
        $outbox = app(NotificationService::class)->enqueue($user, 'only:1', ['title' => 'Internă', 'body' => 'Mesaj privat', 'category' => 'system'], push: false);
        app(NotificationService::class)->process($outbox->id);

        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('push_deliveries', 0);
        $this->assertCount(0, $fake->sent);
    }

    public function test_failed_fanout_does_not_roll_back_inbox_and_is_recovered_by_scanner(): void
    {
        $fake = $this->fake();
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        PushSubscription::factory()->create(['user_id' => $user->id]);
        NotificationPreference::factory()->create(['user_id' => $user->id, 'push_enabled' => true]);
        $fail = true;
        PushDelivery::creating(function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('test failure');
            }
        });
        try {
            $outbox = app(NotificationService::class)->enqueue($user, 'recover:1', ['title' => 'Mesaj', 'body' => 'Text', 'category' => 'system']);
            app(NotificationService::class)->process($outbox->id);
            $this->assertDatabaseCount('notifications', 1);
            $this->assertDatabaseHas('notification_outbox', ['id' => $outbox->id, 'push_prepared_at' => null, 'push_error_code' => 'fanout_failed']);
            $fail = false;
            $this->artisan('webpush:process --sync')->assertSuccessful();
            $this->assertDatabaseCount('push_deliveries', 1);
            $this->assertSame('accepted', PushDelivery::sole()->status);
            $this->assertCount(1, $fake->sent);
        } finally {
            PushDelivery::flushEventListeners();
        }
    }

    #[TestWith(['system', false, true, true])]
    #[TestWith(['missions', true, false, true])]
    #[TestWith(['announcement', true, true, false])]
    public function test_preferences_are_rechecked_after_delivery_records_are_created(string $category, bool $push, bool $missions, bool $announcements): void
    {
        $fake = $this->fake();
        [$user] = $this->notification(category: $category);
        NotificationPreference::where('user_id', $user->id)->update(['push_enabled' => $push, 'mission_updates' => $missions, 'announcements' => $announcements]);

        app(PushDeliveryService::class)->process(PushDelivery::sole()->id);

        $this->assertSame('skipped', PushDelivery::sole()->status);
        $this->assertCount(0, $fake->sent);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_active_lease_is_not_reentered_and_expired_lease_is_recovered_once(): void
    {
        $this->freezeTime();
        $fake = $this->fake();
        $this->notification();
        $delivery = PushDelivery::sole();
        $delivery->update(['status' => 'processing', 'lease_expires_at' => now()->addMinute(), 'lease_token' => (string) Str::uuid()]);
        app(PushDeliveryService::class)->process($delivery->id);
        $this->assertCount(0, $fake->sent);
        $this->travel(2)->minutes();

        $this->artisan('webpush:process --sync')->assertSuccessful();
        app(PushDeliveryService::class)->process($delivery->id);

        $this->assertSame('accepted', $delivery->fresh()->status);
        $this->assertCount(1, $fake->sent);
    }

    public function test_rebinding_cannot_deliver_an_old_notification_to_the_new_binding(): void
    {
        $fake = $this->fake();
        $this->notification();
        PushSubscription::sole()->update(['binding_id' => (string) Str::uuid()]);

        app(PushDeliveryService::class)->process(PushDelivery::sole()->id);

        $this->assertSame('skipped', PushDelivery::sole()->status);
        $this->assertCount(0, $fake->sent);
    }

    private function notification(int $devices = 1, string $category = 'system'): array
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        PushSubscription::factory()->count($devices)->create(['user_id' => $user->id]);
        NotificationPreference::factory()->create(['user_id' => $user->id, 'push_enabled' => true, 'announcements' => true]);
        $outbox = app(NotificationService::class)->enqueue($user, 'send:1', ['title' => 'Titlu confidențial', 'body' => 'Date doar în inbox', 'category' => $category, 'internal_link' => '/dashboard']);
        app(NotificationService::class)->process($outbox->id);

        return [$user, $outbox];
    }

    private function fake(array $results = []): object
    {
        $fake = new class($results) implements WebPushTransport
        {
            public array $sent = [];

            public function __construct(public array $results) {}

            public function send(PushSubscription $subscription, array $payload, int $ttl): array
            {
                $this->sent[] = $payload;

                return array_shift($this->results) ?? ['status' => 202, 'retry_after' => 0, 'error' => null];
            }
        };
        $this->app->instance(WebPushTransport::class, $fake);

        return $fake;
    }
}
