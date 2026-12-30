<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Application\View\EmployeeWeekView;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;
use PHPUnit\Framework\TestCase;

final class WeekScheduleCalculatorServiceTest extends TestCase
{
    private WeekScheduleCalculatorService $calculator;

    protected function setUp(): void
    {
        $this->calculator = new WeekScheduleCalculatorService();
    }

    public function testRemainingPlannableHoursUnderExactOverAndHiddenForMitarbeiter(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $staffUnderId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $staffExactId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000102');
        $staffOverId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000103');

        $facility = $this->makeFacility($facilityId, 2027);
        $areas = [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe A', 0)];

        $staffUnder = $this->makeStaff($staffUnderId, 'Under MA', $areaId, weeklyHours: 30.0, additionalLeaveDays: 5.0, sortOrder: 0);
        $staffExact = $this->makeStaff($staffExactId, 'Exact MA', $areaId, weeklyHours: 30.0, sortOrder: 1);
        $staffOver = $this->makeStaff($staffOverId, 'Over MA', $areaId, weeklyHours: 30.0, sortOrder: 2);

        // 4 days x 6h = 24h -> +6:00 open
        $underRow = new EmployeeWeekRecord($staffUnderId, [
            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)),
            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 14, 0)),
            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 14, 0)),
        ]);

        // 5 days x 6h = 30h -> 0:00 exact
        $exactRow = new EmployeeWeekRecord($staffExactId, [
            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)),
            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 14, 0)),
            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 14, 0)),
            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 14, 0)),
        ]);

        // 4 days x 6h + Fri 08:00-16:00 (8h gross -> 30m break = 7:30 net) => 31:30 net -> -1:30 over-planned
        $overRow = new EmployeeWeekRecord($staffOverId, [
            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)),
            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 14, 0)),
            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 14, 0)),
            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 0)),
        ]);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: [$staffUnder, $staffExact, $staffOver],
            weeks: [
                new WeekScheduleRecord(10, [], [$underRow, $exactRow, $overRow]),
            ],
        );

        $leitungView = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2027, 10),
            actor: $this->makeActor(UserRole::Leitung, $facilityId),
            selectedAreaId: null,
            requestedDetailLevel: 6,
            isDirty: false,
        );

        self::assertSame(360, $leitungView->rows[0]->remainingPlannableMinutes);
        self::assertSame('Noch +6:00 h offen', $leitungView->rows[0]->remainingPlannableLabel);
        self::assertSame('under', $leitungView->rows[0]->remainingPlannableStatus);
        // Additional leave days (5.0) included in total remaining leave (30 + 5 = 35.0)
        self::assertSame(35.0, $leitungView->rows[0]->remainingLeaveDays);
        self::assertSame(5.0, $leitungView->rows[0]->additionalLeaveDays);

        self::assertSame(0, $leitungView->rows[1]->remainingPlannableMinutes);
        self::assertSame('Soll erreicht', $leitungView->rows[1]->remainingPlannableLabel);
        self::assertSame('exact', $leitungView->rows[1]->remainingPlannableStatus);

        self::assertSame(-90, $leitungView->rows[2]->remainingPlannableMinutes);
        self::assertSame('-1:30 h ueberplant', $leitungView->rows[2]->remainingPlannableLabel);
        self::assertSame('over', $leitungView->rows[2]->remainingPlannableStatus);

        // ROLE_MITARBEITER viewing other staff does NOT receive remainingPlannableMinutes or additionalLeaveDays
        $mitarbeiterView = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2027, 10),
            actor: $this->makeActor(UserRole::Mitarbeiter, $facilityId, $staffExactId),
            selectedAreaId: null,
            requestedDetailLevel: 1,
            isDirty: false,
        );

        self::assertNull($mitarbeiterView->rows[0]->remainingPlannableMinutes);
        self::assertNull($mitarbeiterView->rows[0]->remainingPlannableLabel);
        self::assertNull($mitarbeiterView->rows[0]->additionalLeaveDays);
    }

    public function testExternalWorkDayItTagCountsAsPaidWorkingTimeAndMidYear18thBirthdaySwitchesBreakRules(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $itStaffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000201');
        $azubiId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000202');

        $facility = $this->makeFacility($facilityId, 2027);
        $areas = [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe A', 0)];

        $itStaff = $this->makeStaff(
            id: $itStaffId,
            name: 'IT Fachkraft',
            areaId: $areaId,
            weeklyHours: 40.0,
            sortOrder: 0,
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::Fixed,
                kind: NonFacilityDayKind::ExternalWorkDay,
                label: 'IT-Tag',
                externalWorkHours: 8.0,
                fixedWeekdays: [3],
                daysPerWeek: 1,
            ),
        );

        // Azubi turns 18 on Wednesday 2027-05-12 (KW 19 of 2027: Mon 2027-05-10 .. Fri 2027-05-14)
        $azubi = $this->makeStaff(
            id: $azubiId,
            name: 'Azubi Geburtstag',
            areaId: $areaId,
            weeklyHours: 30.0,
            sortOrder: 1,
            birthDate: '2009-05-12',
            contractPhases: [
                new ContractPhaseRecord('2027-01-01', '2027-04-30', 35.0, 5),
                new ContractPhaseRecord('2027-05-01', '2027-12-31', 30.0, 5),
            ],
            inactivePeriods: [
                new InactivePeriodRecord(InactivePeriodType::Mutterschutz, '2027-06-01', '2027-06-30'),
            ],
        );

        // IT-Tag on Wed (8h net, 0m break) + 4 facility days 08:00-16:30 (8h net each after 30m break) = 40h exact!
        $itRow = new EmployeeWeekRecord($itStaffId, [
            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
            3 => new DayEntryRecord(3, dayNote: 'IT-Tag'),
            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
        ]);

        // Azubi works 5h30 (08:00-13:30) on Tue (age 17 -> JArbSchG: >4h30 => 30m break!) and Wed (age 18 -> ArbZG: <=6h => 0m break!)
        $azubiRow = new EmployeeWeekRecord($azubiId, [
            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 13, 30)),
            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 13, 30)),
        ]);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: [$itStaff, $azubi],
            weeks: [
                new WeekScheduleRecord(19, [], [$itRow, $azubiRow]),
            ],
        );

        $view = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2027, 19),
            actor: $this->makeActor(UserRole::Leitung, $facilityId),
            selectedAreaId: null,
            requestedDetailLevel: 6,
            isDirty: false,
        );

        // IT Staff meets exact 40h target via 4 facility days + 1 IT-Tag
        $itView = $view->rows[0];
        self::assertSame(2400, $itView->weeklyActualMinutes);
        self::assertSame(2400, $itView->weeklyTargetMinutes);
        self::assertSame(0, $itView->remainingPlannableMinutes);
        self::assertSame('exact', $itView->remainingPlannableStatus);
        self::assertTrue($itView->days[3]->isExternalWorkDay);
        self::assertSame(480, $itView->days[3]->netMinutes);
        self::assertSame(0, $itView->days[3]->totalBreakMinutes);

        // Azubi in May gets 30h contract phase, 30m break on Tue (minor), 0m break on Wed (18th birthday!)
        $azubiView = $view->rows[1];
        self::assertSame(30.0, $azubiView->contractWeeklyHours);
        self::assertSame(30, $azubiView->days[2]->automaticBreakMinutes);
        self::assertSame(0, $azubiView->days[3]->automaticBreakMinutes);

        // In June (KW 24: 2027-06-14..18) Mutterschutz -> Leitung sees "Mutterschutz", Planer sees "Ruhend", target = 0!
        $juneLeitung = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2027, 24),
            actor: $this->makeActor(UserRole::Leitung, $facilityId),
            selectedAreaId: null,
            requestedDetailLevel: 6,
            isDirty: false,
        );
        self::assertTrue($juneLeitung->rows[1]->isWholeWeekInactive);
        self::assertSame(0, $juneLeitung->rows[1]->weeklyTargetMinutes);
        self::assertSame('Mutterschutz', $juneLeitung->rows[1]->days[1]->inactiveReason);

        $junePlaner = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2027, 24),
            actor: $this->makeActor(UserRole::Planer, $facilityId),
            selectedAreaId: null,
            requestedDetailLevel: 3,
            isDirty: false,
        );
        self::assertSame('Ruhend', $junePlaner->rows[1]->days[1]->inactiveReason);
    }

    public function testEmploymentIntervalHidesWeeksStrictlyOutsideEntryAndExitDates(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000021');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000121');
        $facility = $this->makeFacility($facilityId, 2026);
        $areas = [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe A', 0)];

        $entryStaff = $this->makeStaff(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000001121'),
            name: 'Eintritt KW53',
            areaId: $areaId,
            entryDate: '2026-12-29',
        );
        $exitStaff = $this->makeStaff(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000001122'),
            name: 'Austritt KW53',
            areaId: $areaId,
            entryDate: '2026-01-01',
            exitDate: '2026-12-30',
        );
        $elternzeitStaff = $this->makeStaff(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000001123'),
            name: 'Elternzeit Aktiv',
            areaId: $areaId,
            entryDate: '2025-01-01',
            inactivePeriods: [
                new InactivePeriodRecord(InactivePeriodType::Elternzeit, '2026-01-01', '2026-12-31'),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: [$entryStaff, $exitStaff, $elternzeitStaff],
            weeks: [],
        );
        $actor = $this->makeActor(UserRole::Leitung, $facilityId);

        $kw10 = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2026, 10),
            actor: $actor,
            selectedAreaId: null,
            requestedDetailLevel: 3,
            isDirty: false,
        );
        $kw10Names = array_map(static fn (EmployeeWeekView $row): string => $row->displayName, $kw10->rows);
        self::assertNotContains('Eintritt KW53', $kw10Names);
        self::assertContains('Austritt KW53', $kw10Names);
        self::assertContains('Elternzeit Aktiv', $kw10Names);

        $kw53 = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2026, 53),
            actor: $actor,
            selectedAreaId: null,
            requestedDetailLevel: 3,
            isDirty: false,
        );
        $kw53ByName = [];
        foreach ($kw53->rows as $row) {
            $kw53ByName[$row->displayName] = $row;
        }
        self::assertArrayHasKey('Eintritt KW53', $kw53ByName);
        self::assertTrue($kw53ByName['Eintritt KW53']->days[1]->isInactiveDay);
        self::assertSame('Vor Eintritt', $kw53ByName['Eintritt KW53']->days[1]->inactiveReason);
        self::assertFalse($kw53ByName['Eintritt KW53']->days[2]->isInactiveDay);

        self::assertArrayHasKey('Austritt KW53', $kw53ByName);
        self::assertFalse($kw53ByName['Austritt KW53']->days[3]->isInactiveDay);
        self::assertTrue($kw53ByName['Austritt KW53']->days[4]->isInactiveDay);
        self::assertSame('Nach Austritt', $kw53ByName['Austritt KW53']->days[4]->inactiveReason);

        $kw01NextYear = $this->calculator->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2027, 1),
            actor: $actor,
            selectedAreaId: null,
            requestedDetailLevel: 3,
            isDirty: false,
        );
        $kw01Names = array_map(static fn (EmployeeWeekView $row): string => $row->displayName, $kw01NextYear->rows);
        self::assertContains('Eintritt KW53', $kw01Names);
        self::assertNotContains('Austritt KW53', $kw01Names);
    }

    private function makeFacility(FacilityId $id, int $planningYear): FacilitySummary
    {
        return new FacilitySummary(
            id: $id,
            carrierId: null,
            name: 'Kita Test',
            type: FacilityType::Kita,
            planningYear: $planningYear,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            defaultViewDetailLevel: 3,
            keywordColorGroups: [],
        );
    }

    /**
     * @param list<ContractPhaseRecord>  $contractPhases
     * @param list<InactivePeriodRecord> $inactivePeriods
     */
    private function makeStaff(
        StaffId $id,
        string $name,
        AreaId $areaId,
        float $weeklyHours = 30.0,
        ?string $birthDate = null,
        float $additionalLeaveDays = 0.0,
        array $contractPhases = [],
        ?NonFacilityDayRuleRecord $nonFacilityDayRule = null,
        array $inactivePeriods = [],
        int $sortOrder = 0,
        ?string $entryDate = null,
        ?string $exitDate = null,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
            entryDate: $entryDate,
            exitDate: $exitDate,
            birthDate: $birthDate,
            additionalLeaveDays: $additionalLeaveDays,
            contractPhases: $contractPhases,
            nonFacilityDayRule: $nonFacilityDayRule,
            inactivePeriods: $inactivePeriods,
        );
    }

    private function makeActor(UserRole $role, FacilityId $facilityId, ?StaffId $linkedStaffId = null): AuthenticatedActorInterface
    {
        return new readonly class($role, $facilityId, $linkedStaffId) implements AuthenticatedActorInterface {
            public function __construct(
                private UserRole $role,
                private FacilityId $facilityId,
                private ?StaffId $linkedStaffId,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('0195b6a0-0000-7000-8000-000000009999');
            }

            public function getEmail(): string
            {
                return 'actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Test Actor';
            }

            public function getPrimaryRole(): UserRole
            {
                return $this->role;
            }

            public function highestRole(): UserRole
            {
                return $this->role;
            }

            public function getFacilityId(): ?FacilityId
            {
                return $this->role->isGlobal() ? null : $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return null;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return $this->linkedStaffId;
            }

            public function getAllowedAreaIds(): array
            {
                return [];
            }

            public function effectivePermissions(): array
            {
                return RoleDefaultPermissions::forRole($this->role);
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->effectivePermissions(), true);
            }

            public function isActive(): bool
            {
                return true;
            }

            public function isSuperAdmin(): bool
            {
                return $this->role === UserRole::SuperAdmin;
            }

            public function isSystemAdmin(): bool
            {
                return $this->role->isGlobal();
            }

            public function getPreferredStartPage(): StartPagePreference
            {
                return StartPagePreference::RoleDefault;
            }

            public function getPreferredWorkLocation(): WorkLocation
            {
                return WorkLocation::OnSite;
            }

            public function isKioskRemoteToggleAllowed(): bool
            {
                return false;
            }
        };
    }
}
