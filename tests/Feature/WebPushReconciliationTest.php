<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\UserInboxNotification;
use App\Services\AdminRoleService;
use App\Services\PushSubscriptionService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WebPushReconciliationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['notifications.enabled' => true, 'webpush.enabled' => true, 'pwa.enabled' => true,
            'pwa.worker_enabled' => true, 'pwa.worker_retirement' => false,
            'webpush.vapid.public_key' => 'configured-public', 'webpush.vapid.private_key' => 'configured-private',
            'webpush.vapid.subject' => 'mailto:push@example.test']);
        $this->withCookie(config('session.cookie'), str_repeat('a', 40))->withCredentials();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_individual_read_reconciles_only_owned_read_ids_with_minimal_private_response(): void
    {
        [$user, $device] = $this->device();
        $read = $this->inbox($user);
        $unread = $this->inbox($user);
        $foreign = $this->inbox(User::factory()->create(), true);
        $ids = [$read->id, $unread->id, $foreign->id];
        $this->getJson($this->url($device, $ids))->assertOk()->assertJsonPath('read_ids', [])->assertJsonPath('unread_count', 2);
        $this->patchJson('/notifications/'.$read->id.'/read')->assertOk()->assertJsonPath('unread_count', 1);
        $response = $this->getJson($this->url($device, $ids))->assertOk()->assertJsonPath('read_ids', [$read->id])
            ->assertJsonPath('binding_id', $device->binding_id)->assertJsonPath('unread_count', 1)->assertJsonPath('state_version', 1)
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->assertSame(['binding_id', 'read_ids', 'state_version', 'unread_count'], array_keys($response->json()));
        $this->assertStringNotContainsString('Private', $response->getContent());
        $this->assertStringNotContainsString('configured-private', $response->getContent());
        $this->assertNull($unread->fresh()->read_at);
        $this->assertNotNull($read->fresh()->read_at);
    }

    public function test_read_all_does_not_close_a_new_unread_notification_arriving_after_the_operation(): void
    {
        [$user, $device] = $this->device();
        $first = $this->inbox($user);
        $second = $this->inbox($user);
        $this->patchJson('/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 0);
        $this->getJson($this->url($device, [$first->id, $second->id]))->assertOk()->assertJsonCount(2, 'read_ids')
            ->assertJsonPath('unread_count', 0);
        $late = $this->inbox($user);
        $this->getJson($this->url($device, [$first->id, $second->id, $late->id]))->assertOk()
            ->assertJsonCount(2, 'read_ids')->assertJsonMissing(['read_ids' => [$late->id]])->assertJsonPath('unread_count', 1);
        $this->assertNull($late->fresh()->read_at);
    }

    #[TestWith(['pending'])]
    #[TestWith(['revoked'])]
    #[TestWith(['expired'])]
    #[TestWith(['session'])]
    #[TestWith(['revoked_session'])]
    #[TestWith(['security'])]
    public function test_invalid_device_associations_cannot_authorize_closing_notifications(string $reason): void
    {
        [$user, $device] = $this->device();
        $read = $this->inbox($user, true);
        match ($reason) {
            'pending', 'revoked' => $device->update(['status' => $reason]),
            'expired' => $device->update(['expires_at' => now()->subSecond()]),
            'session' => $device->update(['session_fingerprint' => str_repeat('b', 64)]),
            'security' => $device->update(['security_fingerprint' => str_repeat('c', 64)]),
            'revoked_session' => DB::table('push_session_revocations')->insert([
                'session_fingerprint' => $device->session_fingerprint, 'user_id' => $user->id, 'expires_at' => now()->addDay(),
            ]),
        };
        $this->getJson($this->url($device, [$read->id]))->assertConflict()->assertJsonMissingPath('read_ids');
    }

    public function test_another_account_or_binding_cannot_reconcile_a_previous_accounts_notifications(): void
    {
        [$user, $device] = $this->device();
        $read = $this->inbox($user, true);
        $this->getJson($this->url($device, [$read->id], (string) Str::uuid()))->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'user', 'status' => 'active']))
            ->getJson($this->url($device, [$read->id]))->assertNotFound()->assertJsonMissingPath('read_ids');
    }

    public function test_logout_and_role_changes_revoke_reconciliation_access(): void
    {
        [$user, $device] = $this->device();
        $read = $this->inbox($user, true);
        $this->post('/logout')->assertRedirectToRoute('aura.login');
        $this->getJson($this->url($device, [$read->id]))->assertUnauthorized()->assertJsonMissingPath('read_ids');
        $this->assertSame('revoked', $device->fresh()->status);
    }

    public function test_a_role_change_invalidates_the_session_and_device_before_reconciliation(): void
    {
        [$user, $device] = $this->device();
        $read = $this->inbox($user, true);
        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        app(AdminRoleService::class)->change($admin, $user, true, 'password');
        $this->getJson($this->url($device, [$read->id]))->assertUnauthorized()->assertJsonMissingPath('read_ids');
        $this->assertSame('revoked', $device->fresh()->status);
        $this->assertSame('admin', $user->fresh()->role);
    }

    #[TestWith(['binding'])]
    #[TestWith(['invalid_id'])]
    #[TestWith(['scalar'])]
    #[TestWith(['oversized'])]
    #[TestWith(['duplicate'])]
    public function test_reconciliation_limits_and_validates_opaque_identifiers(string $reason): void
    {
        [, $device] = $this->device();
        $id = (string) Str::uuid();
        $ids = match ($reason) {
            'oversized' => array_map(fn (): string => (string) Str::uuid(), range(1, 51)),
            'invalid_id' => ['not-a-uuid'],
            'duplicate' => [$id, $id],
            default => [$id],
        };
        $query = ['binding_id' => $reason === 'binding' ? 'bad' : $device->binding_id,
            'notification_ids' => $reason === 'scalar' ? 'bad' : $ids];
        $this->getJson('/settings/push/reconcile?'.http_build_query($query))->assertUnprocessable();
    }

    public function test_reconciliation_is_disabled_when_web_push_is_retired(): void
    {
        [$user, $device] = $this->device();
        $read = $this->inbox($user, true);
        config()->set('pwa.worker_retirement', true);
        $this->getJson($this->url($device, [$read->id]))->assertConflict()->assertJsonMissingPath('read_ids');
    }

    /** @return array{User, PushSubscription} */
    private function device(): array
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $this->actingAs($user)->getJson('/notifications/count')->assertOk();
        $push = app(PushSubscriptionService::class);
        $device = PushSubscription::factory()->create([
            'user_id' => $user->id, 'status' => 'active',
            'session_fingerprint' => $push->sessionFingerprint($this->app['session']->getId()),
            'security_fingerprint' => $push->securityFingerprint($user),
        ]);

        return [$user, $device];
    }

    private function inbox(User $user, bool $read = false): DatabaseNotification
    {
        return $user->notifications()->create([
            'id' => (string) Str::uuid(), 'type' => UserInboxNotification::class,
            'data' => ['title' => 'Private title', 'body' => 'Private body'],
            'read_at' => $read ? now() : null,
        ]);
    }

    /** @param list<string> $ids */
    private function url(PushSubscription $device, array $ids, ?string $binding = null): string
    {
        return '/settings/push/reconcile?'.http_build_query(['binding_id' => $binding ?? $device->binding_id, 'notification_ids' => $ids]);
    }
}
