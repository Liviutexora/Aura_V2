<?php

namespace Tests\Feature;

use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\VerifyEmailCode;
use App\Services\AdminRoleService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminRoleTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    #[TestWith(['user', 'aura.dashboard'])]
    #[TestWith(['admin', 'aura.admin.workspace'])]
    #[TestWith(['super_admin', 'aura.admin.index'])]
    public function test_public_login_uses_the_database_role_and_discards_an_unsafe_intended_destination(string $role, string $destination): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);
        $this->withSession(['url.intended' => 'https://evil.example/admin'])->post('/login', [
            'email' => $user->email, 'password' => 'password', 'role' => 'super_admin', 'auth_version' => 999,
        ])->assertRedirectToRoute($destination)->assertSessionHas('auth_version', 0)->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($role, $user->fresh()->role);
    }

    #[TestWith(['user', 'aura.dashboard'])]
    #[TestWith(['admin', 'aura.admin.workspace'])]
    #[TestWith(['super_admin', 'aura.admin.index'])]
    public function test_legacy_login_uses_the_same_authentication_and_throttle(string $role, string $destination): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);
        $this->get('/admin/login')->assertRedirectToRoute('aura.login');
        $this->post('/admin/login', ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute($destination);
        $this->assertAuthenticatedAs($user);
    }

    public function test_switching_login_aliases_does_not_bypass_the_ip_limit(): void
    {
        Notification::fake();
        $user = User::factory()->create(['role' => 'admin']);
        $this->freezeTime();
        foreach (['/login', '/admin/login', '/login', '/admin/login', '/login'] as $path) {
            $this->post($path, ['email' => $user->email, 'password' => 'incorrect'])->assertSessionHasErrors('email');
        }
        $this->post('/admin/login', ['email' => $user->email, 'password' => 'password'])->assertTooManyRequests();
        $this->assertGuest();
    }

    #[TestWith(['admin', 'aura.admin.workspace'])]
    #[TestWith(['super_admin', 'aura.admin.index'])]
    public function test_email_verification_precedes_administrative_access(string $role, string $destination): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['role' => $role, 'status' => 'active']);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute('aura.verify-email');
        $this->get('/admin/workspace')->assertRedirectToRoute('aura.verify-email');
        $code = Notification::sent($user, VerifyEmailCode::class)->sole()->code;
        $this->post('/verify-email', ['code' => $code])->assertRedirectToRoute($destination);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    #[TestWith(['user', false])]
    #[TestWith(['admin', true])]
    #[TestWith(['super_admin', true])]
    public function test_minimal_panel_access_and_identity(string $role, bool $allowed): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active', 'name' => '<script>bad()</script>']);
        $response = $this->actingAs($user)->get('/admin/workspace');
        if (! $allowed) {
            $response->assertForbidden();

            return;
        }
        $response->assertOk()->assertSee('Responsabilitățile administrative vor fi configurate ulterior.')
            ->assertSee($user->email)->assertSee('Deconectare')->assertDontSee($user->name, false)
            ->assertDontSee('assets/admin/data.js', false)->assertDontSee('href="'.route('aura.admin.users').'"', false)
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }

    public function test_all_existing_sensitive_admin_routes_keep_the_server_super_admin_boundary(): void
    {
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->getName() ?? '', 'aura.admin.')
                || in_array($route->getName(), ['aura.admin.index', 'aura.admin.workspace', 'aura.admin.login', 'aura.admin.login.store',
                    'aura.admin.password.request', 'aura.admin.password.email', 'aura.admin.password.update'], true)) {
                continue;
            }
            $this->assertContains('super_admin', $route->gatherMiddleware(), $route->getName());
            $checked++;
        }
        $this->assertGreaterThan(80, $checked);
    }

    #[TestWith(['user'])]
    #[TestWith(['admin'])]
    public function test_every_sensitive_admin_route_rejects_direct_unprivileged_http_requests(string $role): void
    {
        $actor = User::factory()->create(['role' => $role, 'status' => 'active']);
        $this->actingAs($actor);
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->getName() ?? '', 'aura.admin.') || ! in_array('super_admin', $route->gatherMiddleware(), true)) {
                continue;
            }
            $path = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $response = $this->call($route->methods()[0], $path);
            $this->assertContains($response->status(), [403, 404], $route->getName().' must deny '.$role);
            $checked++;
        }
        $this->assertGreaterThan(80, $checked);
        $this->assertSame($role, $actor->fresh()->role);
    }

    #[TestWith(['user'])]
    #[TestWith(['admin'])]
    public function test_unprivileged_roles_cannot_reach_real_admin_modules_or_change_roles(string $role): void
    {
        $actor = User::factory()->create(['role' => $role, 'status' => 'active']);
        $target = User::factory()->create(['role' => 'user']);
        $this->actingAs($actor)->get('/admin/dashboard')->assertForbidden();
        $this->get('/admin/users')->assertForbidden();
        $this->get('/admin/admin-roles')->assertForbidden();
        $this->get('/admin/users/'.$target->id.'/admin-role')->assertForbidden();
        $this->post('/admin/users/'.$target->id.'/admin-role', ['confirmed' => '1', 'current_password' => 'password'])->assertForbidden();
        $this->delete('/admin/users/'.$actor->id.'/admin-role', ['confirmed' => '1', 'current_password' => 'password'])->assertForbidden();
        $this->post('/admin/users/'.$target->id.'/password', ['password' => 'other-password'])->assertForbidden();
        $this->assertSame('user', $target->fresh()->role);
        $this->assertSame($role, $actor->fresh()->role);
    }

    #[TestWith(['user', true, 'admin'])]
    #[TestWith(['admin', false, 'user'])]
    public function test_super_admin_changes_role_and_revokes_only_the_targets_security_context(string $role, bool $assign, string $expectedRole): void
    {
        $actor = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $target = User::factory()->create(['role' => $role, 'status' => 'active', 'remember_token' => 'old-remember']);
        $untouched = User::factory()->create(['role' => 'user']);
        $oldPassword = $target->password;
        $device = PushSubscription::factory()->create(['user_id' => $target->id, 'status' => 'pending', 'challenge_digest' => str_repeat('a', 64)]);
        $otherDevice = PushSubscription::factory()->create(['user_id' => $untouched->id, 'status' => 'active']);
        $delivery = PushDelivery::factory()->create(['push_subscription_id' => $device->id, 'status' => 'pending']);
        DB::table('password_reset_tokens')->insert(['email' => $target->email, 'token' => 'test-reset', 'created_at' => now()]);
        config(['session.driver' => 'database']);
        foreach ([$actor, $target, $untouched] as $user) {
            DB::table('sessions')->insert(['id' => 'test-session-'.$user->id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        }
        Log::spy();

        $this->actingAs($actor)->call($assign ? 'POST' : 'DELETE', '/admin/users/'.$target->id.'/admin-role',
            ['confirmed' => '1', 'current_password' => 'password'])->assertRedirectToRoute('aura.admin.users')->assertSessionHas('role_status');

        $fresh = $target->fresh();
        $this->assertSame($expectedRole, $fresh->role);
        $this->assertSame(1, $fresh->auth_version);
        $this->assertSame($oldPassword, $fresh->password);
        $this->assertNotSame('old-remember', $fresh->remember_token);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'test-session-'.$untouched->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'test-session-'.$actor->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $target->email]);
        $this->assertSame('revoked', $device->fresh()->status);
        $this->assertNull($device->fresh()->challenge_digest);
        $this->assertSame('skipped', $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->payload);
        $this->assertSame('active', $otherDevice->fresh()->status);
        $this->assertAuthenticatedAs($actor);
        Log::shouldHaveReceived('notice')->once()->with('admin.role_changed', \Mockery::on(fn ($context) => $context['admin_user_id'] === $actor->id && $context['target_user_id'] === $target->id
            && $context['previous_role'] === $role && $context['new_role'] === $expectedRole
            && ! isset($context['current_password'])));
        $this->get('/admin/users?q='.urlencode($target->email))->assertOk()->assertSee($expectedRole === 'admin' ? 'ADMIN' : 'Utilizator');
    }

    public function test_stale_sessions_cannot_gain_admin_access_and_role_reversion_does_not_restore_them(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);
        app(AdminRoleService::class)->change($actor, $target, true, 'password');
        $this->actingAs($target->fresh())->withSession(['auth_version' => 0])->getJson('/admin/workspace')->assertUnauthorized();
        $this->assertGuest();
        app(AdminRoleService::class)->change($actor, $target->fresh(), false, 'password');
        $this->actingAs($target->fresh())->withSession(['auth_version' => 0])->get('/settings')->assertRedirectToRoute('aura.login');
        $this->assertGuest();
        $this->assertSame(2, $target->fresh()->auth_version);
        $this->post('/login', ['email' => $target->email, 'password' => 'password'])->assertRedirectToRoute('aura.dashboard');
        $this->assertAuthenticatedAs($target);
    }

    public function test_old_remember_cookie_cannot_restore_access_after_a_role_change(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);
        $recaller = Auth::guard()->getRecallerName();
        $login = $this->post('/login', ['email' => $target->email, 'password' => 'password', 'remember' => '1'])->assertRedirectToRoute('aura.dashboard');
        $cookie = $login->getCookie($recaller)->getValue();
        app(AdminRoleService::class)->change($actor, $target->fresh(), true, 'password');
        Auth::forgetGuards();
        $this->app['session']->flush();

        $this->withCookie(config('session.cookie'), str_repeat('b', 40))->withCookie($recaller, $cookie)
            ->get('/admin/workspace')->assertRedirectToRoute('aura.admin.login');
        $this->assertGuest();
    }

    public function test_new_remember_cookie_restores_the_current_session_version(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);
        app(AdminRoleService::class)->change($actor, $target, true, 'password');
        $recaller = Auth::guard()->getRecallerName();
        $login = $this->post('/login', ['email' => $target->email, 'password' => 'password', 'remember' => '1'])->assertRedirectToRoute('aura.admin.workspace');
        $cookie = $login->getCookie($recaller)->getValue();
        Auth::forgetGuards();
        $this->app['session']->flush();

        $this->withCookie(config('session.cookie'), str_repeat('c', 40))->withCookie($recaller, $cookie)
            ->get('/admin/workspace')->assertOk()->assertSessionHas('auth_version', 1);
        $this->assertAuthenticatedAs($target);
    }

    #[TestWith(['super_admin'])]
    #[TestWith(['admin'])]
    public function test_grant_cannot_overwrite_a_privileged_target_or_an_existing_assignment(string $role): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => $role]);
        $this->actingAs($actor)->post('/admin/users/'.$target->id.'/admin-role', ['confirmed' => '1', 'current_password' => 'password'])->assertForbidden();
        if ($role === 'super_admin') {
            $this->delete('/admin/users/'.$target->id.'/admin-role', ['confirmed' => '1', 'current_password' => 'password'])->assertForbidden();
            $this->post('/admin/users/'.$actor->id.'/admin-role', ['confirmed' => '1', 'current_password' => 'password'])->assertForbidden();
        }
        $this->assertSame($role, $target->fresh()->role);
        $this->assertSame(0, $target->fresh()->auth_version);
    }

    #[TestWith([[], 'confirmed'])]
    #[TestWith([['confirmed' => '1'], 'current_password'])]
    #[TestWith([['confirmed' => '1', 'current_password' => 'incorrect'], 'current_password'])]
    #[TestWith([['confirmed' => '1', 'current_password' => 'password', 'role' => 'super_admin'], 'role'])]
    public function test_role_change_requires_explicit_confirmation_password_and_a_fixed_role(array $payload, string $error): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user']);
        $this->actingAs($actor)->postJson('/admin/users/'.$target->id.'/admin-role', $payload)->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertSame('user', $target->fresh()->role);
        $this->assertSame(0, $target->fresh()->auth_version);
    }

    #[TestWith(['inactive', true])]
    #[TestWith(['suspended', true])]
    #[TestWith(['active', false])]
    public function test_only_active_verified_users_are_eligible_for_a_grant(string $status, bool $verified): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user', 'status' => $status, 'email_verified_at' => $verified ? now() : null]);
        $this->actingAs($actor)->postJson('/admin/users/'.$target->id.'/admin-role', ['confirmed' => '1', 'current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->assertSame('user', $target->fresh()->role);
    }

    public function test_role_selection_confirmation_and_csrf_boundary(): void
    {
        $actor = User::factory()->create(['role' => 'super_admin']);
        $target = User::factory()->create(['role' => 'user', 'name' => '<script>bad()</script>']);
        $this->actingAs($actor)->get('/admin/admin-roles?q='.urlencode($target->email))->assertOk()
            ->assertSee($target->email)->assertDontSee($target->name, false)->assertSee('Selectează');
        $this->get('/admin/users/'.$target->id.'/admin-role')->assertOk()->assertSee('Confirmă atribuirea ADMIN')
            ->assertSee('name="_token"', false)->assertSee('name="confirmed"', false)->assertSee($target->email);
        $originalEnvironment = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->post('/admin/users/'.$target->id.'/admin-role', ['confirmed' => '1', 'current_password' => 'password'])->assertStatus(419);
        } finally {
            $this->app['env'] = $originalEnvironment;
        }
        $this->assertSame('user', $target->fresh()->role);
    }
}
