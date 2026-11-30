<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminRoleService
{
    public function change(User $actor, User $subject, bool $assign, #[\SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($actor, $subject, $assign, $password): void {
            $users = User::whereKey([$actor->id, $subject->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $admin = $users->get($actor->id);
            $target = $users->get($subject->id);
            abort_unless($admin?->isSuperAdmin() && $admin->hasVerifiedEmail()
                && (int) $admin->auth_version === (int) $actor->auth_version, 403);
            abort_unless($target && ! $admin->is($target) && $target->role === ($assign ? 'user' : 'admin'), 403);
            if ($assign && (! $target->isActive() || ! $target->hasVerifiedEmail())) {
                throw ValidationException::withMessages(['user' => 'Selectează un cont activ, cu email verificat.']);
            }
            if (! Hash::check($password, $admin->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => 'Parola SUPER ADMIN este incorectă.']);
            }

            $previousRole = $target->role;
            $target->forceFill([
                'role' => $assign ? 'admin' : 'user',
                'auth_version' => (int) $target->auth_version + 1,
                'remember_token' => Str::random(60),
            ])->save();

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                    ->where('user_id', $target->id)->delete();
            }
            DB::table('password_reset_tokens')->where('email', $target->email)->delete();

            if (Schema::hasTable('push_subscriptions')) {
                foreach (PushSubscription::where('user_id', $target->id)->whereIn('status', ['active', 'pending'])->pluck('id') as $id) {
                    app(PushSubscriptionService::class)->revoke($target, $id);
                }
            }

            Log::notice('admin.role_changed', [
                'admin_user_id' => $admin->id,
                'target_user_id' => $target->id,
                'previous_role' => $previousRole,
                'new_role' => $target->role,
                'occurred_at' => now()->toIso8601String(),
            ]);
        }, 3);
    }
}
