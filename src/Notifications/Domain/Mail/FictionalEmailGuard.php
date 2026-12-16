<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

use App\Contracts\Notifications\FictionalEmailCheckerInterface;

final readonly class FictionalEmailGuard implements FictionalEmailCheckerInterface
{
    private const array RESERVED_NON_ROUTABLE_SUFFIXES = [
        '.local',
        '.invalid',
        '.test',
        '.localhost',
    ];

    public function isFictionalOrNonRoutable(
        string $email,
        ?string $carrierShortCode = null,
        ?string $carrierLoginDomainSuffix = null,
    ): bool {
        $normalized = strtolower(trim($email));
        $atPos = strrpos($normalized, '@');
        if ($atPos === false || $atPos === 0 || $atPos === strlen($normalized) - 1) {
            return true;
        }

        $domain = substr($normalized, $atPos + 1);
        if ($domain === '' || $domain === 'localhost') {
            return true;
        }

        foreach (self::RESERVED_NON_ROUTABLE_SUFFIXES as $suffix) {
            if (str_ends_with($domain, $suffix)) {
                return true;
            }
        }

        $shortCode = $carrierShortCode !== null ? strtolower(trim($carrierShortCode)) : '';
        if ($shortCode !== '') {
            $domainSuffix = $carrierLoginDomainSuffix !== null && trim($carrierLoginDomainSuffix) !== ''
                ? strtolower(trim($carrierLoginDomainSuffix))
                : 'de';

            if ($domain === $shortCode.'.'.$domainSuffix) {
                return true;
            }
        }

        return false;
    }
}
