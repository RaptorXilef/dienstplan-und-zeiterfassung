<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking\Domain;

use App\Contracts\Workspace\OvertimeCreditRecord;
use App\TimeTracking\Domain\OvertimeCreditPolicy;
use App\TimeTracking\Domain\OvertimeCreditReasonPresets;
use App\TimeTracking\Domain\OvertimeCreditValidationException;
use PHPUnit\Framework\TestCase;

final class OvertimeCreditPolicyTest extends TestCase
{
    private OvertimeCreditPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new OvertimeCreditPolicy();
    }

    public function testStandardPresetWorksWithSingleClickWithoutExtraNote(): void
    {
        $grantedAt = new \DateTimeImmutable('2026-06-16 14:30:00', new \DateTimeZone('Europe/Berlin'));
        $record = $this->policy->createGrant(
            id: '019b9000-0000-7000-8000-000000000001',
            facilityId: '019b9000-0000-7000-8000-000000000010',
            staffId: '019b9000-0000-7000-8000-000000000020',
            creditDateIso: '2026-06-16',
            minutes: 90,
            reasonPreset: 'MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)',
            customReasonNote: '',
            grantedByUserId: '019b9000-0000-7000-8000-000000000030',
            grantedByName: 'Leitung Kita',
            grantedAt: $grantedAt,
        );

        self::assertTrue($record->isActive());
        self::assertSame(90, $record->minutes);
        self::assertSame(90, $record->effectiveMinutes());
        self::assertSame('MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)', $record->reasonPreset);
        self::assertSame('MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)', $record->reason);
        self::assertSame('UTC', $record->grantedAt->getTimezone()->getName());
        self::assertSame(2026, $record->isoYear());
        self::assertSame(25, $record->isoWeek());
        self::assertSame('+01:30', $record->formattedSignedDuration());
    }

    public function testSonstigesWithoutCustomReasonIsRejected(): void
    {
        $this->expectException(OvertimeCreditValidationException::class);
        $this->expectExceptionMessage('Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich');

        $this->policy->createGrant(
            id: '019b9000-0000-7000-8000-000000000002',
            facilityId: '019b9000-0000-7000-8000-000000000010',
            staffId: '019b9000-0000-7000-8000-000000000020',
            creditDateIso: '2026-06-16',
            minutes: 45,
            reasonPreset: OvertimeCreditReasonPresets::PRESET_OTHER,
            customReasonNote: '',
            grantedByUserId: '019b9000-0000-7000-8000-000000000030',
            grantedByName: 'Leitung Kita',
            grantedAt: new \DateTimeImmutable('2026-06-16 12:00:00', new \DateTimeZone('UTC')),
        );
    }

    public function testSonstigesWithShortCustomReasonIsRejected(): void
    {
        $this->expectException(OvertimeCreditValidationException::class);
        $this->expectExceptionMessage('mind. 3 Zeichen');

        $this->policy->createGrant(
            id: '019b9000-0000-7000-8000-000000000003',
            facilityId: '019b9000-0000-7000-8000-000000000010',
            staffId: '019b9000-0000-7000-8000-000000000020',
            creditDateIso: '2026-06-16',
            minutes: 45,
            reasonPreset: OvertimeCreditReasonPresets::PRESET_OTHER,
            customReasonNote: 'ab',
            grantedByUserId: '019b9000-0000-7000-8000-000000000030',
            grantedByName: 'Leitung Kita',
            grantedAt: new \DateTimeImmutable('2026-06-16 12:00:00', new \DateTimeZone('UTC')),
        );
    }

    public function testSonstigesWithValidCustomExplanationPasses(): void
    {
        $record = $this->policy->createGrant(
            id: '019b9000-0000-7000-8000-000000000004',
            facilityId: '019b9000-0000-7000-8000-000000000010',
            staffId: '019b9000-0000-7000-8000-000000000020',
            creditDateIso: '2026-06-16',
            minutes: 45,
            reasonPreset: OvertimeCreditReasonPresets::PRESET_OTHER,
            customReasonNote: 'Elternbrief und Entwicklungsbericht zu Hause fertiggestellt',
            grantedByUserId: '019b9000-0000-7000-8000-000000000030',
            grantedByName: 'Leitung Kita',
            grantedAt: new \DateTimeImmutable('2026-06-16 12:00:00', new \DateTimeZone('UTC')),
        );

        self::assertSame(OvertimeCreditReasonPresets::PRESET_OTHER, $record->reasonPreset);
        self::assertSame('Elternbrief und Entwicklungsbericht zu Hause fertiggestellt', $record->reason);
    }

    public function testRejectsZeroOrNegativeMinutesAndMinutesAbove24Hours(): void
    {
        self::assertSame(1, $this->policy->calculateMinutesFromHoursAndMinutes(0, 1));
        self::assertSame(90, $this->policy->calculateMinutesFromHoursAndMinutes(1, 30));
        self::assertSame(1440, $this->policy->calculateMinutesFromHoursAndMinutes(24, 0));

        try {
            $this->policy->calculateMinutesFromHoursAndMinutes(0, 0);
            self::fail('Expected 00:00 to be rejected.');
        } catch (OvertimeCreditValidationException $exception) {
            self::assertStringContainsString('groesser als 00:00', $exception->getMessage());
        }

        try {
            $this->policy->assertValidMinutes(-15);
            self::fail('Expected negative minutes to be rejected.');
        } catch (OvertimeCreditValidationException $exception) {
            self::assertStringContainsString('groesser als 00:00', $exception->getMessage());
        }

        try {
            $this->policy->calculateMinutesFromHoursAndMinutes(24, 1);
            self::fail('Expected > 1440 minutes to be rejected.');
        } catch (OvertimeCreditValidationException $exception) {
            self::assertStringContainsString('maximal 24:00 h', $exception->getMessage());
        }
    }

    public function testRevocationRequiresMandatoryReasonAndRejectsDoubleRevocation(): void
    {
        $utc = new \DateTimeZone('UTC');
        $active = new OvertimeCreditRecord(
            id: '019b9000-0000-7000-8000-000000000005',
            facilityId: '019b9000-0000-7000-8000-000000000010',
            staffId: '019b9000-0000-7000-8000-000000000020',
            creditDate: '2026-06-16',
            minutes: 90,
            reasonPreset: 'Vorbereitung / Dokumentation zu Hause',
            reason: 'Vorbereitung / Dokumentation zu Hause',
            grantedByUserId: '019b9000-0000-7000-8000-000000000030',
            grantedByName: 'Leitung Kita',
            grantedAt: new \DateTimeImmutable('2026-06-16 10:00:00', $utc),
        );

        try {
            $this->policy->revoke(
                record: $active,
                revokedByUserId: '019b9000-0000-7000-8000-000000000030',
                revokedByName: 'Leitung Kita',
                revokedAt: new \DateTimeImmutable('2026-06-16 11:00:00', $utc),
                revocationReason: 'no',
            );
            self::fail('Expected short revocation reason to be rejected.');
        } catch (OvertimeCreditValidationException $exception) {
            self::assertStringContainsString('mindestens 3 Zeichen', $exception->getMessage());
        }

        $revoked = $this->policy->revoke(
            record: $active,
            revokedByUserId: '019b9000-0000-7000-8000-000000000030',
            revokedByName: 'Leitung Kita',
            revokedAt: new \DateTimeImmutable('2026-06-16 13:00:00', new \DateTimeZone('Europe/Berlin')),
            revocationReason: 'Doppelt gebucht nach Ruecksprache',
        );

        self::assertFalse($revoked->isActive());
        self::assertSame(0, $revoked->effectiveMinutes());
        self::assertSame(90, $revoked->minutes);
        self::assertSame('Doppelt gebucht nach Ruecksprache', $revoked->revocationReason);
        self::assertSame('UTC', $revoked->revokedAt?->getTimezone()->getName());

        $this->expectException(OvertimeCreditValidationException::class);
        $this->expectExceptionMessage('bereits storniert');

        $this->policy->revoke(
            record: $revoked,
            revokedByUserId: '019b9000-0000-7000-8000-000000000030',
            revokedByName: 'Leitung Kita',
            revokedAt: new \DateTimeImmutable('2026-06-16 14:00:00', $utc),
            revocationReason: 'Erneuter Versuch',
        );
    }
}
