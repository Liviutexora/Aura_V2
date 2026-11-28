<?php

namespace App\Services;

use App\Contracts\PushDnsResolver;

class NativePushDnsResolver implements PushDnsResolver
{
    public function resolve(string $host): array
    {
        $pending = [$host];
        $visited = [];
        $addresses = [];
        while ($pending !== [] && count($visited) < 6) {
            $current = array_shift($pending);
            if (isset($visited[$current]) || strlen($current) > 253 || ! preg_match('/\A[a-z0-9.-]+\z/iD', $current)) {
                continue;
            }
            $visited[$current] = true;
            foreach ($this->records($current) as $record) {
                if (isset($record['ip']) || isset($record['ipv6'])) {
                    $addresses[] = $record['ip'] ?? $record['ipv6'];
                } elseif (($record['type'] ?? null) === 'CNAME' && isset($record['target'])) {
                    $pending[] = rtrim(strtolower($record['target']), '.');
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    /** @return list<array<string,mixed>> */
    protected function records(string $host): array
    {
        return @dns_get_record($host, DNS_A | DNS_AAAA | DNS_CNAME) ?: [];
    }
}
