<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

interface HostDnsResolverInterface
{
    /**
     * Resolves all IPv4 and IPv6 addresses for a given hostname.
     * Returns an empty list if resolution fails.
     *
     * @return list<string>
     */
    public function resolveIps(string $host): array;
}
