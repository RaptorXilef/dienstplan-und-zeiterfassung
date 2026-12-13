<?php

declare(strict_types=1);

namespace App\Tests\Functional\WorkspaceStorage;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Persistence\DatabaseWorkspaceAdapter;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;

final class DatabaseWorkspaceAdapterTest extends DatabaseWebTestCase
{
    public function testSaveLoadUpdateDeleteRoundtripAndTenantIsolation(): void
    {
        $facilityA = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Hort Beta', FacilityType::Hort, 2026, FacilityStorageMode::Database);

        /** @var DatabaseWorkspaceAdapter $adapter */
        $adapter = static::getContainer()->get(DatabaseWorkspaceAdapter::class);
        /** @var IdGeneratorInterface $idGenerator */
        $idGenerator = static::getContainer()->get(IdGeneratorInterface::class);

        $staffA = new StaffMemberRecord(
            id: $idGenerator->generateStaffId(),
            displayName: 'Alex Alpha',
            personnelNumber: 'A-01',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 2.5,
            overtimeCarryoverMinutes: 90,
            azvDays: 1.0,
            regenerationDays: 2.0,
            sortOrder: 0,
            isActive: true,
        );

        $staffB = new StaffMemberRecord(
            id: $idGenerator->generateStaffId(),
            displayName: 'Sam Beta',
            personnelNumber: 'B-01',
            areaId: null,
            isMinor: true,
            weeklyWorkDays: 4,
            weeklyHours: 24.0,
            annualLeaveDays: 25.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: -15,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
        );

        $snapshotA = new WorkspaceSnapshot(
            facilityId: $facilityA->getId(),
            planningYear: 2026,
            facilityName: $facilityA->getName(),
            facilityType: $facilityA->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staffA],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 10,
                    facilityDayNotices: [1 => 'Feiertag'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffA->id,
                            days: [
                                2 => new DayEntryRecord(
                                    dayOfWeek: 2,
                                    block1: new ShiftBlockRecord(8, 0, 12, 0),
                                    block2: new ShiftBlockRecord(13, 0, 16, 30),
                                    dayNote: 'Fobi',
                                    manualBreakCorrectionMinutes: 5,
                                    manualOvertimeCorrectionDecimal: 0.25,
                                    manualOvertimeCorrectionMinutes: 10,
                                    weeklyHoursOverride: 36.0,
                                ),
                            ],
                            weeklyWorkDaysOverride: 4,
                            extraRowVisible: true,
                        ),
                    ],
                ),
            ],
        );

        $snapshotB = new WorkspaceSnapshot(
            facilityId: $facilityB->getId(),
            planningYear: 2026,
            facilityName: $facilityB->getName(),
            facilityType: $facilityB->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staffB],
            weeks: [
                new WeekScheduleRecord(weekNumber: 10, facilityDayNotices: [5 => 'Frei']),
            ],
        );

        $adapter->save($snapshotA);
        $adapter->save($snapshotB);
        $this->entityManager->clear();

        self::assertTrue($adapter->hasWorkspace($facilityA->getId(), 2026));
        self::assertFalse($adapter->isDirty($facilityA->getId(), 2026));

        // Load Facility A - strictly isolated from Facility B
        $loadedA = $adapter->load($facilityA->getId(), 2026);
        self::assertNotNull($loadedA);
        self::assertCount(1, $loadedA->staffMembers);
        self::assertSame('Alex Alpha', $loadedA->staffMembers[0]->displayName);
        self::assertSame(90, $loadedA->staffMembers[0]->overtimeCarryoverMinutes);
        self::assertCount(1, $loadedA->weeks);
        self::assertSame([1 => 'Feiertag'], $loadedA->weeks[0]->facilityDayNotices);
        self::assertCount(1, $loadedA->weeks[0]->employeeRows);
        self::assertSame('Fobi', $loadedA->weeks[0]->employeeRows[0]->days[2]->dayNote);
        self::assertSame(36.0, $loadedA->weeks[0]->employeeRows[0]->days[2]->weeklyHoursOverride);

        // Update Facility A
        $updatedStaffA = new StaffMemberRecord(
            id: $staffA->id,
            displayName: 'Alex Alpha Neu',
            personnelNumber: 'A-99',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 4,
            weeklyHours: 32.0,
            annualLeaveDays: 28.0,
            carryoverLeaveDays: 1.0,
            overtimeCarryoverMinutes: 30,
            azvDays: 2.0,
            regenerationDays: 1.0,
            sortOrder: 0,
            isActive: false,
        );
        $adapter->save($loadedA->withStaffMembers([$updatedStaffA]));
        $this->entityManager->clear();

        $reloadedA = $adapter->load($facilityA->getId(), 2026);
        self::assertNotNull($reloadedA);
        self::assertSame('Alex Alpha Neu', $reloadedA->staffMembers[0]->displayName);
        self::assertFalse($reloadedA->staffMembers[0]->isActive);

        // Delete Facility A -> Facility B remains completely intact
        $adapter->delete($facilityA->getId(), 2026);
        $this->entityManager->clear();

        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count(['facilityId' => $facilityA->getIdString()]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count(['facilityId' => $facilityA->getIdString()]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count(['facilityId' => $facilityA->getIdString()]));

        $reloadedB = $adapter->load($facilityB->getId(), 2026);
        self::assertNotNull($reloadedB);
        self::assertCount(1, $reloadedB->staffMembers);
        self::assertSame('Sam Beta', $reloadedB->staffMembers[0]->displayName);
        self::assertSame([5 => 'Frei'], $reloadedB->weeks[0]->facilityDayNotices);
    }
}
