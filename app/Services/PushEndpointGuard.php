<?php

namespace App\Services;

use App\Contracts\PushDnsResolver;
use Illuminate\Validation\ValidationException;

class PushEndpointGuard
{
    public function __construct(private PushDnsResolver $dns) {}

    /** @return array{endpoint:string, host:string, addresses:list<string>} */
    public function validate(string $endpoint): array
    {
        $parts = parse_url($endpoint);
        if (strlen($endpoint) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint) || preg_match('/%0[ad]/i', $endpoint)
            || ! $parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user'], $parts['pass'])
            || isset($parts['user']) || isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            $this->reject();
        }
        $host = strtolower($parts['host'] ?? '');
        $allowed = in_array($host, config('webpush.allowed_hosts', []), true);
        foreach (config('webpush.allowed_suffixes', []) as $suffix) {
            $allowed = $allowed || ($host !== $suffix && str_ends_with($host, '.'.$suffix));
        }
        if (! $allowed || ! preg_match('/\A[a-z0-9.-]+\z/D', $host) || empty($parts['path']) || $parts['path'] === '/') {
            $this->reject();
        }
        $addresses = $this->dns->resolve($host);
        if ($addresses === [] || count($addresses) > 64) {
            $this->reject();
        }
        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                $this->reject();
            }
        }

        return ['endpoint' => 'https://'.$host.$parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : ''),
            'host' => $host, 'addresses' => array_values(array_unique($addresses))];
    }

    public function isPublicAddress(string $address): bool
    {
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (str_contains($address, ':')) {
            $bytes = inet_pton($address);

            return $bytes !== false && (ord($bytes[0]) & 0xE0) === 0x20;
        }
        $bytes = array_map('intval', explode('.', $address));

        return $bytes[0] < 224 && $bytes[0] !== 0
            && ! ($bytes[0] === 100 && $bytes[1] >= 64 && $bytes[1] <= 127)
            && ! ($bytes[0] === 198 && in_array($bytes[1], [18, 19], true))
            && ! ($bytes[0] === 192 && $bytes[1] === 0 && $bytes[2] === 0);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['endpoint' => 'Endpoint Push nepermis sau indisponibil.']);
    }
}
