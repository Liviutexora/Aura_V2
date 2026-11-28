<?php

namespace Tests\Feature;

use App\Models\NotificationCampaign;
use App\Models\NotificationOutbox;
use App\Models\NotificationPreference;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserMembership;
use App\Services\NotificationCampaignService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class NotificationCampaignTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('notifications.enabled', true);
    }

    #[TestWith(['individual', 1])]
    #[TestWith(['selected', 2])]
    #[TestWith(['all', 2])]
    public function test_sends_once_to_the_confirmed_audience_and_keeps_real_history(string $audience, int $expected): void
    {
        $admin = User::factory()->state(['status' => 'active', 'role' => 'user'])->create(['role' => 'super_admin']);
        $users = User::factory()->state(['status' => 'active', 'role' => 'user'])->count(2)->create();
        User::factory()->state(['status' => 'active', 'role' => 'user'])->unverified()->create();
        User::factory()->state(['status' => 'active', 'role' => 'user'])->create(['status' => 'suspended']);
        $data = $this->payload($audience);
        $data['user_ids'] = $audience === 'individual' ? [$users[0]->id] : $users->modelKeys();

        $this->actingAs($admin)->post('/admin/notifications', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/notifications', $data)->assertRedirect();
        $campaign = NotificationCampaign::sole();
        $this->assertSame('dashboard', $campaign->target_type);
        $base = '/admin/notifications/'.$campaign->id;
        $this->post($base.'/preview')->assertRedirect();
        $this->assertSame($expected, $campaign->fresh()->recipient_count);
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);
        User::factory()->state(['status' => 'active', 'role' => 'user'])->create();

        $publish = ['confirmed' => 1, 'preview_version' => $campaign->preview_version];
        $this->post($base.'/publish', $publish)->assertRedirect();
        $this->post($base.'/publish', $publish)->assertRedirect();
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->artisan('notifications:process --sync')->assertSuccessful();

        $this->assertDatabaseCount('notification_campaigns', 1);
        $this->assertDatabaseCount('notifications', $expected);
        $this->assertSame($expected, $campaign->recipients()->where('status', 'recorded')->count());
        $recipient = $users[0];
        $this->actingAs($recipient)->get('/notifications/'.$recipient->notifications()->sole()->id.'/open')->assertRedirectToRoute('aura.dashboard');
        $this->actingAs($admin);
        app(NotificationService::class)->markRead($recipient, $recipient->notifications()->sole()->id);
        $this->get('/admin/notifications')->assertOk()->assertSee('Notificare reală')->assertSee($admin->name)->assertDontSee('assets/admin/admin.js', false);
        $this->get('/admin/notifications')->assertOk()->assertViewHas('campaigns', fn ($rows) => $rows->first()->read_count === 1 && $rows->first()->recorded_count === $expected && $rows->first()->unread_count === $expected - 1);
        $this->get('/admin/delivery-log')->assertOk()->assertSee('Înregistrată în inbox');
        $this->get($base)->assertOk()->assertSee('Previzualizare');
    }

    public function test_plan_segment_uses_the_effective_membership_and_rechecks_it_before_recording(): void
    {
        $admin = User::factory()->state(['status' => 'active', 'role' => 'user'])->create(['role' => 'super_admin']);
        $member = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $scheduled = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $remaining = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $plan = Plan::factory()->create();
        $period = $this->membership($member, $plan, now()->subDay(), now()->addDays(5));
        $this->membership($scheduled, $plan, now()->addDay(), now()->addDays(6));
        $this->membership($remaining, $plan, now()->subDay(), now()->addDays(7));
        $data = $this->payload('plan') + ['plan_id' => $plan->id];
        $this->actingAs($admin)->post('/admin/notifications', $data)->assertSessionHasNoErrors();
        $campaign = NotificationCampaign::sole();
        $service = app(NotificationCampaignService::class);
        $service->preview($admin, $campaign);
        $this->assertSame(2, $campaign->fresh()->recipient_count);
        $service->publish($admin, $campaign->fresh(), 1);
        $period->update(['ends_at' => now()->subMinute()]);
        foreach (NotificationOutbox::where('campaign_id', $campaign->id)->get() as $outbox) {
            app(NotificationService::class)->process($outbox->id);
        }

        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(1, $remaining->notifications()->count());
        $this->assertDatabaseHas('notification_outbox', ['campaign_id' => $campaign->id, 'status' => 'skipped', 'error_code' => 'audience_changed']);
    }

    public function test_preparation_recovers_in_batches_and_editing_invalidates_the_snapshot(): void
    {
        config()->set('notifications.batch_size', 1);
        $admin = User::factory()->state(['status' => 'active', 'role' => 'user'])->create(['role' => 'super_admin']);
        User::factory()->state(['status' => 'active', 'role' => 'user'])->count(2)->create();
        $this->actingAs($admin)->post('/admin/notifications', $this->payload('all'))->assertSessionHasNoErrors();
        $campaign = NotificationCampaign::sole();
        $base = '/admin/notifications/'.$campaign->id;
        $this->post($base.'/preview')->assertRedirect();
        $this->assertSame('preparing', $campaign->fresh()->status);
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertSame('ready', $campaign->fresh()->status);

        $this->patch($base, $this->payload('all') + ['preview_version' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('draft', $campaign->fresh()->status);
        $this->assertDatabaseCount('notification_outbox', 0);
        $this->post($base.'/publish', ['confirmed' => 1, 'preview_version' => 1])->assertConflict();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_ineligible_and_opted_out_recipients_are_skipped_and_cancellation_preserves_recorded_messages(): void
    {
        $admin = User::factory()->state(['status' => 'active', 'role' => 'user'])->create(['role' => 'super_admin']);
        $users = User::factory()->state(['status' => 'active', 'role' => 'user'])->count(4)->create();
        $service = app(NotificationCampaignService::class);
        $campaign = $service->save($admin, array_replace($this->payload('all'), ['category' => 'announcement']));
        $service->preview($admin, $campaign);
        $service->publish($admin, $campaign->fresh(), 1);
        NotificationPreference::factory()->create(['user_id' => $users[0]->id, 'announcements' => false]);
        $users[1]->forceFill(['status' => 'disabled'])->save();
        $users[2]->forceFill(['email_verified_at' => null])->save();
        NotificationPreference::factory()->create(['user_id' => $users[3]->id, 'announcements' => true]);
        foreach ($campaign->recipients()->get() as $outbox) {
            app(NotificationService::class)->process($outbox->id);
        }

        $this->assertSame(3, $campaign->recipients()->where('status', 'skipped')->count());
        $this->assertDatabaseCount('notifications', 1);
        $service->cancel($admin, $campaign);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame('cancelled', $campaign->fresh()->status);
    }

    public function test_cancellation_blocks_pending_and_publish_requires_explicit_confirmation(): void
    {
        $admin = User::factory()->state(['status' => 'active', 'role' => 'user'])->create(['role' => 'super_admin']);
        User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $this->actingAs($admin)->post('/admin/notifications', $this->payload('all'))->assertSessionHasNoErrors();
        $campaign = NotificationCampaign::sole();
        $base = '/admin/notifications/'.$campaign->id;
        $this->post($base.'/preview')->assertRedirect();
        $this->postJson($base.'/publish', ['preview_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->post($base.'/cancel')->assertRedirect();
        $this->post($base.'/publish', ['confirmed' => 1, 'preview_version' => 1])->assertConflict();
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_creation_key_cannot_be_reused_for_other_content_and_preview_is_volume_limited(): void
    {
        $admin = User::factory()->state(['status' => 'active', 'role' => 'super_admin'])->create();
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create(['name' => 'Destinatar căutat']);
        $data = $this->payload('all');
        $this->actingAs($admin)->get('/admin/notifications/create?q=Destinatar')->assertOk()->assertSee($user->email);
        $this->post('/admin/notifications', $data)->assertSessionHasNoErrors();
        $data['body'] = 'Alt mesaj';
        $this->post('/admin/notifications', $data)->assertConflict();
        User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        config()->set('notifications.max_recipients', 1);
        $campaign = NotificationCampaign::sole();
        $this->postJson('/admin/notifications/'.$campaign->id.'/preview')->assertUnprocessable()->assertJsonValidationErrors('audience');
        $this->assertDatabaseCount('notification_campaigns', 1);
        $this->assertDatabaseCount('notification_outbox', 0);
    }

    /** @return array<string,mixed> */
    private function payload(string $audience): array
    {
        return ['request_key' => (string) Str::uuid(), 'title' => 'Notificare reală', 'body' => 'Mesaj pentru contul tău.',
            'category' => 'system', 'audience' => $audience, 'internal_link' => '/dashboard'];
    }

    private function membership(User $user, Plan $plan, \DateTimeInterface $start, \DateTimeInterface $end): UserMembership
    {
        return UserMembership::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'source' => 'manual',
            'terms' => $plan->terms(), 'starts_at' => $start, 'ends_at' => $end]);
    }
}
