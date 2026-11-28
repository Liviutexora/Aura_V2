<?php

namespace App\Services;

use App\Contracts\WebPushTransport;
use App\Models\PushSubscription;
use Illuminate\Validation\ValidationException;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Log\NullLogger;
use Throwable;

class StandardWebPushTransport implements WebPushTransport
{
    public function __construct(private PushEndpointGuard $guard, private PushHttpClientFactory $clients) {}

    public function send(PushSubscription $subscription, array $payload, int $ttl): array
    {
        try {
            $destination = $this->guard->validate($subscription->endpoint);
            $primary = config('webpush.vapid');
            $keys = $subscription->key_id === $primary['key_id'] ? $primary : (config('webpush.previous_keys')[$subscription->key_id] ?? null);
            if (! $keys || empty($keys['public_key']) || empty($keys['private_key']) || empty($primary['subject'])) {
                return ['status' => 0, 'retry_after' => 0, 'error' => 'vapid_configuration'];
            }
            $push = new WebPush(['VAPID' => ['subject' => $primary['subject'], 'publicKey' => $keys['public_key'], 'privateKey' => $keys['private_key']]],
                ['TTL' => $ttl, 'urgency' => 'normal'], client: $this->clients->make($destination), logger: new NullLogger);
            $report = $push->sendOneNotification(Subscription::create([
                'endpoint' => $destination['endpoint'], 'publicKey' => $subscription->p256dh,
                'authToken' => $subscription->auth, 'contentEncoding' => 'aes128gcm',
            ]), json_encode($payload, JSON_THROW_ON_ERROR));
            $response = $report->getResponse();
            $status = $response?->getStatusCode() ?? 0;
            $header = $response?->getHeaderLine('Retry-After') ?? '';
            $retry = ctype_digit($header) ? (int) $header : max(0, (strtotime($header) ?: time()) - time());

            return ['status' => $status, 'retry_after' => min(86400, $retry), 'error' => $status === 0 ? 'transport_unavailable' : null];
        } catch (ValidationException) {
            return ['status' => 0, 'retry_after' => 0, 'error' => 'endpoint_rejected'];
        } catch (Throwable) {
            return ['status' => 0, 'retry_after' => 0, 'error' => 'transport_unavailable'];
        }
    }
}
