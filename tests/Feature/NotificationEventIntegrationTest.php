<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MissionSubmission;
use App\Models\MissionTemplate;
use App\Models\NotificationOutbox;
use App\Models\Opportunity;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserMembership;
use App\Services\MembershipNotificationScheduler;
use App\Services\MembershipService;
use App\Services\MissionProgress;
use App\Services\NotificationService;
use App\Services\ProjectEnrollment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationEventIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('notifications.enabled', true);
    }

    public function test_real_project_acceptance_review_completion_and_reminder_use_one_outbox(): void
    {
        $this->freezeTime();
        [$admin, $owner, $offer] = $this->catalog();
        app(MembershipService::class)->trial($owner, Plan::where('seed_key', 'standard')->sole()->id, (string) Str::uuid());
        $enrollment = app(ProjectEnrollment::class);
        $project = $enrollment->accept($owner, $offer, $owner);
        $enrollment->accept($owner, $offer, $owner);
        $enrollment->start($project, $owner);
        $mission = $project->missions()->sole();
        $step = $mission->steps()->sole();
        $progress = app(MissionProgress::class);
        $progress->submit($owner, $mission, $step->id, ['request_key' => (string) Str::uuid()]);
        $submission = MissionSubmission::sole();
        $progress->review($submission, $admin, 'rejected', 'Document incomplet');
        $progress->review($submission, $admin, 'rejected', 'Document incomplet');
        $progress->submit($owner, $mission, $step->id, ['request_key' => (string) Str::uuid()]);
        $progress->review(MissionSubmission::latest('id')->firstOrFail(), $admin, 'approved', null);

        $this->assertSame('completed', $project->fresh()->status);
        $this->assertSame(1, $project->events()->where('event_type', 'project_completed')->count());
        $this->assertSame(1, NotificationOutbox::where('source_key', 'mentor-unlocked')->count());
        $this->actingAs($owner)->put('/missions/'.$mission->id.'/reminder', ['remind_at' => now('Europe/Bucharest')->addHour()->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->travel(2)->hours();
        $this->artisan('schedule:run')->assertSuccessful();
        $this->artisan('schedule:run')->assertSuccessful();
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertSame(1, $project->events()->where('event_type', 'reminder_sent')->count());
        $this->assertSame(8, $owner->notifications()->count());
        $this->assertDatabaseCount('notifications', 8);
        $this->assertSame(0, $admin->notifications()->count());
        $this->assertSame(0, NotificationOutbox::where('status', 'failed')->count());
    }

    public function test_source_rollback_discards_intent_and_does_not_import_existing_events(): void
    {
        [$admin, $owner, $offer] = $this->catalog();
        app(MembershipService::class)->trial($owner, Plan::where('seed_key', 'standard')->sole()->id, (string) Str::uuid());
        $project = app(ProjectEnrollment::class)->accept($owner, $offer, $owner);
        $before = NotificationOutbox::count();
        DB::beginTransaction();
        $event = $project->events()->create(['event_type' => 'project_completed', 'event_key' => (string) Str::uuid(), 'occurred_at' => now()]);
        $this->assertSame($before + 1, NotificationOutbox::count());
        DB::rollBack();

        $this->assertDatabaseMissing('project_events', ['id' => $event->id]);
        $this->assertSame($before, NotificationOutbox::count());
        config()->set('notifications.enabled', false);
        $historical = $project->events()->create(['event_type' => 'reminder_sent', 'mission_id' => $project->missions()->sole()->id,
            'event_key' => (string) Str::uuid(), 'occurred_at' => now()->subMonth()]);
        config()->set('notifications.enabled', true);
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertDatabaseMissing('notification_outbox', ['source_key' => 'project-event:'.$historical->event_key]);
    }

    public function test_subscription_activation_warning_and_expiry_are_deduplicated_without_historical_expiries(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['status' => 'active']);
        $plan = Plan::where('seed_key', 'standard')->sole();
        $period = app(MembershipService::class)->trial($user, $plan->id, (string) Str::uuid());
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertSame(1, $user->notifications()->count());
        $this->travel(28)->days();
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertSame(2, $user->notifications()->count());
        $this->travel(3)->days();
        app(MembershipService::class)->closeExpired();
        app(MembershipService::class)->closeExpired();
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $this->assertSame(3, $user->notifications()->count());

        $historical = UserMembership::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'source' => 'manual',
            'terms' => $plan->terms(), 'starts_at' => now()->subYears(2), 'ends_at' => now()->subYear()]);
        app(MembershipService::class)->closeExpired();
        $this->assertDatabaseMissing('notification_outbox', ['source_type' => 'membership_expired', 'source_id' => $historical->id]);
        $this->assertNotNull($period->fresh()->closed_at);
    }

    public function test_scheduled_membership_activation_is_detected_and_stale_warning_is_skipped(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['status' => 'active']);
        $plan = Plan::where('seed_key', 'standard')->sole();
        $period = UserMembership::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'source' => 'manual',
            'terms' => $plan->terms(), 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
        app(MembershipNotificationScheduler::class)->scan();
        $this->assertDatabaseCount('notification_outbox', 0);
        $this->travel(25)->hours();
        app(MembershipNotificationScheduler::class)->scan();
        $this->assertDatabaseCount('notification_outbox', 2);
        $period->update(['ends_at' => now()->addDays(20)]);
        foreach (NotificationOutbox::all() as $outbox) {
            app(NotificationService::class)->process($outbox->id);
        }
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame(2, NotificationOutbox::where('error_code', 'source_changed')->count());
    }

    public function test_target_is_reauthorized_at_click_and_not_marked_read_by_get(): void
    {
        [$admin, $owner, $offer] = $this->catalog();
        app(MembershipService::class)->trial($owner, Plan::where('seed_key', 'standard')->sole()->id, (string) Str::uuid());
        $project = app(ProjectEnrollment::class)->accept($owner, $offer, $owner);
        $this->artisan('notifications:process --sync')->assertSuccessful();
        $outbox = NotificationOutbox::where('source_type', 'project_event')->where('payload->target_type', 'project')->sole();
        $this->actingAs($owner)->get('/notifications/'.$outbox->notification_id.'/open')->assertRedirectToRoute('aura.projects.show', $project);
        $this->assertNull($owner->notifications()->findOrFail($outbox->notification_id)->read_at);
        $mission = $project->missions()->firstOrFail();
        $missionOutbox = app(NotificationService::class)->enqueue($owner, 'mission-click:1', [
            'title' => 'Misiune', 'body' => 'Verifică misiunea.', 'category' => 'missions', 'internal_link' => '/missions/'.$mission->id,
        ]);
        app(NotificationService::class)->process($missionOutbox->id);
        $this->get('/notifications/'.$missionOutbox->notification_id.'/open')->assertRedirectToRoute('aura.missions.show', $mission);
        $other = User::factory()->create(['status' => 'active']);
        $project->update(['user_id' => $other->id]);
        $this->get('/notifications/'.$outbox->notification_id.'/open')->assertRedirectToRoute('aura.notifications');
        $this->get('/notifications/'.$missionOutbox->notification_id.'/open')->assertRedirectToRoute('aura.notifications');
        $this->assertNull($owner->notifications()->findOrFail($missionOutbox->notification_id)->read_at);
    }

    public function test_failed_project_acceptance_rolls_back_the_event_and_notification_intent(): void
    {
        [$admin, $owner, $offer] = $this->catalog();
        app(MembershipService::class)->trial($owner, Plan::where('seed_key', 'standard')->sole()->id, (string) Str::uuid());
        $offer->templates()->update(['status' => 'draft']);

        $this->actingAs($owner)->post('/opportunities/'.$offer->id.'/projects')->assertSessionHasErrors('opportunity');

        $this->assertDatabaseCount('projects', 0);
        $this->assertDatabaseCount('project_events', 0);
        $this->assertSame(0, NotificationOutbox::where('source_type', 'project_event')->count());
    }

    /** @return array{User,User,Opportunity} */
    private function catalog(): array
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $owner = User::factory()->create(['status' => 'active']);
        $category = Category::create(['name' => 'Test', 'slug' => 'test', 'visibility' => 'all', 'status' => 'active']);
        $offer = Opportunity::create(['category_id' => $category->id, 'title' => 'Proiect real', 'summary' => 'Descriere', 'provider' => 'Furnizor',
            'terms' => 'Condiții', 'difficulty' => 'Ușor', 'estimated_minutes' => 10, 'starts_at' => now()->subDay(),
            'status' => 'published', 'created_by' => $admin->id, 'updated_by' => $admin->id,
            'reward_type' => 'non_cash', 'reward_unit' => 'non_cash', 'reward_label' => 'Participare', 'payer' => 'Furnizor']);
        $template = MissionTemplate::create(['opportunity_id' => $offer->id, 'title' => 'Misiune reală', 'verification_method' => 'user_declaration',
            'position' => 1, 'assign_on_accept' => true, 'is_required' => true, 'status' => 'active']);
        $template->steps()->create(['position' => 1, 'title' => 'Confirmă pasul', 'verification_method' => 'admin_approval', 'status' => 'active']);

        return [$admin, $owner, $offer];
    }
}
