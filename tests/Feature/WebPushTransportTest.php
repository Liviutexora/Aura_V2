<?php

namespace Tests\Feature;

use App\Contracts\PushDnsResolver;
use App\Models\PushSubscription;
use App\Services\NativePushDnsResolver;
use App\Services\PushEndpointGuard;
use App\Services\PushHttpClientFactory;
use App\Services\StandardWebPushTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class WebPushTransportTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith([202, 0])]
    #[TestWith([429, 120])]
    #[TestWith([410, 0])]
    public function test_library_encrypts_payload_using_a_pinned_destination_and_exposes_only_sanitized_results(int $status, int $retry): void
    {
        $keys = VAPID::createVapidKeys();
        config()->set(['webpush.vapid.public_key' => $keys['publicKey'], 'webpush.vapid.private_key' => $keys['privateKey'],
            'webpush.vapid.subject' => 'mailto:push@example.test']);
        $this->app->instance(PushDnsResolver::class, new class implements PushDnsResolver
        {
            public function resolve(string $host): array
            {
                return ['8.8.8.8'];
            }
        });
        $history = [];
        $handler = HandlerStack::create(new MockHandler([new Response($status, ['Retry-After' => (string) $retry])]));
        $handler->push(Middleware::history($history));
        $client = new Client(['handler' => $handler]);
        $this->mock(PushHttpClientFactory::class, function ($mock) use ($client): void {
            $mock->shouldReceive('make')->once()->withArgs(fn (array $destination): bool => $destination['host'] === 'fcm.googleapis.com' && $destination['addresses'] === ['8.8.8.8'])->andReturn($client);
        });
        $subscription = PushSubscription::factory()->create();

        $result = app(StandardWebPushTransport::class)->send($subscription, ['message' => 'Payload de test privat'], 300);

        $this->assertSame(['status' => $status, 'retry_after' => $retry, 'error' => null], $result);
        $this->assertCount(1, $history);
        $this->assertSame('POST', $history[0]['request']->getMethod());
        $this->assertStringNotContainsString('Payload de test privat', (string) $history[0]['request']->getBody());
        $this->assertStringNotContainsString($keys['privateKey'], $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_http_client_disables_proxy_and_redirects_and_fixes_dns_for_actual_curl_handler(): void
    {
        $client = (new PushHttpClientFactory)->make(['endpoint' => 'https://fcm.googleapis.com/fcm/send/test',
            'host' => 'fcm.googleapis.com', 'addresses' => ['8.8.8.8']]);

        $this->assertFalse($client->getConfig('allow_redirects'));
        $this->assertSame('', $client->getConfig('proxy'));
        $this->assertTrue($client->getConfig('verify'));
        $this->assertSame(['https'], $client->getConfig('protocols'));
        $this->assertSame(['fcm.googleapis.com:443:8.8.8.8'], $client->getConfig('curl')[CURLOPT_RESOLVE]);
    }

    public function test_real_curl_handler_prepares_https_with_production_options_before_stopping_without_transfer(): void
    {
        $client = (new PushHttpClientFactory)->make(['endpoint' => 'https://fcm.googleapis.com/fcm/send/test',
            'host' => 'fcm.googleapis.com', 'addresses' => ['8.8.8.8']]);
        $factory = new class(new CurlFactory(0)) implements CurlFactoryInterface
        {
            public function __construct(private CurlFactory $factory) {}

            /** @param array<string, mixed> $options */
            public function create(RequestInterface $request, array $options): EasyHandle
            {
                $handle = $this->factory->create($request, $options);
                $this->release($handle);

                throw new \LogicException('Real cURL handle prepared; transfer disabled by test.');
            }

            public function release(EasyHandle $easy): void
            {
                $this->factory->release($easy);
            }
        };
        $client->getConfig('handler')->setHandler(new CurlHandler(['handle_factory' => $factory]));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Real cURL handle prepared; transfer disabled by test.');

        $client->sendRequest(new Request('POST', 'https://fcm.googleapis.com/fcm/send/test'));
    }

    public function test_real_curl_factory_rejects_http_before_transfer(): void
    {
        $client = (new PushHttpClientFactory)->make(['endpoint' => 'https://fcm.googleapis.com/fcm/send/test',
            'host' => 'fcm.googleapis.com', 'addresses' => ['8.8.8.8']]);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('The scheme "http" is not allowed by the protocols request option.');

        (new CurlFactory(0))->create(new Request('GET', 'http://fcm.googleapis.com/test'), $client->getConfig());
    }

    public function test_transport_exception_does_not_escape_with_endpoint_or_credentials(): void
    {
        $keys = VAPID::createVapidKeys();
        config()->set(['webpush.vapid.public_key' => $keys['publicKey'], 'webpush.vapid.private_key' => $keys['privateKey'],
            'webpush.vapid.subject' => 'mailto:push@example.test']);
        $this->app->instance(PushDnsResolver::class, new class implements PushDnsResolver
        {
            public function resolve(string $host): array
            {
                return ['8.8.8.8'];
            }
        });
        $this->mock(PushHttpClientFactory::class, function ($mock): void {
            $mock->shouldReceive('make')->once()->andThrow(new \RuntimeException('Sensitive endpoint and auth must stay private'));
        });

        $result = app(StandardWebPushTransport::class)->send(PushSubscription::factory()->create(), ['type' => 'test'], 300);

        $this->assertSame(['status' => 0, 'retry_after' => 0, 'error' => 'transport_unavailable'], $result);
    }

    public function test_changed_dns_to_private_space_is_refused_before_http_client_creation(): void
    {
        $this->app->instance(PushDnsResolver::class, new class implements PushDnsResolver
        {
            public function resolve(string $host): array
            {
                return ['127.0.0.1'];
            }
        });
        $this->mock(PushHttpClientFactory::class, fn ($mock) => $mock->shouldNotReceive('make'));

        $result = app(StandardWebPushTransport::class)->send(PushSubscription::factory()->create(), ['type' => 'test'], 300);

        $this->assertSame('endpoint_rejected', $result['error']);
    }

    public function test_key_generation_is_explicit_preserves_existing_keys_and_never_prints_private_material(): void
    {
        config()->set(['webpush.vapid.public_key' => null, 'webpush.vapid.private_key' => null]);
        $path = tempnam(sys_get_temp_dir(), 'aura-vapid-');
        file_put_contents($path, "APP_ENV=testing\nWEBPUSH_ENABLED=false\n");
        try {
            $this->artisan('webpush:generate-keys', ['--write-env' => true, '--env-file' => $path])->assertSuccessful();
            $contents = file_get_contents($path);
            preg_match('/WEBPUSH_VAPID_PRIVATE_KEY=([A-Za-z0-9_-]+)/', $contents, $match);
            $this->assertNotEmpty($match[1] ?? null);
            $this->assertStringNotContainsString($match[1], Artisan::output());
            $this->assertStringContainsString('WEBPUSH_ENABLED=false', $contents);
            $this->artisan('webpush:generate-keys', ['--write-env' => true, '--env-file' => $path])->assertFailed();
            $this->assertSame($contents, file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function test_dns_resolver_follows_bounded_cname_chains_before_address_validation(): void
    {
        $resolver = new class extends NativePushDnsResolver
        {
            public array $queried = [];

            protected function records(string $host): array
            {
                $this->queried[] = $host;

                return $host === 'fcm.googleapis.com' ? [['type' => 'CNAME', 'target' => 'push-cdn.example.']]
                    : [['type' => 'A', 'ip' => '8.8.8.8']];
            }
        };
        $this->app->instance(PushDnsResolver::class, $resolver);

        $result = app(PushEndpointGuard::class)->validate('https://fcm.googleapis.com/fcm/send/test');

        $this->assertSame(['fcm.googleapis.com', 'push-cdn.example'], $resolver->queried);
        $this->assertSame(['8.8.8.8'], $result['addresses']);
    }
}
