<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\UserId;

final readonly class AccountLifecyclePolicy
{
    public const int DEFAULT_RETENTION_YEARS = 10;
    public const int MIN_RETENTION_YEARS = 1;
    public const int MAX_RETENTION_YEARS = 30;

    /**
     * @var list<int>
     */
    public const array RETENTION_YEAR_PRESETS = [8, 10];

    public const string ANONYMIZED_DISPLAY_NAME = 'Geloeschtes Konto';

    public function isEffectivelyActive(
        bool $isActive,
        ?\DateTimeImmutable $deactivatedAt,
        ?\DateTimeImmutable $accessEndDate,
        ?\DateTimeImmutable $anonymizedAt,
        \DateTimeImmutable $now,
    ): bool {
        if (!$isActive || $deactivatedAt !== null || $anonymizedAt !== null) {
            return false;
        }

        return !$this->isExpiredByAccessEndDate($accessEndDate, $now);
    }

    /**
     * Access remains active ON accessEndDate (e.g. last working day 2026-12-31)
     * and is blocked starting the day after (2027-01-01).
     */
    public function isExpiredByAccessEndDate(
        ?\DateTimeImmutable $accessEndDate,
        \DateTimeImmutable $now,
    ): bool {
        if ($accessEndDate === null) {
            return false;
        }

        return $now->format('Y-m-d') > $accessEndDate->format('Y-m-d');
    }

    public function needsExitDateFinalization(
        bool $isActive,
        ?\DateTimeImmutable $deactivatedAt,
        ?\DateTimeImmutable $accessEndDate,
        ?\DateTimeImmutable $anonymizedAt,
        \DateTimeImmutable $now,
    ): bool {
        if ($anonymizedAt !== null) {
            return false;
        }

        if (!$this->isExpiredByAccessEndDate($accessEndDate, $now)) {
            return false;
        }

        return $isActive || $deactivatedAt === null;
    }

    public function calculateScheduledDeletionAt(
        \DateTimeImmutable $referenceDate,
        int $retentionYears = self::DEFAULT_RETENTION_YEARS,
    ): \DateTimeImmutable {
        if ($retentionYears < self::MIN_RETENTION_YEARS || $retentionYears > self::MAX_RETENTION_YEARS) {
            throw new \InvalidArgumentException(sprintf('Die Aufbewahrungsdauer muss zwischen %d und %d Jahren liegen.', self::MIN_RETENTION_YEARS, self::MAX_RETENTION_YEARS));
        }

        $targetYear = (int) $referenceDate->format('Y') + $retentionYears;
        $month = (int) $referenceDate->format('n');
        $day = (int) $referenceDate->format('j');

        $firstOfTargetMonth = $referenceDate->setDate($targetYear, $month, 1)->setTime(0, 0, 0);
        $maxDayInTargetMonth = (int) $firstOfTargetMonth->format('t');

        return $firstOfTargetMonth->setDate($targetYear, $month, min($day, $maxDayInTargetMonth));
    }

    public function assertValidScheduledDeletionAt(
        ?\DateTimeImmutable $scheduledDeletionAt,
        ?\DateTimeImmutable $accessEndDate,
    ): void {
        if ($scheduledDeletionAt === null || $accessEndDate === null) {
            return;
        }

        if ($scheduledDeletionAt->format('Y-m-d') < $accessEndDate->format('Y-m-d')) {
            throw new \InvalidArgumentException('Das Loeschdatum darf nicht vor dem Austritts-/Enddatum liegen.');
        }
    }

    public function isDueForRetentionAnonymization(
        UserRole $role,
        bool $isActive,
        ?\DateTimeImmutable $deactivatedAt,
        ?\DateTimeImmutable $accessEndDate,
        ?\DateTimeImmutable $scheduledDeletionAt,
        ?\DateTimeImmutable $anonymizedAt,
        \DateTimeImmutable $now,
    ): bool {
        if ($role === UserRole::SuperAdmin) {
            return false;
        }

        if ($anonymizedAt !== null || $scheduledDeletionAt === null) {
            return false;
        }

        if ($this->isEffectivelyActive($isActive, $deactivatedAt, $accessEndDate, $anonymizedAt, $now)) {
            return false;
        }

        return $now->format('Y-m-d') >= $scheduledDeletionAt->format('Y-m-d');
    }

    /**
     * @return non-empty-string
     */
    public function anonymizedEmailFor(UserId $userId): string
    {
        return sprintf('deleted-%s@anonymized.invalid', $userId->toString());
    }

    public function anonymizedDisplayName(): string
    {
        return self::ANONYMIZED_DISPLAY_NAME;
    }

    public function describeStatus(
        bool $isActive,
        ?\DateTimeImmutable $deactivatedAt,
        ?\DateTimeImmutable $accessEndDate,
        ?\DateTimeImmutable $scheduledDeletionAt,
        ?\DateTimeImmutable $anonymizedAt,
        \DateTimeImmutable $now,
    ): AccountLifecycleStatusView {
        if ($anonymizedAt !== null) {
            return new AccountLifecycleStatusView(
                status: AccountLifecycleStatus::Anonymized,
                badgeLabel: 'Anonymisiert',
                badgeClass: 'badge-muted',
                detailText: sprintf('Anonymisiert am %s', $anonymizedAt->format('d.m.Y')),
            );
        }

        if (!$this->isEffectivelyActive($isActive, $deactivatedAt, $accessEndDate, $anonymizedAt, $now)) {
            $label = $scheduledDeletionAt !== null
                ? sprintf('Gesperrt (Loeschung am %s)', $scheduledDeletionAt->format('d.m.Y'))
                : 'Gesperrt';

            $detail = null;
            if ($this->isExpiredByAccessEndDate($accessEndDate, $now) && $accessEndDate !== null) {
                $detail = sprintf('Austrittsdatum %s ueberschritten', $accessEndDate->format('d.m.Y'));
            } elseif ($deactivatedAt !== null) {
                $detail = sprintf('Deaktiviert am %s', $deactivatedAt->format('d.m.Y'));
            }

            return new AccountLifecycleStatusView(
                status: AccountLifecycleStatus::Locked,
                badgeLabel: $label,
                badgeClass: 'badge-danger-soft',
                detailText: $detail,
            );
        }

        if ($accessEndDate !== null) {
            $detail = $scheduledDeletionAt !== null
                ? sprintf('Loeschung geplant am %s', $scheduledDeletionAt->format('d.m.Y'))
                : null;

            return new AccountLifecycleStatusView(
                status: AccountLifecycleStatus::ScheduledExit,
                badgeLabel: sprintf('Endet am %s', $accessEndDate->format('d.m.Y')),
                badgeClass: 'badge-warning',
                detailText: $detail,
            );
        }

        return new AccountLifecycleStatusView(
            status: AccountLifecycleStatus::Active,
            badgeLabel: 'Aktiv',
            badgeClass: 'badge-success-soft',
        );
    }

    public function inactiveBlockMessage(
        ?\DateTimeImmutable $accessEndDate,
        ?\DateTimeImmutable $anonymizedAt,
        \DateTimeImmutable $now,
    ): string {
        if ($anonymizedAt !== null) {
            return 'Dieses Benutzerkonto wurde deaktiviert und anonymisiert.';
        }

        if ($this->isExpiredByAccessEndDate($accessEndDate, $now)) {
            return 'Der Zugang fuer dieses Benutzerkonto ist nach dem festgelegten Austrittsdatum automatisch abgelaufen.';
        }

        return 'Dieses Benutzerkonto ist deaktiviert.';
    }
}
