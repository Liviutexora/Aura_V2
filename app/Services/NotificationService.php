<?php

namespace App\Services;

use App\Models\NotificationCampaign;
use App\Models\NotificationOutbox;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\UserInboxNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class NotificationService
{
    public function __construct(private NotificationTarget $targets) {}

    /**
     * The caller records this intent inside the source operation's transaction.
     *
     * @param  array{title:string, body:string, category:string, internal_link?:?string, metadata?:array<string, mixed>}  $message
     */
    public function enqueue(User $recipient, string $sourceKey, array $message, string $sourceType = 'module',
        ?int $sourceId = null, ?string $campaignId = null, bool $push = true): ?NotificationOutbox
    {
        if (! config('notifications.enabled')) {
            return null;
        }
        $validated = Validator::make($message, [
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:1000'],
            'category' => ['required', Rule::in(['system', 'projects', 'missions', 'subscription', 'announcement'])],
            'internal_link' => ['nullable', 'string', 'max:200'],
            'metadata' => ['sometimes', 'array'],
        ])->validate();
        Validator::make(['key' => $sourceKey, 'type' => $sourceType], [
            'key' => ['required', 'string', 'max:160'], 'type' => ['required', 'string', 'max:40'],
        ])->validate();
        $target = $this->targets->fromPath($validated['internal_link'] ?? null);
        $payload = ['schema_version' => 1, 'title' => $validated['title'], 'body' => $validated['body'],
            'category' => $validated['category'], ...$target, 'source_key' => $sourceKey,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'campaign_id' => $campaignId,
            'metadata' => $validated['metadata'] ?? [], 'push_requested' => $push];

        return NotificationOutbox::firstOrCreate(['source_key' => $sourceKey, 'user_id' => $recipient->id], [
            'source_type' => $sourceType, 'source_id' => $sourceId, 'campaign_id' => $campaignId,
            'notification_id' => (string) Str::uuid(), 'payload' => $payload,
            'available_at' => $campaignId ? null : now(),
        ]);
    }

    public function preference(User $user): NotificationPreference
    {
        return NotificationPreference::firstOrCreate(['user_id' => $user->id]);
    }

    public function process(int $outboxId): void
    {
        if (! config('notifications.enabled')) {
            return;
        }
        try {
            DB::transaction(function () use ($outboxId): void {
                $candidate = NotificationOutbox::find($outboxId);
                if (! $candidate) {
                    return;
                }
                $campaign = $candidate->campaign_id
                    ? NotificationCampaign::lockForUpdate()->find($candidate->campaign_id) : null;
                $outbox = NotificationOutbox::lockForUpdate()->find($outboxId);
                if (! $outbox || $outbox->status !== 'pending' || ! $outbox->available_at || $outbox->available_at->isFuture()) {
                    return;
                }
                if ($outbox->campaign_id && $campaign?->status !== 'published') {
                    return;
                }
                $user = User::lockForUpdate()->find($outbox->user_id);
                $preference = $user ? $this->preference($user) : null;
                $category = $outbox->payload['category'];
                $reason = match (true) {
                    ! $user || ! $user->isActive() || ! $user->hasVerifiedEmail() => 'recipient_ineligible',
                    str_starts_with($outbox->source_type, 'membership_') && ! app(MembershipNotificationScheduler::class)->isCurrent($outbox) => 'source_changed',
                    $campaign !== null && ! app(NotificationCampaignService::class)->audience($campaign)->whereKey($user->id)->exists() => 'audience_changed',
                    $category === 'announcement' && ! $preference->announcements => 'opted_out',
                    in_array($category, ['missions', 'projects'], true) && ! $preference->mission_updates => 'opted_out',
                    default => null,
                };
                if ($reason) {
                    $outbox->update(['status' => 'skipped', 'error_code' => $reason]);

                    return;
                }
                $user->notifyNow(new UserInboxNotification($outbox->payload, $outbox->notification_id));
                $preference->increment('state_version');
                $outbox->update(['status' => 'recorded', 'recorded_at' => now(), 'error_code' => null]);
                try {
                    DB::transaction(fn () => app(PushDeliveryService::class)->recordFor($outbox));
                } catch (Throwable) {
                    NotificationOutbox::whereKey($outbox->id)->update(['push_error_code' => 'fanout_failed', 'push_prepared_at' => null]);
                }
            }, 3);
        } catch (Throwable) {
            DB::transaction(function () use ($outboxId): void {
                $outbox = NotificationOutbox::lockForUpdate()->find($outboxId);
                if (! $outbox || $outbox->status !== 'pending') {
                    return;
                }
                $attempts = $outbox->attempts + 1;
                $outbox->update(['attempts' => $attempts, 'status' => $attempts >= 5 ? 'failed' : 'pending',
                    'available_at' => now()->addSeconds(min(3600, 30 * (2 ** $attempts))), 'error_code' => 'recording_failed']);
            }, 3);
        }
    }

    /** @return array{viewer_key:string, unread_count:int, state_version:int, recent:array<int, array<string,mixed>>} */
    public function state(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $preference = $this->preference($user);
            $recent = $user->notifications()->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get()
                ->map(fn ($notification): array => [
                    'id' => $notification->id, 'title' => $notification->data['title'],
                    'body' => $notification->data['body'], 'created_at' => $notification->created_at->toIso8601String(),
                    'read_at' => $notification->read_at?->toIso8601String(),
                    'read_url' => route('aura.notifications.read', $notification->id),
                    'open_url' => isset($notification->data['target_type']) ? route('aura.notifications.open', $notification->id) : null,
                ])->all();

            return ['viewer_key' => hash_hmac('sha256', (string) $user->id, csrf_token()), 'unread_count' => $user->unreadNotifications()->count(),
                'state_version' => $preference->state_version, 'recent' => $recent];
        }, 3);
    }

    public function markRead(User $user, ?string $notificationId = null): void
    {
        DB::transaction(function () use ($user, $notificationId): void {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $preference = $this->preference($user);
            if ($notificationId !== null) {
                $user->notifications()->whereKey($notificationId)->firstOrFail();
            }
            $changed = $user->unreadNotifications()->when($notificationId !== null, fn ($query) => $query->whereKey($notificationId))
                ->update(['read_at' => now()]);
            if ($changed) {
                $preference->increment('state_version');
            }
        }, 3);
    }
}
