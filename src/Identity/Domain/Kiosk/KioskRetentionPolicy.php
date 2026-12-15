<?php

declare(strict_types=1);

namespace App\Identity\Domain\Kiosk;

final readonly class KioskRetentionPolicy
{
    public const int DEFAULT_RETENTION_DAYS = 30;
    public const int MIN_RETENTION_DAYS = 1;
    public const int MAX_RETENTION_DAYS = 3650;

    public function expiresAt(\DateTimeImmutable $now, ?int $retentionDays): ?\DateTimeImmutable
    {
        if ($retentionDays === null) {
            return null;
        }

        if ($retentionDays < self::MIN_RETENTION_DAYS || $retentionDays > self::MAX_RETENTION_DAYS) {
            throw new \InvalidArgumentException(sprintf('Die Speicherdauer muss zwischen %d und %d Tagen liegen (oder unbegrenzt sein).', self::MIN_RETENTION_DAYS, self::MAX_RETENTION_DAYS));
        }

        return $now->modify(sprintf('+%d days', $retentionDays));
    }

    public function isEnrollmentValid(?\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): bool
    {
        if ($expiresAt === null) {
            return true;
        }

        return $expiresAt > $now;
    }

    public function formatRetentionLabel(?int $retentionDays): string
    {
        if ($retentionDays === null) {
            return 'Unbegrenzt';
        }

        return $retentionDays === 1 ? '1 Tag' : sprintf('%d Tage', $retentionDays);
    }
}
