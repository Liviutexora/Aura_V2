<?php

namespace Tests\Feature;

use App\Models\NotificationCampaign;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class NotificationSecurityTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('notifications.enabled', true);
    }

    public function test_guest_cannot_read_or_mutate_notifications(): void
    {
        $this->get('/notifications')->assertRedirectToRoute('aura.login')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->get('/notifications/'.Str::uuid().'/open')->assertRedirectToRoute('aura.login');
        $this->getJson('/notifications/count')->assertUnauthorized();
        $this->patchJson('/notifications/read-all')->assertUnauthorized();
        $this->get('/admin/notifications')->assertRedirectToRoute('aura.admin.login');
    }

    #[TestWith(['suspended', true])]
    #[TestWith(['disabled', true])]
    #[TestWith(['active', false])]
    public function test_ineligible_accounts_cannot_read_or_manage_notifications(string $status, bool $verified): void
    {
        $user = User::factory()->create(['status' => $status, 'role' => 'super_admin', 'email_verified_at' => $verified ? now() : null]);
        $this->actingAs($user)->getJson('/notifications/count')->assertForbidden();
        $open = $this->get('/notifications/'.Str::uuid().'/open');
        if ($verified) {
            $open->assertForbidden();
        } else {
            $open->assertRedirectToRoute('aura.verify-email');
        }
        $this->patchJson('/notifications/read-all')->assertForbidden();
        $this->postJson('/admin/notifications', [])->assertForbidden();
    }

    public function test_user_cannot_access_admin_actions_even_with_a_valid_campaign_identifier(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $campaign = NotificationCampaign::factory()->create();
        $base = '/admin/notifications/'.$campaign->id;
        $this->actingAs($user)->get('/admin/notifications')->assertForbidden();
        $this->get('/admin/delivery-log')->assertForbidden();
        $this->get($base)->assertForbidden();
        $this->postJson('/admin/notifications', [])->assertForbidden();
        $this->patchJson($base, [])->assertForbidden();
        foreach (['preview', 'publish', 'cancel'] as $action) {
            $this->postJson($base.'/'.$action, [])->assertForbidden();
        }
        $this->assertDatabaseCount('notification_outbox', 0);
    }

    public function test_cannot_open_or_mark_another_users_notification(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $service = app(NotificationService::class);
        $outbox = $service->enqueue($owner, 'private:1', ['title' => 'Privat', 'body' => 'Numai pentru titular.', 'category' => 'system', 'internal_link' => '/dashboard']);
        $service->process($outbox->id);

        $this->actingAs($other)->get('/notifications/'.$outbox->notification_id.'/open')->assertRedirectToRoute('aura.notifications');
        $this->patchJson('/notifications/'.$outbox->notification_id.'/read')->assertNotFound();
        $this->getJson('/notifications/count')->assertOk()->assertJsonPath('unread_count', 0)->assertJsonCount(0, 'recent');
        $this->assertNull($owner->notifications()->sole()->read_at);
        $this->actingAs($owner)->get('/notifications/'.$outbox->notification_id.'/open')->assertRedirectToRoute('aura.dashboard');
        $this->assertNull($owner->notifications()->sole()->read_at);
    }

    #[TestWith(['https://evil.example/phishing'])]
    #[TestWith(['//evil.example/path'])]
    #[TestWith(['/\\evil.example'])]
    #[TestWith(['javascript:alert(1)'])]
    #[TestWith(['/admin/users'])]
    #[TestWith(['/logout'])]
    #[TestWith(['/dashboard?next=https://evil.example'])]
    #[TestWith(['/%2f%2fevil.example'])]
    #[TestWith(['/projects/../admin'])]
    public function test_rejects_external_sensitive_and_ambiguous_links(string $link): void
    {
        $admin = User::factory()->create(['status' => 'active', 'role' => 'super_admin']);

        $this->actingAs($admin)->postJson('/admin/notifications', [
            'request_key' => (string) Str::uuid(), 'title' => 'Mesaj', 'body' => 'Text',
            'category' => 'system', 'audience' => 'all', 'internal_link' => $link,
        ])->assertUnprocessable()->assertJsonValidationErrors('internal_link');

        $this->assertDatabaseCount('notification_campaigns', 0);
    }

    public function test_validates_required_content_lengths_and_recipient_shape(): void
    {
        $admin = User::factory()->create(['status' => 'active', 'role' => 'super_admin']);
        $this->actingAs($admin)->postJson('/admin/notifications', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['request_key', 'title', 'body', 'category', 'audience']);
        $this->postJson('/admin/notifications', ['request_key' => 'invalid', 'title' => str_repeat('x', 161),
            'body' => str_repeat('x', 1001), 'category' => 'invented', 'audience' => 'individual', 'user_ids' => [999],
        ])->assertUnprocessable()->assertJsonValidationErrors(['request_key', 'title', 'body', 'category', 'user_ids.0']);
        $this->assertDatabaseCount('notification_campaigns', 0);
    }

    public function test_plain_text_is_escaped_and_private_responses_remain_uncacheable(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $outbox = app(NotificationService::class)->enqueue($user, 'xss:1', [
            'title' => '<script>alert(1)</script>', 'body' => '<img src=x onerror=alert(1)>', 'category' => 'system',
        ]);
        app(NotificationService::class)->process($outbox->id);

        $this->actingAs($user)->get('/notifications')->assertOk()->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->getJson('/notifications/count')->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('recent.0.title', '<script>alert(1)</script>');
    }

    public function test_csrf_is_required_for_user_and_admin_mutations(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $admin = User::factory()->create(['status' => 'active', 'role' => 'super_admin']);
        $original = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->actingAs($user)->patchJson('/notifications/read-all')->assertStatus(419);
            $this->actingAs($admin)->postJson('/admin/notifications', [])->assertStatus(419);
        } finally {
            $this->app['env'] = $original;
        }
        $this->assertDatabaseCount('notification_campaigns', 0);
    }

    public function test_polling_is_rate_limited_and_session_identity_changes_are_detectable(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $this->actingAs($user);
        $key = $this->getJson('/notifications/count')->assertOk()->json('viewer_key');
        for ($attempt = 1; $attempt < 30; $attempt++) {
            $this->getJson('/notifications/count')->assertOk();
        }
        $this->getJson('/notifications/count')->assertTooManyRequests();
        $other = User::factory()->create(['status' => 'active']);
        $otherKey = $this->actingAs($other)->getJson('/notifications/count')->assertOk()->json('viewer_key');
        $this->assertNotSame($key, $otherKey);
    }

    public function test_pwa_worker_keeps_notification_requests_out_of_runtime_cache(): void
    {
        $worker = $this->get('/sw.js')->assertOk()->assertSee("event.request.mode !== 'navigate'", false);
        preg_match('/const OFFLINE_NAVIGATIONS = (.*);/', $worker->getContent(), $matches);
        $this->assertStringNotContainsString('/notifications', $matches[1]);
        $user = User::factory()->create(['status' => 'active']);
        $this->actingAs($user)->get('/notifications')->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->get('/manifest.webmanifest')->assertOk()->assertJsonPath('display', 'standalone');
    }
}
