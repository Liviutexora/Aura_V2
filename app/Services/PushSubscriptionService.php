<?php

namespace App\Services;

use App\Jobs\SendWebPushDelivery;
use App\Models\NotificationPreference;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PushSubscriptionService
{
    public function __construct(private PushEndpointGuard $guard) {}

    public function sessionFingerprint(string $sessionId): string
    {
        return hash_hmac('sha256', $sessionId, config('app.key'));
    }

    public function securityFingerprint(User $user): string
    {
        return hash_hmac('sha256', implode('|', [$user->getAuthPassword(), $user->email,
            $user->email_verified_at?->toIso8601String(), $user->status, $user->role]), config('app.key'));
    }

    public function enabled(): bool
    {
        return config('webpush.enabled') && config('notifications.enabled') && config('pwa.enabled')
            && config('pwa.worker_enabled') && ! config('pwa.worker_retirement');
    }

    public function requireConfigured(): void
    {
        abort_unless($this->enabled(), 409, 'Notificările pe dispozitiv nu sunt disponibile.');
        abort_unless(config('webpush.vapid.public_key') && config('webpush.vapid.private_key') && config('webpush.vapid.subject'), 503, 'Web Push nu este configurat.');
    }

    /** @param array<string,mixed> $data */
    public function register(Request $request, array $data): PushSubscription
    {
        $this->requireConfigured();
        $destination = $this->guard->validate($data['endpoint']);
        $this->validateKeys($data['keys']['p256dh'], $data['keys']['auth']);

        try {
            return DB::transaction(function () use ($request, $data, $destination): PushSubscription {
                $user = User::lockForUpdate()->findOrFail($request->user()->id);
                abort_unless($user->isActive() && $user->hasVerifiedEmail(), 403);
                $hash = hash('sha256', $destination['endpoint']);
                $subscription = PushSubscription::where('endpoint_hash', $hash)->lockForUpdate()->first();
                abort_if($subscription && $subscription->user_id !== $user->id, 409, 'Asocierea anterioară trebuie încheiată. Dezabonează browserul și activează din nou.');
                $occupiesSlot = $subscription && in_array($subscription->status, ['pending', 'active'], true) && $subscription->expires_at->isFuture()
                    && ($subscription->status !== 'pending' || $subscription->challenge_expires_at?->isFuture());
                $occupied = PushSubscription::where('user_id', $user->id)->where('expires_at', '>', now())
                    ->where(fn ($query) => $query->where('status', 'active')->orWhere(fn ($query) => $query->where('status', 'pending')->where('challenge_expires_at', '>', now())))->count();
                if (! $occupiesSlot && $occupied >= config('webpush.max_devices')) {
                    throw ValidationException::withMessages(['endpoint' => 'Limita de dispozitive a fost atinsă. Revocă un dispozitiv vechi.']);
                }
                $session = $this->sessionFingerprint($request->session()->getId());
                abort_if($this->isSessionRevoked($session), 409, 'Sesiunea a fost revocată. Autentifică-te din nou.');
                $security = $this->securityFingerprint($user);
                $expiry = CarbonImmutable::now()->addDays(config('webpush.binding_days'));
                if (! empty($data['expirationTime'])) {
                    $browserExpiry = CarbonImmutable::createFromTimestampMs($data['expirationTime']);
                    $expiry = $browserExpiry->lessThan($expiry) ? $browserExpiry : $expiry;
                }
                abort_unless($expiry->isFuture(), 422);
                if ($subscription && $this->eligible($subscription, $user) && hash_equals($subscription->session_fingerprint, $session)
                    && $subscription->key_id === config('webpush.vapid.key_id')
                    && hash_equals($subscription->p256dh, $data['keys']['p256dh']) && hash_equals($subscription->auth, $data['keys']['auth'])) {
                    $subscription->update(['last_seen_at' => now(), 'expires_at' => $expiry->lessThan($subscription->expires_at) ? $expiry : $subscription->expires_at]);

                    return $subscription;
                }
                if ($subscription) {
                    PushDelivery::where('push_subscription_id', $subscription->id)->whereIn('status', ['pending', 'processing'])
                        ->update(['status' => 'skipped', 'error_code' => 'binding_changed', 'payload' => null]);
                }
                $challenge = bin2hex(random_bytes(32));
                $subscription ??= new PushSubscription;
                $subscription->fill(['user_id' => $user->id, 'endpoint_hash' => $hash, 'endpoint' => $destination['endpoint'],
                    'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'], 'key_id' => config('webpush.vapid.key_id'),
                    'binding_id' => (string) Str::uuid(), 'session_fingerprint' => $session, 'security_fingerprint' => $security,
                    'status' => 'pending', 'challenge_digest' => hash('sha256', $challenge),
                    'challenge_expires_at' => now()->addSeconds(config('webpush.challenge_ttl')), 'expires_at' => $expiry,
                    'last_seen_at' => now(), 'activated_at' => null, 'revoked_at' => null])->save();
                $delivery = PushDelivery::create(['push_subscription_id' => $subscription->id, 'binding_id' => $subscription->binding_id,
                    'purpose' => 'challenge', 'payload' => ['schema_version' => 1, 'type' => 'challenge', 'subscription_id' => $subscription->id,
                        'binding_id' => $subscription->binding_id, 'challenge' => $challenge],
                    'available_at' => now(), 'expires_at' => $subscription->challenge_expires_at]);
                DB::afterCommit(function () use ($delivery): void {
                    try {
                        SendWebPushDelivery::dispatch($delivery->id, true);
                    } catch (Throwable) {
                        PushDelivery::whereKey($delivery->id)->where('status', 'pending')->update(['error_code' => 'queue_unavailable']);
                    }
                });

                return $subscription;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Endpoint deja asociat. Reia activarea controlată pe dispozitiv.');
        }
    }

    public function confirm(Request $request, string $id, string $challenge, ?string $binding = null): void
    {
        $this->requireConfigured();
        DB::transaction(function () use ($request, $id, $challenge, $binding): void {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $subscription = PushSubscription::where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            abort_unless($subscription->status === 'pending' && $subscription->challenge_expires_at?->isFuture()
                && ($binding === null || hash_equals($subscription->binding_id, $binding))
                && $subscription->expires_at->isFuture() && $user->isActive() && $user->hasVerifiedEmail()
                && hash_equals($subscription->session_fingerprint, $this->sessionFingerprint($request->session()->getId()))
                && ! $this->isSessionRevoked($subscription->session_fingerprint)
                && hash_equals($subscription->security_fingerprint, $this->securityFingerprint($user))
                && hash_equals($subscription->challenge_digest ?? '', hash('sha256', $challenge)), 409, 'Confirmarea dispozitivului nu mai este validă.');
            $subscription->update(['status' => 'active', 'activated_at' => now(), 'challenge_digest' => null, 'challenge_expires_at' => null]);
            NotificationPreference::firstOrCreate(['user_id' => $user->id])->update(['push_enabled' => true]);
            PushDelivery::where('push_subscription_id', $id)->where('purpose', 'challenge')->update(['payload' => null]);
        }, 3);
    }

    public function currentSession(PushSubscription $subscription, User $user, string $sessionId): bool
    {
        return hash_equals($subscription->session_fingerprint, $this->sessionFingerprint($sessionId))
            && ! $this->isSessionRevoked($subscription->session_fingerprint)
            && $user->isActive() && $user->hasVerifiedEmail()
            && hash_equals($subscription->security_fingerprint, $this->securityFingerprint($user));
    }

    public function confirmationContext(Request $request, string $id, string $binding): PushSubscription
    {
        $this->requireConfigured();

        return DB::transaction(function () use ($request, $id, $binding): PushSubscription {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $subscription = PushSubscription::where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            abort_unless($this->currentSession($subscription, $user, $request->session()->getId())
                && hash_equals($subscription->binding_id, $binding) && $subscription->expires_at->isFuture()
                && ($subscription->status === 'active' || ($subscription->status === 'pending' && $subscription->challenge_expires_at?->isFuture())), 409);

            return $subscription;
        }, 3);
    }

    public function eligible(PushSubscription $subscription, User $user): bool
    {
        return $subscription->status === 'active' && $subscription->expires_at->isFuture()
            && ! $this->isSessionRevoked($subscription->session_fingerprint)
            && $user->isActive() && $user->hasVerifiedEmail()
            && hash_equals($subscription->security_fingerprint, $this->securityFingerprint($user));
    }

    public function revoke(User $user, string $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $subscription = PushSubscription::where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            $subscription->update(['status' => 'revoked', 'revoked_at' => now(), 'challenge_digest' => null]);
            PushDelivery::where('push_subscription_id', $id)->whereIn('status', ['pending', 'processing'])
                ->update(['status' => 'skipped', 'error_code' => 'subscription_revoked', 'payload' => null]);
        }, 3);
    }

    public function revokeSession(User $user, string $sessionId): void
    {
        if (! Schema::hasTable('push_subscriptions')) {
            return;
        }
        DB::transaction(function () use ($user, $sessionId): void {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $fingerprint = $this->sessionFingerprint($sessionId);
            if (Schema::hasTable('push_session_revocations')) {
                DB::table('push_session_revocations')->updateOrInsert(['session_fingerprint' => $fingerprint],
                    ['user_id' => $user->id, 'expires_at' => now()->addDays(config('webpush.binding_days') + 1)]);
            }
            $ids = PushSubscription::where('user_id', $user->id)->where('session_fingerprint', $fingerprint)
                ->whereIn('status', ['active', 'pending'])->pluck('id');
            foreach ($ids as $id) {
                $this->revoke($user, $id);
            }
        }, 3);
    }

    public function isSessionRevoked(string $fingerprint): bool
    {
        return DB::table('push_session_revocations')->where('session_fingerprint', $fingerprint)->where('expires_at', '>', now())->exists();
    }

    private function validateKeys(string $public, string $auth): void
    {
        $point = $this->decode($public);
        $secret = $this->decode($auth);
        $valid = strlen($point) === 65 && $point[0] === "\x04" && strlen($secret) === 16;
        if ($valid) {
            $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$point), 64, "\n")."-----END PUBLIC KEY-----\n";
            $valid = @openssl_pkey_get_public($pem) !== false;
        }
        if (! $valid) {
            throw ValidationException::withMessages(['keys' => 'Cheile dispozitivului Push sunt invalide.']);
        }
    }

    private function decode(string $value): string
    {
        if (! preg_match('/\A[A-Za-z0-9_-]+\z/D', $value)) {
            return '';
        }

        return base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true) ?: '';
    }
}
