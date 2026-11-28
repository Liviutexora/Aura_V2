<?php

namespace App\Contracts;

use App\Models\PushSubscription;

interface WebPushTransport
{
    /**
     * @param  array<string,mixed>  $payload
     * @return array{status:int, retry_after:int, error:?string}
     */
    public function send(PushSubscription $subscription, array $payload, int $ttl): array;
}
