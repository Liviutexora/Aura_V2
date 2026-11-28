<?php

namespace App\Observers;

use App\Models\SubscriptionEvent;
use App\Services\MembershipNotificationScheduler;

class SubscriptionEventObserver
{
    public function __construct(private MembershipNotificationScheduler $notifications) {}

    public function created(SubscriptionEvent $event): void
    {
        if (! config('notifications.enabled') || ! $event->membership_id) {
            return;
        }
        $period = $event->membership;
        if (in_array($event->type, ['activated', 'upgraded', 'plan_changed'], true) && $period->starts_at->lessThanOrEqualTo(now())) {
            $this->notifications->enqueue($period, 'activated');
        }
        if ($event->type === 'expired' && $period->ends_at->greaterThanOrEqualTo($this->notifications->startedAt())) {
            $this->notifications->enqueue($period, 'expired');
        }
    }
}
