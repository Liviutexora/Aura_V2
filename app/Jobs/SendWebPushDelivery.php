<?php

namespace App\Jobs;

use App\Services\PushDeliveryService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class SendWebPushDelivery implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 45;

    public int $uniqueFor = 120;

    public function __construct(public int $deliveryId, bool $confirmation = false)
    {
        $this->onQueue(config($confirmation ? 'webpush.confirmation_queue' : 'webpush.queue', $confirmation ? 'webpush-confirmations' : 'webpush'));
        if ($confirmation) {
            $this->onConnection(config('webpush.confirmation_connection', 'database'));
        }
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    public function handle(PushDeliveryService $service): void
    {
        try {
            $service->process($this->deliveryId);
        } catch (Throwable) {
            throw new RuntimeException('webpush_processing_failed');
        }
    }
}
