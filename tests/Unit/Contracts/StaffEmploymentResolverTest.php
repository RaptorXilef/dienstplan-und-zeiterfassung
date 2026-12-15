<?php

declare(strict_types=1);

namespace App\Tests\Unit\Contracts;

use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\StaffQualificationAssignmentRecord;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class StaffEmploymentResolverTest extends TestCase
{
    private StaffEmploymentResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new StaffEmploymentResolver();
    }

    public function testMidYearEighteenthBirthdaySwitchesMinorStatusDayExact(): void
    {
        $staff = $this->makeStaff(
            isMinor: false,
            birthDate: '2009-05-12',
            educationStatus: EducationStatus::Auszubildender,
            countsAsQualifiedSpecialist: true,
        );

        $dayBefore = new \DateTimeImmutable('2027-05-11');
        $birthday = new \DateTimeImmutable('2027-05-12');
        $dayAfter = new \DateTimeImmutable('2027-05-13');

        self::assertTrue($this->resolver->isMinorOnDate($staff, $dayBefore));
        self::assertFalse($this->resolver->isQualifiedAdultOnDate($staff, $dayBefore));

        self::assertFalse($this->resolver->isMinorOnDate($staff, $birthday));
        self::assertTrue($this->resolver->isQualifiedAdultOnDate($staff, $birthday));

        self::assertFalse($this->resolver->isMinorOnDate($staff, $dayAfter));
        self::assertTrue($this->resolver->isQualifiedAdultOnDate($staff, $dayAfter));
    }

    public function testLegacyIsMinorFallbackWhenBirthDateIsNull(): void
    {
        $minor = $this->makeStaff(isMinor: true, birthDate: null);
        $adult = $this->makeStaff(isMinor: false, birthDate: null);
        $date = new \DateTimeImmutable('2027-03-10');

        self::assertTrue($this->resolver->isMinorOnDate($minor, $date));
        self::assertFalse($this->resolver->isMinorOnDate($adult, $date));
    }

    public function testContractPhasesResolveAprilVsMayHoursAutomatically(): void
    {
        $staff = $this->makeStaff(
            weeklyHours: 39.0,
            weeklyWorkDays: 5,
            contractPhases: [
                new ContractPhaseRecord('2027-01-01', '2027-04-30', 35.0, 5),
                new ContractPhaseRecord('2027-05-01', '2027-12-31', 30.0, 5),
            ],
        );

        $aprilContract = $this->resolver->resolveContractForDate($staff, new \DateTimeImmutable('2027-04-15'));
        $mayContract = $this->resolver->resolveContractForDate($staff, new \DateTimeImmutable('2027-05-03'));

        self::assertTrue($aprilContract->fromPhase);
        self::assertSame(35.0, $aprilContract->weeklyHours);
        self::assertSame(5, $aprilContract->weeklyWorkDays);

        self::assertTrue($mayContract->fromPhase);
        self::assertSame(30.0, $mayContract->weeklyHours);
        self::assertSame(5, $mayContract->weeklyWorkDays);
    }

    public function testMidWeekPhaseChangeCalculatesExactAverageWeeklyHours(): void
    {
        $staff = $this->makeStaff(
            weeklyHours: 39.0,
            weeklyWorkDays: 5,
            contractPhases: [
                new ContractPhaseRecord('2027-01-01', '2027-04-30', 35.0, 5), // Fri 2027-04-30
                new ContractPhaseRecord('2027-05-01', '2027-12-31', 30.0, 5),
            ],
        );

        // Monday 2027-04-26..2027-04-30 -> all 5 days 35h
        $weekApril = $this->resolver->resolveWeeklyTargetForWeek($staff, new \DateTimeImmutable('2027-04-26'));
        self::assertSame(35.0, $weekApril->averageWeeklyHours);
        self::assertFalse($weekApril->hasPhaseChangeInWeek);

        // Monday 2027-05-03..2027-05-07 -> all 5 days 30h
        $weekMay = $this->resolver->resolveWeeklyTargetForWeek($staff, new \DateTimeImmutable('2027-05-03'));
        self::assertSame(30.0, $weekMay->averageWeeklyHours);

        // Custom mid-week transition on Wednesday 2027-06-02 (Mon-Tue 35h, Wed-Fri 30h -> avg 32.0h)
        $midWeekStaff = $this->makeStaff(
            contractPhases: [
                new ContractPhaseRecord('2027-01-01', '2027-06-01', 35.0, 5),
                new ContractPhaseRecord('2027-06-02', '2027-12-31', 30.0, 5),
            ],
        );
        $midWeek = $this->resolver->resolveWeeklyTargetForWeek($midWeekStaff, new \DateTimeImmutable('2027-05-31'));
        self::assertTrue($midWeek->hasPhaseChangeInWeek);
        self::assertSame(32.0, $midWeek->averageWeeklyHours);
    }

    public function testEntryExitAndInactivePeriodsAndMasking(): void
    {
        $staff = $this->makeStaff(
            entryDate: '2027-03-01',
            exitDate: '2027-11-30',
            inactivePeriods: [
                new InactivePeriodRecord(InactivePeriodType::Mutterschutz, '2027-06-01', '2027-07-31'),
                new InactivePeriodRecord(InactivePeriodType::Elternzeit, '2027-08-01', '2027-09-30'),
            ],
        );

        self::assertFalse($this->resolver->isEmployedAndActiveOnDate($staff, new \DateTimeImmutable('2027-02-28')));
        self::assertSame('Vor Eintritt', $this->resolver->inactiveReasonOnDate($staff, new \DateTimeImmutable('2027-02-28')));

        self::assertTrue($this->resolver->isEmployedAndActiveOnDate($staff, new \DateTimeImmutable('2027-03-01')));
        self::assertNull($this->resolver->inactiveReasonOnDate($staff, new \DateTimeImmutable('2027-03-01')));

        self::assertFalse($this->resolver->isEmployedAndActiveOnDate($staff, new \DateTimeImmutable('2027-06-15')));
        self::assertSame('Mutterschutz', $this->resolver->inactiveReasonOnDate($staff, new \DateTimeImmutable('2027-06-15'), false));
        self::assertSame('Ruhend', $this->resolver->inactiveReasonOnDate($staff, new \DateTimeImmutable('2027-06-15'), true));

        self::assertSame('Elternzeit', $this->resolver->inactiveReasonOnDate($staff, new \DateTimeImmutable('2027-08-15'), false));
        self::assertSame('Ruhend', $this->resolver->inactiveReasonOnDate($staff, new \DateTimeImmutable('2027-08-15'), true));

        self::assertFalse($this->resolver->isEmployedAndActiveOnDate($staff, new \DateTimeImmutable('2027-12-01')));
        self::assertSame('Nach Austritt', $this->resolver->inactiveReasonOnDate($staff, new \DateTimeImmutable('2027-12-01')));
    }

    public function testSpecialistOverrideAndExternalWorkDayMatching(): void
    {
        $fsj = $this->makeStaff(
            educationStatus: EducationStatus::FsjBfd,
            countsAsQualifiedSpecialist: false,
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::Fixed,
                kind: NonFacilityDayKind::ExternalWorkDay,
                label: 'IT-Tag',
                externalWorkHours: 8.0,
                fixedWeekdays: [3],
                daysPerWeek: 1,
            ),
        );

        self::assertFalse($this->resolver->isQualifiedAdultOnDate($fsj, new \DateTimeImmutable('2027-04-05')));
        self::assertTrue($this->resolver->matchesExternalWorkDay($fsj, 'IT-Tag'));
        self::assertTrue($this->resolver->matchesExternalWorkDay($fsj, '  it-tag '));
        self::assertFalse($this->resolver->matchesExternalWorkDay($fsj, 'Urlaub'));

        // Explicit override to true for an adult Erzieherhelfer (state-specific rule)
        $overrideStaff = $this->makeStaff(
            educationStatus: EducationStatus::Erzieherhelfer,
            countsAsQualifiedSpecialist: true,
        );
        self::assertTrue($this->resolver->isQualifiedAdultOnDate($overrideStaff, new \DateTimeImmutable('2027-04-05')));
    }

    public function testOverlappingContractPhasesRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ueberschneiden');

        $this->makeStaff(contractPhases: [
            new ContractPhaseRecord('2027-01-01', '2027-05-15', 35.0, 5),
            new ContractPhaseRecord('2027-05-01', '2027-12-31', 30.0, 5),
        ]);
    }

    public function testCustomFixedAndFlexiblePoolSumValidation(): void
    {
        $validFixed = new ContractPhaseRecord(
            validFrom: '2027-01-01',
            validTo: '2027-12-31',
            weeklyHours: 32.0,
            weeklyWorkDays: 5,
            distributionMode: DailyDistributionMode::CustomFixed,
            fixedWeekdayHours: [1 => 6.0, 2 => 6.0, 3 => 6.0, 4 => 6.0, 5 => 8.0],
        );
        self::assertSame(8.0, $validFixed->fixedWeekdayHours[5]);

        $this->expectException(\InvalidArgumentException::class);
        new ContractPhaseRecord(
            validFrom: '2027-01-01',
            validTo: '2027-12-31',
            weeklyHours: 32.0,
            weeklyWorkDays: 5,
            distributionMode: DailyDistributionMode::CustomFlexiblePool,
            flexibleDailyHourPool: [6.0, 6.0, 6.0, 6.0, 6.0], // 30h != 32h
        );
    }

    public function testMultiQualificationSpecialistResolutionAndLegacyFallback(): void
    {
        // 1. Betriebsrat (false) + Facherzieher / Integration (true) + Facherzieher / Sprache (true) -> qualified specialist
        $multiQualified = $this->makeStaff(
            countsAsQualifiedSpecialist: null,
            qualifications: [
                new StaffQualificationAssignmentRecord('betriebsrat', 'Betriebsrat', null, false),
                StaffQualificationAssignmentRecord::fromEducationStatus(EducationStatus::Facherzieher, 'Integration'),
                StaffQualificationAssignmentRecord::fromEducationStatus(EducationStatus::Facherzieher, 'Sprache'),
            ],
        );

        self::assertTrue($this->resolver->effectiveCountsAsQualifiedSpecialist($multiQualified));
        self::assertTrue($this->resolver->isQualifiedAdultOnDate($multiQualified, new \DateTimeImmutable('2027-04-05')));
        $effectiveMulti = $this->resolver->effectiveQualifications($multiQualified);
        self::assertCount(3, $effectiveMulti);
        self::assertSame('Betriebsrat', $effectiveMulti[0]->formattedLabel());
        self::assertSame('Facherzieher (Integration)', $effectiveMulti[1]->formattedLabel());
        self::assertSame('Facherzieher (Sprache)', $effectiveMulti[2]->formattedLabel());

        // 2. Betriebsrat (false) alone -> NOT qualified specialist unless explicitly overridden
        $onlyBetriebsrat = $this->makeStaff(
            countsAsQualifiedSpecialist: null,
            qualifications: [
                new StaffQualificationAssignmentRecord('betriebsrat', 'Betriebsrat', null, false),
            ],
        );
        self::assertFalse($this->resolver->effectiveCountsAsQualifiedSpecialist($onlyBetriebsrat));

        $overriddenBetriebsrat = $this->makeStaff(
            countsAsQualifiedSpecialist: true,
            qualifications: [
                new StaffQualificationAssignmentRecord('betriebsrat', 'Betriebsrat', null, false),
            ],
        );
        self::assertTrue($this->resolver->effectiveCountsAsQualifiedSpecialist($overriddenBetriebsrat));

        // 3. Legacy record without qualifications list synthesizes 1-element list from educationStatus/specialization
        $legacy = $this->makeStaff(
            educationStatus: EducationStatus::Facherzieher,
            educationSpecialization: 'Integration',
            countsAsQualifiedSpecialist: null,
            qualifications: [],
        );
        $effectiveLegacy = $this->resolver->effectiveQualifications($legacy);
        self::assertCount(1, $effectiveLegacy);
        self::assertSame('facherzieher', $effectiveLegacy[0]->code);
        self::assertSame('Facherzieher (Integration)', $effectiveLegacy[0]->formattedLabel());
        self::assertTrue($this->resolver->effectiveCountsAsQualifiedSpecialist($legacy));
    }

    /**
     * @param list<ContractPhaseRecord>                $contractPhases
     * @param list<InactivePeriodRecord>               $inactivePeriods
     * @param list<StaffQualificationAssignmentRecord> $qualifications
     */
    private function makeStaff(
        bool $isMinor = false,
        float $weeklyHours = 39.0,
        int $weeklyWorkDays = 5,
        ?string $birthDate = null,
        ?EducationStatus $educationStatus = null,
        ?string $educationSpecialization = null,
        ?bool $countsAsQualifiedSpecialist = null,
        ?string $entryDate = null,
        ?string $exitDate = null,
        array $contractPhases = [],
        ?NonFacilityDayRuleRecord $nonFacilityDayRule = null,
        array $inactivePeriods = [],
        array $qualifications = [],
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000000101'),
            displayName: 'Test Person',
            personnelNumber: null,
            areaId: null,
            isMinor: $isMinor,
            weeklyWorkDays: $weeklyWorkDays,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            birthDate: $birthDate,
            educationStatus: $educationStatus,
            educationSpecialization: $educationSpecialization,
            countsAsQualifiedSpecialist: $countsAsQualifiedSpecialist,
            entryDate: $entryDate,
            exitDate: $exitDate,
            contractPhases: $contractPhases,
            nonFacilityDayRule: $nonFacilityDayRule,
            inactivePeriods: $inactivePeriods,
            qualifications: $qualifications,
        );
    }
}
