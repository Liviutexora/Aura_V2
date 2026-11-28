<?php

namespace App\Console\Commands;

use App\Jobs\PrepareNotificationCampaign;
use App\Jobs\ProcessNotificationOutbox;
use App\Models\NotificationCampaign;
use App\Models\NotificationOutbox;
use App\Services\MembershipNotificationScheduler;
use App\Services\NotificationCampaignService;
use App\Services\NotificationService;
use Illuminate\Console\Command;

class ProcessNotificationOutboxCommand extends Command
{
    protected $signature = 'notifications:process {--sync : Procesează un lot fără queue worker}';

    protected $description = 'Recuperează pregătiri de campanii și notificări interne în loturi limitate';

    public function handle(NotificationService $notifications, NotificationCampaignService $campaigns,
        MembershipNotificationScheduler $memberships): int
    {
        if (! config('notifications.enabled')) {
            $this->info('Notificările interne sunt dezactivate.');

            return self::SUCCESS;
        }
        $memberships->scan();
        foreach (NotificationCampaign::where('status', 'preparing')->oldest()->limit(10)->get(['id']) as $campaign) {
            if ($this->option('sync')) {
                $campaigns->prepareBatch($campaign->id);
            } else {
                PrepareNotificationCampaign::dispatch($campaign->id);
            }
        }
        $ids = NotificationOutbox::where('status', 'pending')->where('available_at', '<=', now())
            ->orderBy('id')->limit(config('notifications.batch_size'))->pluck('id');
        foreach ($ids as $id) {
            if ($this->option('sync')) {
                $notifications->process($id);
            } else {
                ProcessNotificationOutbox::dispatch($id);
            }
        }
        $this->info('Lot procesat: '.$ids->count().' intenții interne.');

        return self::SUCCESS;
    }
}
