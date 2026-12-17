<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\AccountLifecycleStatus;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class AccountLifecyclePolicyTest extends TestCase
{
    public function testActiveUserWithoutExitDateIsEffectivelyActive(): void
    {
        $policy = new AccountLifecyclePolicy();
        $now = new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('Europe/Berlin'));

        self::assertTrue($policy->isEffectivelyActive(
            isActive: true,
            deactivatedAt: null,
            accessEndDate: null,
            anonymizedAt: null,
            now: $now,
        ));

        $status = $policy->describeStatus(true, null, null, null, null, $now);
        self::assertSame(AccountLifecycleStatus::Active, $status->status);
        self::assertSame('Aktiv', $status->badgeLabel);
    }

    public function testAccessEndDateRemainsActiveOnLastWorkdayAndBlocksNextDay(): void
    {
        $policy = new AccountLifecyclePolicy();
        $accessEndDate = new \DateTimeImmutable('2026-12-31', new \DateTimeZone('Europe/Berlin'));

        $lastWorkdayMorning = new \DateTimeImmutable('2026-12-31 07:30:00', new \DateTimeZone('Europe/Berlin'));
        $lastWorkdayEvening = new \DateTimeImmutable('2026-12-31 23:59:59', new \DateTimeZone('Europe/Berlin'));
        $nextDayMidnight = new \DateTimeImmutable('2027-01-01 00:00:01', new \DateTimeZone('Europe/Berlin'));

        self::assertTrue($policy->isEffectivelyActive(true, null, $accessEndDate, null, $lastWorkdayMorning));
        self::assertTrue($policy->isEffectivelyActive(true, null, $accessEndDate, null, $lastWorkdayEvening));
        self::assertFalse($policy->needsExitDateFinalization(true, null, $accessEndDate, null, $lastWorkdayEvening));

        $scheduledStatus = $policy->describeStatus(true, null, $accessEndDate, null, null, $lastWorkdayMorning);
        self::assertSame(AccountLifecycleStatus::ScheduledExit, $scheduledStatus->status);
        self::assertSame('Endet am 31.12.2026', $scheduledStatus->badgeLabel);

        // Starting 2027-01-01: immediately locked (read check!) and eligible for cron finalization
        self::assertFalse($policy->isEffectivelyActive(true, null, $accessEndDate, null, $nextDayMidnight));
        self::assertTrue($policy->needsExitDateFinalization(true, null, $accessEndDate, null, $nextDayMidnight));

        $lockedStatus = $policy->describeStatus(
            isActive: true,
            deactivatedAt: null,
            accessEndDate: $accessEndDate,
            scheduledDeletionAt: new \DateTimeImmutable('2036-12-31'),
            anonymizedAt: null,
            now: $nextDayMidnight,
        );
        self::assertSame(AccountLifecycleStatus::Locked, $lockedStatus->status);
        self::assertSame('Gesperrt (Loeschung am 31.12.2036)', $lockedStatus->badgeLabel);
    }

    public function testCalculateScheduledDeletionAtHandlesStandardAndLeapDayDates(): void
    {
        $policy = new AccountLifecyclePolicy();

        $exitDate = new \DateTimeImmutable('2026-12-31');
        self::assertSame('2034-12-31', $policy->calculateScheduledDeletionAt($exitDate, 8)->format('Y-m-d'));
        self::assertSame('2036-12-31', $policy->calculateScheduledDeletionAt($exitDate, 10)->format('Y-m-d'));
        self::assertSame('2036-12-31', $policy->calculateScheduledDeletionAt($exitDate)->format('Y-m-d'));

        // Leap day 2024-02-29 + 10 years -> 2034-02-28 (clamped, never rolls to March 1)
        $leapDay = new \DateTimeImmutable('2024-02-29');
        self::assertSame('2034-02-28', $policy->calculateScheduledDeletionAt($leapDay, 10)->format('Y-m-d'));
        self::assertSame('2032-02-29', $policy->calculateScheduledDeletionAt($leapDay, 8)->format('Y-m-d'));
    }

    public function testCalculateScheduledDeletionAtRejectsOutOfRangeYears(): void
    {
        $policy = new AccountLifecyclePolicy();

        $this->expectException(\InvalidArgumentException::class);
        $policy->calculateScheduledDeletionAt(new \DateTimeImmutable('2026-12-31'), 0);
    }

    public function testAssertValidScheduledDeletionAtRejectsDateBeforeAccessEndDate(): void
    {
        $policy = new AccountLifecyclePolicy();

        $this->expectException(\InvalidArgumentException::class);
        $policy->assertValidScheduledDeletionAt(
            scheduledDeletionAt: new \DateTimeImmutable('2026-12-30'),
            accessEndDate: new \DateTimeImmutable('2026-12-31'),
        );
    }

    public function testDeletionEligibilityRejectsActiveAndSuperAdminAndApprovesExpiredLockedUsers(): void
    {
        $policy = new AccountLifecyclePolicy();
        $scheduledDeletion = new \DateTimeImmutable('2034-12-31');
        $dayBefore = new \DateTimeImmutable('2034-12-30 23:59:59');
        $onDeletionDay = new \DateTimeImmutable('2034-12-31 00:00:01');
        $deactivatedAt = new \DateTimeImmutable('2027-01-01 02:00:00');
        $accessEndDate = new \DateTimeImmutable('2026-12-31');

        // Active user -> NEVER eligible
        self::assertFalse($policy->isDueForRetentionAnonymization(
            role: UserRole::Mitarbeiter,
            isActive: true,
            deactivatedAt: null,
            accessEndDate: null,
            scheduledDeletionAt: $scheduledDeletion,
            anonymizedAt: null,
            now: $onDeletionDay,
        ));

        // SuperAdmin -> NEVER eligible even when deactivated
        self::assertFalse($policy->isDueForRetentionAnonymization(
            role: UserRole::SuperAdmin,
            isActive: false,
            deactivatedAt: $deactivatedAt,
            accessEndDate: $accessEndDate,
            scheduledDeletionAt: $scheduledDeletion,
            anonymizedAt: null,
            now: $onDeletionDay,
        ));

        // Day before scheduled deletion -> not yet due
        self::assertFalse($policy->isDueForRetentionAnonymization(
            role: UserRole::Mitarbeiter,
            isActive: false,
            deactivatedAt: $deactivatedAt,
            accessEndDate: $accessEndDate,
            scheduledDeletionAt: $scheduledDeletion,
            anonymizedAt: null,
            now: $dayBefore,
        ));

        // On scheduled deletion day -> due!
        self::assertTrue($policy->isDueForRetentionAnonymization(
            role: UserRole::Mitarbeiter,
            isActive: false,
            deactivatedAt: $deactivatedAt,
            accessEndDate: $accessEndDate,
            scheduledDeletionAt: $scheduledDeletion,
            anonymizedAt: null,
            now: $onDeletionDay,
        ));

        // Already anonymized -> not due again
        self::assertFalse($policy->isDueForRetentionAnonymization(
            role: UserRole::Mitarbeiter,
            isActive: false,
            deactivatedAt: $deactivatedAt,
            accessEndDate: $accessEndDate,
            scheduledDeletionAt: $scheduledDeletion,
            anonymizedAt: $onDeletionDay,
            now: $onDeletionDay,
        ));

        $anonymizedStatus = $policy->describeStatus(false, $deactivatedAt, $accessEndDate, null, $onDeletionDay, $onDeletionDay);
        self::assertSame(AccountLifecycleStatus::Anonymized, $anonymizedStatus->status);
        self::assertSame('Anonymisiert', $anonymizedStatus->badgeLabel);

        $userId = UserId::fromString('019b1000-0000-7000-8000-000000000123');
        self::assertSame('deleted-019b1000-0000-7000-8000-000000000123@anonymized.invalid', $policy->anonymizedEmailFor($userId));
        self::assertSame('Geloeschtes Konto', $policy->anonymizedDisplayName());
    }
}
