<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Notifications\Domain\Mail\HostDnsResolverInterface;

final readonly class NativeHostDnsResolver implements HostDnsResolverInterface
{
    public function resolveIps(string $host): array
    {
        $trimmed = trim($host, " \t\n\r\0\x0B[]");
        if ($trimmed === '') {
            return [];
        }

        if (filter_var($trimmed, FILTER_VALIDATE_IP) !== false) {
            return [$trimmed];
        }

        $ips = [];

        $records = @dns_get_record($trimmed, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[$ip] = true;
                }
            }
        }

        if ($ips === []) {
            $ipv4List = @gethostbynamel($trimmed);
            if (is_array($ipv4List)) {
                foreach ($ipv4List as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                        $ips[$ip] = true;
                    }
                }
            }
        }

        return array_keys($ips);
    }
}
