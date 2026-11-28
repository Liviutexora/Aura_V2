<?php

namespace App\Services;

use App\Models\NotificationOutbox;
use App\Models\UserMembership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MembershipNotificationScheduler
{
    public function __construct(private NotificationService $notifications) {}

    public function startedAt(): CarbonImmutable
    {
        $startedAt = DB::table('notification_clock')->where('id', 1)->value('started_at');
        if ($startedAt !== null) {
            return CarbonImmutable::parse($startedAt);
        }

        return DB::transaction(function (): CarbonImmutable {
            $clock = DB::table('notification_clock')->where('id', 1)->lockForUpdate()->first();
            $startedAt = $clock->started_at ?? now()->toDateTimeString();
            DB::table('notification_clock')->where('id', 1)->update(['started_at' => $startedAt]);

            return CarbonImmutable::parse($startedAt);
        }, 3);
    }

    public function scan(): void
    {
        if (! config('notifications.enabled')) {
            return;
        }
        $startedAt = $this->startedAt();
        foreach (['activated', 'expiring'] as $stage) {
            $query = UserMembership::effectiveAt(now());
            if ($stage === 'activated') {
                $query->where('starts_at', '>=', $startedAt);
            } else {
                $query->where('ends_at', '<=', now()->addDays(config('notifications.expiry_warning_days')));
            }
            $query->whereNotExists(function ($query) use ($stage): void {
                $query->selectRaw('1')->from('notification_outbox')
                    ->whereColumn('notification_outbox.source_id', 'user_memberships.id')
                    ->where('notification_outbox.source_type', 'membership_'.$stage);
            })->orderBy('id')->limit(100)->get()->each(fn (UserMembership $period) => $this->enqueue($period, $stage));
        }
    }

    public function enqueue(UserMembership $period, string $stage): void
    {
        $title = match ($stage) {
            'activated' => 'Abonament activat', 'expiring' => 'Abonamentul se apropie de expirare',
            'expired' => 'Perioada de abonament s-a încheiat',
        };
        $this->notifications->enqueue($period->user, 'membership:'.$period->id.':'.$stage, [
            'title' => $title,
            'body' => $stage === 'expired'
                ? 'O perioadă de abonament s-a încheiat. Verifică abonamentul și accesul actual în cont.'
                : 'Perioada ta de abonament se încheie la '.$period->ends_at->timezone('Europe/Bucharest')->format('d.m.Y H:i').'.',
            'category' => 'subscription', 'internal_link' => '/subscriptions',
            'metadata' => ['ends_at' => $period->ends_at->toIso8601String(), 'stage' => $stage],
        ], 'membership_'.$stage, $period->id);
    }

    public function isCurrent(NotificationOutbox $outbox): bool
    {
        $period = UserMembership::find($outbox->source_id);
        if (! $period || $period->ends_at->toIso8601String() !== ($outbox->payload['metadata']['ends_at'] ?? null)) {
            return false;
        }
        $stage = $outbox->payload['metadata']['stage'];

        return $stage === 'expired' ? $period->ends_at->lessThanOrEqualTo(now())
            : $period->starts_at->lessThanOrEqualTo(now()) && $period->ends_at->greaterThan(now());
    }
}
