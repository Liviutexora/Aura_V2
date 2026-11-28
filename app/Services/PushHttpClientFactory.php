<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Psr\Http\Client\ClientInterface;

class PushHttpClientFactory
{
    /** @param array{endpoint:string,host:string,addresses:list<string>} $destination */
    public function make(array $destination): ClientInterface
    {
        $address = $destination['addresses'][0];
        $pinned = str_contains($address, ':') ? '['.$address.']' : $address;

        return new Client([
            'handler' => HandlerStack::create(new CurlHandler),
            'allow_redirects' => false, 'http_errors' => false, 'verify' => true, 'proxy' => '',
            'protocols' => ['https'],
            'timeout' => config('webpush.http_timeout'), 'connect_timeout' => 5,
            'curl' => [CURLOPT_RESOLVE => [$destination['host'].':443:'.$pinned]],
        ]);
    }
}
