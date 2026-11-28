<?php

namespace App\Services;

use App\Contracts\WebPushTransport;
use App\Models\NotificationOutbox;
use App\Models\NotificationPreference;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PushDeliveryService
{
    public function __construct(private PushSubscriptionService $subscriptions, private WebPushTransport $transport) {}

    public function recordFor(NotificationOutbox $outbox): void
    {
        if ($outbox->push_prepared_at) {
            return;
        }
        if (! $outbox->notification()->exists() || $outbox->recorded_at->addSeconds(config('webpush.ttl'))->lessThanOrEqualTo(now())) {
            $outbox->update(['push_prepared_at' => now(), 'push_error_code' => 'inbox_unavailable_or_expired']);

            return;
        }
        if ($this->subscriptions->enabled() && ($outbox->payload['push_requested'] ?? false)
            && NotificationPreference::where('user_id', $outbox->user_id)->where('push_enabled', true)->exists()) {
            foreach (PushSubscription::where('user_id', $outbox->user_id)->where('status', 'active')->where('expires_at', '>', now())->with('user')->orderBy('id')->limit(config('webpush.max_devices'))->get() as $subscription) {
                if ($this->subscriptions->eligible($subscription, $subscription->user)) {
                    PushDelivery::firstOrCreate(['notification_id' => $outbox->notification_id, 'push_subscription_id' => $subscription->id], [
                        'binding_id' => $subscription->binding_id, 'purpose' => 'notification', 'available_at' => now(),
                        'expires_at' => $outbox->recorded_at->addSeconds(config('webpush.ttl')),
                    ]);
                }
            }
        }
        $outbox->update(['push_prepared_at' => now(), 'push_error_code' => null]);
    }

    public function recover(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $outbox = NotificationOutbox::lockForUpdate()->find($id);
            if (! $outbox || $outbox->status !== 'recorded' || $outbox->push_prepared_at) {
                return;
            }
            $this->recordFor($outbox);
        }, 3);
    }

    public function process(int $id): void
    {
        if (! $this->subscriptions->enabled()) {
            return;
        }
        $claim = DB::transaction(function () use ($id): ?PushDelivery {
            $delivery = PushDelivery::lockForUpdate()->find($id);
            if (! $delivery || ! in_array($delivery->status, ['pending', 'processing'], true)
                || $delivery->available_at->isFuture() || ($delivery->status === 'processing' && $delivery->lease_expires_at?->isFuture())) {
                return null;
            }
            if (! $this->canSend($delivery) || $delivery->expires_at->isPast() || $delivery->attempts >= config('webpush.max_attempts')) {
                $delivery->update(['status' => 'skipped', 'error_code' => 'delivery_ineligible', 'payload' => null]);

                return null;
            }
            $delivery->update(['status' => 'processing', 'lease_token' => (string) Str::uuid(),
                'lease_expires_at' => now()->addSeconds(config('webpush.lease_seconds')), 'attempts' => $delivery->attempts + 1]);

            return $delivery->fresh();
        }, 3);
        if (! $claim) {
            return;
        }
        $subscription = PushSubscription::with('user')->find($claim->push_subscription_id);
        if (! $this->subscriptions->enabled() || ! $this->canSend($claim)) {
            PushDelivery::whereKey($id)->where('lease_token', $claim->lease_token)->update(['status' => 'skipped', 'error_code' => 'binding_changed', 'payload' => null]);

            return;
        }
        $payload = $claim->purpose === 'challenge' ? $claim->payload : $this->payload($claim, $subscription);
        try {
            $result = $this->transport->send($subscription, $payload, max(1, $claim->expires_at->timestamp - now()->timestamp));
        } catch (Throwable) {
            $result = ['status' => 0, 'retry_after' => 0, 'error' => 'transport_unavailable'];
        }
        DB::transaction(function () use ($claim, $result): void {
            $delivery = PushDelivery::whereKey($claim->id)->where('status', 'processing')->where('lease_token', $claim->lease_token)->lockForUpdate()->first();
            if (! $delivery) {
                return;
            }
            $status = $result['status'];
            $retryable = $status === 0 || $status === 429 || $status >= 500;
            $permanentError = in_array($result['error'], ['endpoint_rejected', 'vapid_configuration'], true);
            $state = match (true) {
                $status >= 200 && $status < 300 => 'accepted',
                in_array($status, [404, 410], true) => 'expired',
                $retryable && ! $permanentError && $delivery->attempts < config('webpush.max_attempts') => 'pending',
                default => 'failed',
            };
            $delay = max($result['retry_after'], min(1800, 30 * (2 ** $delivery->attempts)) + random_int(0, 15));
            if ($state === 'pending' && now()->addSeconds($delay)->greaterThanOrEqualTo($delivery->expires_at)) {
                $state = 'failed';
            }
            $delivery->update(['status' => $state, 'response_code' => $status ?: null,
                'error_code' => $state === 'accepted' ? null : ($result['error'] ?? 'push_http_'.$status),
                'available_at' => now()->addSeconds($delay), 'lease_token' => null, 'lease_expires_at' => null,
                'accepted_at' => $state === 'accepted' ? now() : null,
                'payload' => $state === 'pending' ? $delivery->payload : null]);
            if ($state === 'expired') {
                PushSubscription::whereKey($delivery->push_subscription_id)->where('binding_id', $delivery->binding_id)
                    ->update(['status' => 'expired', 'revoked_at' => now()]);
            }
        }, 3);
    }

    private function canSend(PushDelivery $delivery): bool
    {
        $subscription = PushSubscription::with('user')->find($delivery->push_subscription_id);
        if (! $subscription || $subscription->binding_id !== $delivery->binding_id || $subscription->expires_at->isPast()
            || $this->subscriptions->isSessionRevoked($subscription->session_fingerprint)
            || ! $subscription->user->isActive() || ! $subscription->user->hasVerifiedEmail()
            || ! hash_equals($subscription->security_fingerprint, $this->subscriptions->securityFingerprint($subscription->user))) {
            return false;
        }
        if ($delivery->purpose === 'challenge') {
            return $subscription->status === 'pending' && $subscription->challenge_expires_at?->isFuture()
                && ! empty($delivery->payload['challenge'])
                && hash_equals($subscription->challenge_digest ?? '', hash('sha256', $delivery->payload['challenge']));
        }
        $notification = $delivery->notification;
        $preference = NotificationPreference::where('user_id', $subscription->user_id)->first();
        $category = $notification?->data['category'] ?? null;

        return $subscription->status === 'active' && $notification && $preference?->push_enabled
            && $notification->notifiable_type === $subscription->user->getMorphClass()
            && (string) $notification->notifiable_id === (string) $subscription->user_id
            && (! config('webpush.skip_read') || $notification->read_at === null)
            && ($category !== 'announcement' || $preference->announcements)
            && (! in_array($category, ['missions', 'projects'], true) || $preference->mission_updates);
    }

    /** @return array<string,mixed> */
    private function payload(PushDelivery $delivery, PushSubscription $subscription): array
    {
        return DB::transaction(function () use ($delivery, $subscription): array {
            User::whereKey($subscription->user_id)->lockForUpdate()->firstOrFail();
            $notification = $delivery->notification;

            return ['schema_version' => 1, 'type' => 'notification', 'binding_id' => $subscription->binding_id,
                'notification_id' => $notification->id,
                'url' => isset($notification->data['target_type']) ? route('aura.notifications.open', $notification->id, false) : '/notifications',
                'unread_count' => $subscription->user->unreadNotifications()->count(),
                'state_version' => (int) NotificationPreference::where('user_id', $subscription->user_id)->value('state_version')];
        }, 3);
    }
}
