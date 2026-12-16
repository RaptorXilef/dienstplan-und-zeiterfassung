<?php

declare(strict_types=1);

namespace App\Tests\Unit\StaffManagement;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberCommand;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberHandler;
use App\StaffManagement\Application\ListStaffMembers\ListStaffMembersHandler;
use App\StaffManagement\Application\ReorderStaffMembers\ReorderStaffMembersCommand;
use App\StaffManagement\Application\ReorderStaffMembers\ReorderStaffMembersHandler;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveCommand;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveHandler;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberCommand;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberHandler;
use PHPUnit\Framework\TestCase;

final class StaffManagementHandlersTest extends TestCase
{
    private FacilityId $facilityId;
    private AreaId $validAreaId;
    private AreaId $foreignAreaId;
    private FacilityDirectoryInterface $facilityDirectory;
    private PlanningWorkspaceRepositoryInterface $workspaceRepository;
    private IdGeneratorInterface $idGenerator;

    protected function setUp(): void
    {
        $this->facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $this->validAreaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $this->foreignAreaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000099');

        $summary = new FacilitySummary(
            id: $this->facilityId,
            name: 'Kita Muster',
            type: FacilityType::Kita,
            planningYear: 2026,
            storageMode: FacilityStorageMode::Database,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
        );
        $area = new FacilityAreaSummary($this->validAreaId, $this->facilityId, 'EG / Krippe', 0);

        $this->facilityDirectory = new readonly class($summary, [$area]) implements FacilityDirectoryInterface {
            /**
             * @param list<FacilityAreaSummary> $areas
             */
            public function __construct(
                private FacilitySummary $summary,
                private array $areas,
            ) {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                return $facilityId->equals($this->summary->id) ? $this->summary : null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return $this->summary->kioskCode === strtolower(trim($code)) ? $this->summary : null;
            }

            public function findAllSummaries(): array
            {
                return [$this->summary];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return $this->summary->carrierId !== null && $this->summary->carrierId->equals($carrierId) ? [$this->summary] : [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return $facilityId->equals($this->summary->id) ? $this->areas : [];
            }
        };

        $initialSnapshot = WorkspaceSnapshot::emptyForFacility($summary, [$area]);
        $this->workspaceRepository = new class($initialSnapshot) implements PlanningWorkspaceRepositoryInterface {
            private ?WorkspaceSnapshot $snapshot;

            public function __construct(?WorkspaceSnapshot $snapshot)
            {
                $this->snapshot = $snapshot;
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->snapshot;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
                $this->snapshot = $snapshot;
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
                $this->snapshot = null;
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return $this->snapshot !== null;
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return false;
            }
        };

        $this->idGenerator = new class implements IdGeneratorInterface {
            private int $counter = 1;

            public function generateUuidV7(): string
            {
                return sprintf('0195b6a0-0000-7000-8000-%012d', $this->counter++);
            }

            public function generateFacilityId(): FacilityId
            {
                return FacilityId::fromString($this->generateUuidV7());
            }

            public function generateCarrierId(): CarrierId
            {
                return CarrierId::fromString($this->generateUuidV7());
            }

            public function generateUserId(): UserId
            {
                return UserId::fromString($this->generateUuidV7());
            }

            public function generateAreaId(): AreaId
            {
                return AreaId::fromString($this->generateUuidV7());
            }

            public function generateStaffId(): StaffId
            {
                return StaffId::fromString($this->generateUuidV7());
            }
        };
    }

    public function testCrudLifecycleAndRoleBasedFiltering(): void
    {
        $createHandler = new CreateStaffMemberHandler($this->facilityDirectory, $this->workspaceRepository, $this->idGenerator);
        $updateHandler = new UpdateStaffMemberHandler($this->facilityDirectory, $this->workspaceRepository);
        $toggleHandler = new ToggleStaffActiveHandler($this->facilityDirectory, $this->workspaceRepository);
        $reorderHandler = new ReorderStaffMembersHandler($this->facilityDirectory, $this->workspaceRepository);
        $deleteHandler = new DeleteStaffMemberHandler($this->facilityDirectory, $this->workspaceRepository);
        $listHandler = new ListStaffMembersHandler($this->facilityDirectory, $this->workspaceRepository);

        $first = $createHandler->handle(new CreateStaffMemberCommand(
            facilityId: $this->facilityId,
            displayName: 'Alex Beispiel',
            personnelNumber: 'PN-01',
            areaId: $this->validAreaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.4,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 4.5,
            overtimeCarryoverMinutes: 120,
            azvDays: 2.0,
            regenerationDays: 1.0,
        ));

        $second = $createHandler->handle(new CreateStaffMemberCommand(
            facilityId: $this->facilityId,
            displayName: 'Sam Muster',
            weeklyWorkDays: 4,
            weeklyHours: 30.0,
            isMinor: true,
        ));

        // Leitung gets full StaffMemberDetailView with sensitive balances
        $leitungList = $listHandler->handle($this->facilityId, UserRole::Leitung);
        self::assertTrue($leitungList->workspaceLoaded);
        self::assertTrue($leitungList->includesSensitiveBalances);
        self::assertCount(2, $leitungList->detailMembers);
        self::assertSame([], $leitungList->planningMembers);
        self::assertSame('Alex Beispiel', $leitungList->detailMembers[0]->displayName);
        self::assertSame('EG / Krippe', $leitungList->detailMembers[0]->areaName);
        self::assertSame(4.5, $leitungList->detailMembers[0]->carryoverLeaveDays);
        self::assertSame(120, $leitungList->detailMembers[0]->overtimeCarryoverMinutes);
        self::assertSame('+2:00 h', $leitungList->detailMembers[0]->formatOvertimeCarryover());

        // Planer gets StaffMemberPlanningView WITHOUT sensitive balances
        $planerList = $listHandler->handle($this->facilityId, UserRole::Planer);
        self::assertTrue($planerList->workspaceLoaded);
        self::assertFalse($planerList->includesSensitiveBalances);
        self::assertSame([], $planerList->detailMembers);
        self::assertCount(2, $planerList->planningMembers);
        self::assertSame('Alex Beispiel', $planerList->planningMembers[0]->displayName);
        self::assertSame(39.4, $planerList->planningMembers[0]->weeklyHours);
        self::assertTrue($planerList->planningMembers[1]->isMinor);

        // Update
        $updated = $updateHandler->handle(new UpdateStaffMemberCommand(
            facilityId: $this->facilityId,
            staffId: $first->id,
            displayName: 'Alex Aktualisiert',
            personnelNumber: 'PN-02',
            areaId: $this->validAreaId,
            isMinor: false,
            weeklyWorkDays: 4,
            weeklyHours: 32.0,
            annualLeaveDays: 28.0,
            carryoverLeaveDays: 2.0,
            overtimeCarryoverMinutes: -30,
            azvDays: 1.0,
            regenerationDays: 0.5,
            isActive: true,
        ));
        self::assertSame('Alex Aktualisiert', $updated->displayName);
        self::assertSame(32.0, $updated->weeklyHours);

        // Toggle active
        $toggled = $toggleHandler->handle(new ToggleStaffActiveCommand($this->facilityId, $first->id));
        self::assertFalse($toggled->isActive);

        // Reorder (put second before first)
        $reordered = $reorderHandler->handle(new ReorderStaffMembersCommand($this->facilityId, [$second->id, $first->id]));
        self::assertTrue($reordered[0]->id->equals($second->id));
        self::assertSame(0, $reordered[0]->sortOrder);
        self::assertTrue($reordered[1]->id->equals($first->id));
        self::assertSame(1, $reordered[1]->sortOrder);

        // Add week row for first staff member and verify Delete cleans it up too
        $currentSnapshot = $this->workspaceRepository->load($this->facilityId, 2026);
        self::assertNotNull($currentSnapshot);
        $this->workspaceRepository->save($currentSnapshot->withWeeks([
            new WeekScheduleRecord(
                weekNumber: 5,
                employeeRows: [
                    new EmployeeWeekRecord($first->id),
                    new EmployeeWeekRecord($second->id),
                ],
            ),
        ]));

        $deleteHandler->handle(new DeleteStaffMemberCommand($this->facilityId, $first->id));

        $afterDelete = $this->workspaceRepository->load($this->facilityId, 2026);
        self::assertNotNull($afterDelete);
        self::assertCount(1, $afterDelete->staffMembers);
        self::assertTrue($afterDelete->staffMembers[0]->id->equals($second->id));
        self::assertCount(1, $afterDelete->weeks[0]->employeeRows);
        self::assertTrue($afterDelete->weeks[0]->employeeRows[0]->staffId->equals($second->id));
    }

    public function testValidationRejectsInvalidWorkDaysHoursAndForeignArea(): void
    {
        $createHandler = new CreateStaffMemberHandler($this->facilityDirectory, $this->workspaceRepository, $this->idGenerator);

        // weeklyWorkDays = 0
        try {
            $createHandler->handle(new CreateStaffMemberCommand(
                facilityId: $this->facilityId,
                displayName: 'Test Person',
                weeklyWorkDays: 0,
            ));
            self::fail('Expected exception for weeklyWorkDays = 0.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // weeklyWorkDays = 6
        try {
            $createHandler->handle(new CreateStaffMemberCommand(
                facilityId: $this->facilityId,
                displayName: 'Test Person',
                weeklyWorkDays: 6,
            ));
            self::fail('Expected exception for weeklyWorkDays = 6.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // weeklyHours = 0
        try {
            $createHandler->handle(new CreateStaffMemberCommand(
                facilityId: $this->facilityId,
                displayName: 'Test Person',
                weeklyHours: 0.0,
            ));
            self::fail('Expected exception for weeklyHours = 0.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // weeklyHours = 61
        try {
            $createHandler->handle(new CreateStaffMemberCommand(
                facilityId: $this->facilityId,
                displayName: 'Test Person',
                weeklyHours: 61.0,
            ));
            self::fail('Expected exception for weeklyHours = 61.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // Foreign areaId
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Bereich');
        $createHandler->handle(new CreateStaffMemberCommand(
            facilityId: $this->facilityId,
            displayName: 'Test Person',
            areaId: $this->foreignAreaId,
        ));
    }
}
