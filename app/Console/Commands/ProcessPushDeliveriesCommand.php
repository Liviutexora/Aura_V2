<?php

namespace App\Console\Commands;

use App\Jobs\SendWebPushDelivery;
use App\Models\NotificationOutbox;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Services\PushDeliveryService;
use App\Services\PushSubscriptionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessPushDeliveriesCommand extends Command
{
    protected $signature = 'webpush:process {--sync : Trimite un lot în procesul curent, numai pentru operare controlată}';

    protected $description = 'Recuperează și programează livrările Web Push separat de inbox';

    public function handle(PushSubscriptionService $subscriptions, PushDeliveryService $deliveries): int
    {
        if (! $subscriptions->enabled()) {
            $this->info('Web Push este dezactivat.');

            return self::SUCCESS;
        }
        DB::table('push_session_revocations')->where('expires_at', '<=', now())->delete();
        PushSubscription::whereIn('status', ['pending', 'active'])
            ->where(fn ($query) => $query->where('expires_at', '<=', now())->orWhere(fn ($query) => $query->where('status', 'pending')->where('challenge_expires_at', '<=', now())))
            ->update(['status' => 'expired', 'revoked_at' => now()]);
        foreach (NotificationOutbox::where('status', 'recorded')->whereNull('push_prepared_at')->orderBy('id')->limit(config('webpush.batch_size'))->pluck('id') as $id) {
            try {
                $deliveries->recover($id);
            } catch (Throwable) {
                NotificationOutbox::whereKey($id)->update(['push_error_code' => 'fanout_failed']);
            }
        }
        $ids = PushDelivery::where(function ($query): void {
            $query->where(fn ($query) => $query->where('status', 'pending')->where('available_at', '<=', now()))
                ->orWhere(fn ($query) => $query->where('status', 'processing')->where('lease_expires_at', '<=', now()));
        })->orderByRaw("case when purpose = 'challenge' then 0 else 1 end")->orderBy('id')->limit(config('webpush.batch_size'))->get(['id', 'purpose']);
        foreach ($ids as $delivery) {
            if ($this->option('sync')) {
                $deliveries->process($delivery->id);
            } else {
                SendWebPushDelivery::dispatch($delivery->id, $delivery->purpose === 'challenge');
            }
        }
        $this->info('Livrări programate/procesate: '.$ids->count());

        return self::SUCCESS;
    }
}
