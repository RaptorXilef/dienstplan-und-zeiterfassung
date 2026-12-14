<?php

declare(strict_types=1);

namespace App\Identity\Domain;

final readonly class FictionalLoginEmailBuilder
{
    public const string DEFAULT_DOMAIN_SUFFIX = 'de';

    public function build(
        string $personnelNumber,
        string $carrierShortCode,
        string $domainSuffix = self::DEFAULT_DOMAIN_SUFFIX,
    ): string {
        $localPart = $this->normalizeLocalPart($personnelNumber);
        $shortCode = $this->normalizeShortCode($carrierShortCode);
        $suffix = $this->normalizeDomainSuffix($domainSuffix);

        $email = sprintf('%s@%s.%s', $localPart, $shortCode, $suffix);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException(sprintf('Aus den Angaben konnte keine gueltige Login-Adresse erzeugt werden ("%s").', $email));
        }

        return $email;
    }

    private function normalizeLocalPart(string $personnelNumber): string
    {
        $lower = strtolower(trim($personnelNumber));
        $compact = preg_replace('/\s+/', '', $lower) ?? '';
        $sanitized = preg_replace('/[^a-z0-9._-]/', '', $compact) ?? '';
        $sanitized = trim($sanitized, '.-_');

        if ($sanitized === '' || mb_strlen($sanitized) > 64 || str_contains($sanitized, '..')) {
            throw new \InvalidArgumentException('Die Personalnummer fuer eine fiktive Login-Adresse muss gueltige Zeichen (Ziffern/Buchstaben) enthalten.');
        }

        return $sanitized;
    }

    private function normalizeShortCode(string $carrierShortCode): string
    {
        $normalized = strtolower(trim($carrierShortCode));
        if (mb_strlen($normalized) < 2 || mb_strlen($normalized) > 20 || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,18}[a-z0-9])?$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Das Traegerkuerzel muss 2 bis 20 Zeichen lang sein (Kleinbuchstaben, Ziffern, Bindestriche).');
        }

        return $normalized;
    }

    private function normalizeDomainSuffix(string $domainSuffix): string
    {
        $normalized = ltrim(strtolower(trim($domainSuffix)), '.');
        if ($normalized === '') {
            return self::DEFAULT_DOMAIN_SUFFIX;
        }

        if (preg_match('/^[a-z]{2,10}$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Die Domain-Endung muss aus 2 bis 10 Buchstaben bestehen (z. B. "de").');
        }

        return $normalized;
    }
}
