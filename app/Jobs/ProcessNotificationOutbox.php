<?php

namespace App\Jobs;

use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessNotificationOutbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $outboxId)
    {
        $this->onQueue(config('notifications.queue'));
        $this->afterCommit();
    }

    public function handle(NotificationService $notifications): void
    {
        $notifications->process($this->outboxId);
    }
}
