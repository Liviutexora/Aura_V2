<?php

namespace App\Jobs;

use App\Services\NotificationCampaignService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PrepareNotificationCampaign implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public string $campaignId)
    {
        $this->onQueue(config('notifications.queue'));
        $this->afterCommit();
    }

    public function handle(NotificationCampaignService $campaigns): void
    {
        $campaigns->prepareBatch($this->campaignId);
    }
}
