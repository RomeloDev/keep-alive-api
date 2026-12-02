<?php

namespace App\Services;

class DnsLookup
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function lookup(string $host): array|false
    {
        return @dns_get_record($host.'.', DNS_A);
    }
}
