<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalValidationInput;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalValidator;
use PHPUnit\Framework\TestCase;

final class ShiftChangeProposalValidatorTest extends TestCase
{
    private ShiftChangeProposalValidator $validator;
    private StaffId $ma1;
    private StaffId $ma2;

    protected function setUp(): void
    {
        $this->validator = new ShiftChangeProposalValidator();
        $this->ma1 = StaffId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $this->ma2 = StaffId::fromString('0195b6a0-0000-7000-8000-000000000002');
    }

    public function testValidatesDifferentContractHoursShiftSwap(): void
    {
        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::ShiftSwap,
            workDate: new \DateTimeImmutable('2026-02-02', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma1,
            partnerStaffId: $this->ma2,
            initiatorBlock1: new TimeRange(new TimeOfDay(7, 30), new TimeOfDay(16, 0)),
            partnerBlock1: new TimeRange(new TimeOfDay(11, 30), new TimeOfDay(17, 30)),
        ));

        $this->addToAssertionCount(1);
    }

    public function testRejectsSwapWithSameEmployee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('zwei unterschiedliche Mitarbeitende');

        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::ShiftSwap,
            workDate: new \DateTimeImmutable('2026-02-02', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma1,
            partnerStaffId: $this->ma1,
            initiatorBlock1: new TimeRange(new TimeOfDay(7, 30), new TimeOfDay(16, 0)),
            partnerBlock1: new TimeRange(new TimeOfDay(11, 30), new TimeOfDay(17, 30)),
        ));
    }

    public function testRejectsSwapMissingPartnerTimes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Tauschpartner');

        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::ShiftSwap,
            workDate: new \DateTimeImmutable('2026-02-02', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma1,
            partnerStaffId: $this->ma2,
            initiatorBlock1: new TimeRange(new TimeOfDay(7, 30), new TimeOfDay(16, 0)),
            partnerBlock1: null,
        ));
    }

    public function testRejectsWeekendWorkDate(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Werktag');

        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::ShiftExtension,
            workDate: new \DateTimeImmutable('2026-02-07', new \DateTimeZone('UTC')), // Saturday
            initiatorStaffId: $this->ma1,
            partnerStaffId: null,
            initiatorBlock1: new TimeRange(new TimeOfDay(7, 30), new TimeOfDay(16, 0)),
        ));
    }

    public function testRejectsOverlappingBlock2(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Block 2');

        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::ShiftExtension,
            workDate: new \DateTimeImmutable('2026-02-02', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma1,
            partnerStaffId: null,
            initiatorBlock1: new TimeRange(new TimeOfDay(7, 30), new TimeOfDay(12, 0)),
            initiatorBlock2: new TimeRange(new TimeOfDay(11, 30), new TimeOfDay(15, 0)),
        ));
    }

    public function testValidatesSickCoverageForSickColleague(): void
    {
        foreach (['Krank', 'K', 'Krank mit Attest', 'KA', 'Kindkrank', 'KK', 'Karenztag', 'KO'] as $sickCode) {
            $this->validator->validate(new ShiftChangeProposalValidationInput(
                type: ShiftChangeProposalType::SickCoverage,
                workDate: new \DateTimeImmutable('2026-02-03', new \DateTimeZone('UTC')),
                initiatorStaffId: $this->ma2,
                partnerStaffId: $this->ma1,
                initiatorBlock1: new TimeRange(new TimeOfDay(9, 0), new TimeOfDay(17, 30)),
                partnerExistingDayNote: $sickCode,
                submittedByPlannerOrManager: false,
            ));
        }

        $this->addToAssertionCount(8);
    }

    public function testValidatesEmployeeCoverageForAnyColleagueAbsenceWithoutSickOracle(): void
    {
        foreach (['Urlaub', 'U', 'AZV', 'RT', 'Frei', 'Fortbildung'] as $absenceCode) {
            $this->validator->validate(new ShiftChangeProposalValidationInput(
                type: ShiftChangeProposalType::SickCoverage,
                workDate: new \DateTimeImmutable('2026-02-03', new \DateTimeZone('UTC')),
                initiatorStaffId: $this->ma2,
                partnerStaffId: $this->ma1,
                initiatorBlock1: new TimeRange(new TimeOfDay(9, 0), new TimeOfDay(17, 30)),
                partnerExistingDayNote: $absenceCode,
                submittedByPlannerOrManager: false,
            ));
        }

        $this->addToAssertionCount(6);
    }

    public function testRejectsEmployeeSickCoverageWhenColleagueHasNoAbsenceWithoutConfirmingSickness(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kein Abwesenheitseintrag');

        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::SickCoverage,
            workDate: new \DateTimeImmutable('2026-02-03', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma2,
            partnerStaffId: $this->ma1,
            initiatorBlock1: new TimeRange(new TimeOfDay(9, 0), new TimeOfDay(17, 30)),
            partnerExistingDayNote: 'Team-Meeting',
            submittedByPlannerOrManager: false,
        ));
    }

    public function testAllowsPlannerToSubmitSickCoverageAndShiftExtension(): void
    {
        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::SickCoverage,
            workDate: new \DateTimeImmutable('2026-02-03', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma2,
            partnerStaffId: $this->ma1,
            initiatorBlock1: new TimeRange(new TimeOfDay(9, 0), new TimeOfDay(17, 30)),
            partnerExistingDayNote: null,
            submittedByPlannerOrManager: true,
        ));

        $this->validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::ShiftExtension,
            workDate: new \DateTimeImmutable('2026-02-03', new \DateTimeZone('UTC')),
            initiatorStaffId: $this->ma2,
            partnerStaffId: $this->ma1,
            initiatorBlock1: new TimeRange(new TimeOfDay(7, 30), new TimeOfDay(16, 0)),
        ));

        $this->addToAssertionCount(2);
    }
}
