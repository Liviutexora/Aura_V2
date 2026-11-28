<?php

namespace App\Services;

use App\Models\NotificationCampaign;
use App\Models\User;
use App\Models\UserMembership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NotificationCampaignService
{
    public function __construct(private NotificationService $notifications, private NotificationTarget $targets) {}

    /** @param array<string,mixed> $data */
    public function save(User $admin, array $data, ?NotificationCampaign $campaign = null): NotificationCampaign
    {
        return DB::transaction(function () use ($admin, $data, $campaign): NotificationCampaign {
            $this->authorize($admin);
            $target = $this->targets->fromPath($data['internal_link'] ?? null);
            $userIds = array_values(array_unique(array_map('intval', $data['user_ids'] ?? [])));
            sort($userIds);
            $selector = ['user_ids' => $userIds, 'plan_id' => isset($data['plan_id']) ? (int) $data['plan_id'] : null];
            $fingerprint = hash('sha256', json_encode([$data['title'], $data['body'], $data['category'], $data['audience'], $selector, $target], JSON_THROW_ON_ERROR));
            $pushRequested = (bool) ($data['push_requested'] ?? false);
            if ($pushRequested) {
                $fingerprint = hash('sha256', $fingerprint.'|push');
            }
            $existing = $campaign
                ? NotificationCampaign::lockForUpdate()->findOrFail($campaign->id)
                : NotificationCampaign::where('creator_user_id', $admin->id)->where('request_key', $data['request_key'])->first();
            if ($existing && ! $campaign) {
                abort_unless(hash_equals($existing->request_fingerprint, $fingerprint), 409);

                return $existing;
            }
            if ($existing) {
                abort_unless(in_array($existing->status, ['draft', 'ready'], true), 409);
                abort_unless($existing->preview_version === (int) $data['preview_version'], 409);
                $existing->recipients()->delete();
            }
            $campaign = $existing ?? new NotificationCampaign;
            $campaign->fill([
                'creator_user_id' => $existing?->creator_user_id ?? $admin->id,
                'request_key' => $existing?->request_key ?? $data['request_key'],
                'request_fingerprint' => $existing?->request_fingerprint ?? $fingerprint,
                'title' => $data['title'], 'body' => $data['body'], 'category' => $data['category'],
                ...$target, 'audience' => $data['audience'],
                'selector' => $selector,
                'push_requested' => $pushRequested,
                'status' => 'draft', 'recipient_count' => 0, 'preparation_cursor' => 0,
                'preview_version' => ($existing?->preview_version ?? 0) + 1,
            ])->save();

            return $campaign;
        }, 3);
    }

    public function audience(NotificationCampaign $campaign): Builder
    {
        $query = User::where('role', 'user')->where('status', 'active')->whereNotNull('email_verified_at');
        if (in_array($campaign->audience, ['individual', 'selected'], true)) {
            $query->whereKey($campaign->selector['user_ids'] ?? []);
        }
        if ($campaign->audience === 'plan') {
            $query->whereIn('id', UserMembership::effectiveAt(now())
                ->where('plan_id', $campaign->selector['plan_id'])->select('user_id'));
        }

        return $query;
    }

    public function preview(User $admin, NotificationCampaign $candidate): void
    {
        DB::transaction(function () use ($admin, $candidate): void {
            $this->authorize($admin);
            $campaign = NotificationCampaign::lockForUpdate()->findOrFail($candidate->id);
            if (in_array($campaign->status, ['preparing', 'ready'], true)) {
                return;
            }
            abort_unless($campaign->status === 'draft', 409);
            if ($this->audience($campaign)->count() > config('notifications.max_recipients')) {
                throw ValidationException::withMessages(['audience' => 'Audiența depășește limita configurată. Alege un grup mai mic.']);
            }
            $campaign->update(['status' => 'preparing', 'upper_user_id' => User::max('id') ?? 0]);
        }, 3);
        $this->prepareBatch($candidate->id);
    }

    public function prepareBatch(string $campaignId): void
    {
        if (! config('notifications.enabled')) {
            return;
        }
        DB::transaction(function () use ($campaignId): void {
            $campaign = NotificationCampaign::lockForUpdate()->findOrFail($campaignId);
            if ($campaign->status !== 'preparing') {
                return;
            }
            $users = $this->audience($campaign)->where('id', '>', $campaign->preparation_cursor)
                ->where('id', '<=', $campaign->upper_user_id)->orderBy('id')
                ->limit(config('notifications.batch_size'))->get(['id']);
            foreach ($users as $user) {
                if ($campaign->recipient_count >= config('notifications.max_recipients')) {
                    $campaign->update(['status' => 'failed']);

                    return;
                }
                $this->notifications->enqueue($user, 'campaign:'.$campaign->id, [
                    'title' => $campaign->title, 'body' => $campaign->body, 'category' => $campaign->category,
                    'internal_link' => $this->targets->path($campaign->target_type, $campaign->target_id),
                ], 'campaign', campaignId: $campaign->id, push: $campaign->push_requested);
                $campaign->recipient_count++;
                $campaign->preparation_cursor = $user->id;
            }
            if ($users->count() < config('notifications.batch_size')) {
                $campaign->status = 'ready';
            }
            $campaign->save();
        }, 3);
    }

    public function publish(User $admin, NotificationCampaign $candidate, int $version): void
    {
        DB::transaction(function () use ($admin, $candidate, $version): void {
            $this->authorize($admin);
            $campaign = NotificationCampaign::lockForUpdate()->findOrFail($candidate->id);
            abort_unless($campaign->preview_version === $version, 409);
            if ($campaign->status === 'published') {
                return;
            }
            abort_unless($campaign->status === 'ready' && $campaign->recipient_count > 0, 409);
            $campaign->update(['status' => 'published', 'published_at' => now()]);
            $campaign->recipients()->where('status', 'pending')->update(['available_at' => now()]);
        }, 3);
    }

    public function cancel(User $admin, NotificationCampaign $candidate): void
    {
        DB::transaction(function () use ($admin, $candidate): void {
            $this->authorize($admin);
            $campaign = NotificationCampaign::lockForUpdate()->findOrFail($candidate->id);
            $campaign->update(['status' => 'cancelled']);
            $campaign->recipients()->where('status', 'pending')->update(['status' => 'skipped', 'error_code' => 'campaign_cancelled']);
        }, 3);
    }

    private function authorize(User $admin): void
    {
        $admin = User::lockForUpdate()->findOrFail($admin->id);
        abort_unless(config('notifications.enabled') && $admin->isSuperAdmin() && $admin->hasVerifiedEmail(), 403);
    }
}
