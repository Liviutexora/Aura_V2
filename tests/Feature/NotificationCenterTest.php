<?php

namespace Tests\Feature;

use App\Models\NotificationOutbox;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('notifications.enabled', true);
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    #[TestWith([null, null])]
    #[TestWith(['project', 999999])]
    #[TestWith(['mission', 999999])]
    #[TestWith(['https://evil.example', null])]
    public function test_missing_or_unavailable_notification_targets_fall_back_to_the_center_without_marking_read(?string $type, ?int $id): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $outbox = NotificationOutbox::factory()->create(['user_id' => $user->id]);
        app(NotificationService::class)->process($outbox->id);
        $message = $user->notifications()->sole();
        $message->update(['data' => [...$message->data, 'target_type' => $type, 'target_id' => $id]]);

        $this->actingAs($user)->get('/notifications/'.$message->id.'/open')->assertRedirectToRoute('aura.notifications')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        $this->assertNull($message->fresh()->read_at);
        $message->delete();
        $this->get('/notifications/'.$message->id.'/open')->assertRedirectToRoute('aura.notifications');
    }

    public function test_records_one_database_notification_and_does_not_recreate_a_purged_inbox_on_retry(): void
    {
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $service = app(NotificationService::class);
        $message = ['title' => 'Activitate nouă', 'body' => 'Verifică proiectul.', 'category' => 'system', 'internal_link' => '/dashboard'];
        $outbox = $service->enqueue($user, 'operation:1', $message);
        $duplicate = $service->enqueue($user, 'operation:1', $message);

        $service->process($outbox->id);
        $service->process($duplicate->id);

        $this->assertDatabaseCount('notification_outbox', 1);
        $this->assertDatabaseHas('notifications', ['id' => $outbox->notification_id, 'notifiable_id' => $user->id]);
        $this->assertDatabaseHas('notification_outbox', ['id' => $outbox->id, 'status' => 'recorded']);
        $this->assertSame(1, $user->notifications()->count());
        $user->notifications()->delete();
        $service->process($outbox->id);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_count_read_and_read_all_are_authoritative_and_idempotent(): void
    {
        $this->freezeTime();
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $outboxes = NotificationOutbox::factory()->count(2)->create(['user_id' => $user->id]);
        foreach ($outboxes as $outbox) {
            app(NotificationService::class)->process($outbox->id);
        }
        $this->actingAs($user)->getJson('/notifications/count')->assertOk()->assertJsonPath('unread_count', 2)->assertJsonPath('state_version', 2);
        $id = $outboxes->first()->notification_id;

        $this->patchJson('/notifications/'.$id.'/read')->assertOk()->assertJsonPath('unread_count', 1)->assertJsonPath('state_version', 3);
        $this->patchJson('/notifications/'.$id.'/read')->assertOk()->assertJsonPath('state_version', 3);
        $this->patchJson('/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 0)->assertJsonPath('state_version', 4);
        $this->patchJson('/notifications/read-all')->assertOk()->assertJsonPath('state_version', 4);

        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => now()]);
        $later = NotificationOutbox::factory()->create(['user_id' => $user->id]);
        app(NotificationService::class)->process($later->id);
        $this->getJson('/notifications/count')->assertOk()->assertJsonPath('unread_count', 1)->assertJsonPath('state_version', 5);
    }

    public function test_filters_and_paginates_real_notifications_and_refreshes_the_list_as_json(): void
    {
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $rows = NotificationOutbox::factory()->count(22)->create(['user_id' => $user->id]);
        foreach ($rows as $outbox) {
            app(NotificationService::class)->process($outbox->id);
        }
        app(NotificationService::class)->markRead($user, $rows->first()->notification_id);

        $this->actingAs($user)->get('/notifications')->assertOk()->assertViewHas('notifications', fn ($paginator) => $paginator->count() === 20 && $paginator->total() === 22);
        $this->get('/notifications?page=2')->assertOk()->assertViewHas('notifications', fn ($paginator) => $paginator->count() === 2);
        $this->get('/notifications?filter=unread')->assertOk()->assertViewHas('notifications', fn ($paginator) => $paginator->total() === 21);
        $this->getJson('/notifications?filter=unread')->assertOk()->assertJsonStructure(['html']);
        $this->getJson('/notifications?filter=invalid')->assertUnprocessable()->assertJsonValidationErrors('filter');
        $this->getJson('/notifications?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
    }

    public function test_shared_bell_and_preferences_use_real_data_on_user_pages(): void
    {
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $outbox = NotificationOutbox::factory()->create(['user_id' => $user->id]);
        app(NotificationService::class)->process($outbox->id);
        foreach (['/dashboard', '/settings', '/subscriptions', '/wallet', '/integrations'] as $path) {
            $response = $this->actingAs($user)->get($path)->assertOk()->assertSee('data-notification-widget', false)
                ->assertDontSee('mission-alerts', false)->assertDontSee('Notificări demonstrative.');
            $this->assertSame(1, substr_count($response->getContent(), 'data-notification-widget'));
            $this->assertSame(1, substr_count($response->getContent(), 'assets/aura/notifications.js'));
        }

        $this->from('/settings?section=preferences')->patch('/settings/notifications', ['mission_updates' => false, 'announcements' => false, 'user_id' => 999, 'role' => 'super_admin'])
            ->assertRedirect('/settings?section=preferences')->assertSessionHasNoErrors()->assertSessionHas('notification_status');
        $this->assertDatabaseHas('notification_preferences', ['user_id' => $user->id, 'mission_updates' => false, 'announcements' => false]);
        $this->assertSame('user', $user->fresh()->role);
        $this->get('/settings')->assertOk()->assertDontSee('Salvează notificările')->assertDontSee('data-push-settings', false);
        $this->get('/settings?section=preferences')->assertOk()->assertSee('Salvează notificările')
            ->assertSee('data-push-settings', false)->assertDontSee('preferință demo')->assertDontSee('id="profile-form"', false);
    }

    public function test_failed_recording_rolls_back_and_scanner_retries_without_duplicate_inbox(): void
    {
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $outbox = NotificationOutbox::factory()->create(['user_id' => $user->id]);
        $failOnce = true;
        DatabaseNotification::created(function () use (&$failOnce): void {
            if ($failOnce) {
                throw new \RuntimeException('Controlled database failure');
            }
        });

        try {
            app(NotificationService::class)->process($outbox->id);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseHas('notification_outbox', ['id' => $outbox->id, 'status' => 'pending', 'attempts' => 1]);
            $failOnce = false;
            $this->travel(2)->minutes();
            $this->artisan('notifications:process --sync')->assertSuccessful();
            $this->assertDatabaseHas('notification_outbox', ['id' => $outbox->id, 'status' => 'recorded']);
            $this->assertSame(1, $user->notifications()->count());
        } finally {
            DatabaseNotification::flushEventListeners();
        }
    }

    public function test_disabled_engine_preserves_the_previous_reminder_dialog_and_blocks_delivery(): void
    {
        config()->set('notifications.enabled', false);
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $outbox = NotificationOutbox::factory()->create(['user_id' => $user->id]);
        app(NotificationService::class)->process($outbox->id);

        $this->assertDatabaseCount('notifications', 0);
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('mission-alerts', false)->assertDontSee('data-notification-widget', false);
        $this->getJson('/notifications/count')->assertNotFound();
        $this->artisan('notifications:process --sync')->assertSuccessful();
    }

    public function test_optional_announcements_require_opt_in_and_do_not_backfill_skipped_messages(): void
    {
        $user = User::factory()->state(['status' => 'active', 'role' => 'user'])->create();
        $service = app(NotificationService::class);
        $message = ['title' => 'Noutate AURA', 'body' => 'Mesaj opțional.', 'category' => 'announcement'];
        $first = $service->enqueue($user, 'announcement:1', $message);
        $service->process($first->id);
        $this->assertDatabaseHas('notification_preferences', ['user_id' => $user->id, 'announcements' => false]);
        $this->assertDatabaseHas('notification_outbox', ['id' => $first->id, 'status' => 'skipped', 'error_code' => 'opted_out']);

        $this->actingAs($user)->patch('/settings/notifications', ['mission_updates' => true, 'announcements' => true])->assertSessionHasNoErrors();
        $second = $service->enqueue($user, 'announcement:2', $message);
        $service->process($first->id);
        $service->process($second->id);

        $this->assertSame(1, $user->notifications()->count());
        $this->assertDatabaseHas('notifications', ['id' => $second->notification_id]);
    }
}
