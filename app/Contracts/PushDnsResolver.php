<?php

namespace App\Contracts;

interface PushDnsResolver
{
    /** @return list<string> */
    public function resolve(string $host): array;
}
