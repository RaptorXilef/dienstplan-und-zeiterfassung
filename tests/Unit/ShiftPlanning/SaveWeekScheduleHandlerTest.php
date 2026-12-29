<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekScopedWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Application\PreviewWeekSchedule\PreviewWeekScheduleHandler;
use App\ShiftPlanning\Application\PreviewWeekSchedule\PreviewWeekScheduleQuery;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayScheduleInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleCommand;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleHandler;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleConflictException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;
use App\ShiftPlanning\Domain\ShiftValidationErrorCode;
use PHPUnit\Framework\TestCase;

final class SaveWeekScheduleHandlerTest extends TestCase
{
    public function testSaveUpdatesShiftsSplitShiftsNoticesAndOverridesAndPreservesUntouchedRows(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000005');
        $areaA = AreaId::fromString('01955c60-0000-7000-8000-000000000051');
        $areaB = AreaId::fromString('01955c60-0000-7000-8000-000000000052');
        $staffAId = StaffId::fromString('01955c60-0000-7000-8000-000000000501');
        $staffBId = StaffId::fromString('01955c60-0000-7000-8000-000000000502');

        $facility = new FacilitySummary($facilityId, 'Kita Speichern', FacilityType::Kita, 2026, BreakCalculationSetting::MinuteExact);
        $areas = [
            new FacilityAreaSummary($areaA, $facilityId, 'Krippe', 0),
            new FacilityAreaSummary($areaB, $facilityId, 'Elementar', 1),
        ];

        $initialSnapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: [
                new StaffMemberRecord($staffAId, 'Anna Plan', null, $areaA, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
                new StaffMemberRecord($staffBId, 'Ben Unberuehrt', null, $areaB, false, 5, 35.0, 30.0, 0.0, 0, 0.0, 0.0, 1, true),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord($staffBId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 15, 0)),
                        ]),
                    ],
                ),
            ],
        );

        $repo = $this->createInMemoryRepo($initialSnapshot);
        $handler = new SaveWeekScheduleHandler($this->createDirectory($facility, $areas), $repo);

        $leitung = $this->createActor(UserRole::Leitung, $facilityId);
        $result = $handler->handle(new SaveWeekScheduleCommand(
            facilityId: $facilityId,
            year: 2026,
            weekNumber: 1,
            actor: $leitung,
            facilityDayNotices: [5 => 'Feiertag'],
            employeeRows: [
                new EmployeeWeekInput(
                    staffId: $staffAId,
                    days: [
                        1 => new DayScheduleInput(
                            block1Start: '08:00',
                            block1End: '12:00',
                            block2Start: '13:00',
                            block2End: '17:00',
                            dayNote: 'Team-Meeting',
                            manualBreakCorrectionMinutes: 10,
                            manualOvertimeCorrectionDecimal: 0.5,
                            manualOvertimeCorrectionMinutes: 15,
                            weeklyHoursOverride: 38.0,
                        ),
                    ],
                    weeklyWorkDaysOverride: 4,
                    extraRowVisible: true,
                ),
            ],
            requestedDetailLevel: 6,
        ));

        self::assertSame(1, $repo->saveCount);
        self::assertSame('Feiertag', $result->schedule->facilityDayNotices[5]);

        $savedSnapshot = $repo->snapshot;
        self::assertNotNull($savedSnapshot);
        self::assertCount(1, $savedSnapshot->weeks);
        self::assertSame([5 => 'Feiertag'], $savedSnapshot->weeks[0]->facilityDayNotices);
        self::assertCount(2, $savedSnapshot->weeks[0]->employeeRows);

        // Verify Anna's saved overrides & split shift
        $annaRow = $result->schedule->rows[0];
        self::assertSame('08:00', $annaRow->days[1]->block1?->start);
        self::assertSame('12:00', $annaRow->days[1]->block1->end);
        self::assertSame('13:00', $annaRow->days[1]->block2?->start);
        self::assertSame('17:00', $annaRow->days[1]->block2->end);
        self::assertSame('Team-Meeting', $annaRow->days[1]->dayNote);
        self::assertSame(10, $annaRow->days[1]->manualBreakCorrectionMinutes);
        self::assertSame(0.5, $annaRow->days[1]->manualOvertimeCorrectionDecimal);
        self::assertSame(15, $annaRow->days[1]->manualOvertimeCorrectionMinutes);
        self::assertSame(38.0, $annaRow->days[1]->weeklyHoursOverride);
        self::assertSame(4, $annaRow->weeklyWorkDaysOverride);
        self::assertTrue($annaRow->extraRowVisible);

        // Verify Ben's untouched row was preserved
        $benRow = $result->schedule->rows[1];
        self::assertSame('09:00', $benRow->days[1]->block1?->start);
        self::assertSame('15:00', $benRow->days[1]->block1->end);
    }

    public function testStaleExpectedServerRevisionThrowsScheduleConflictException(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000090');
        $staffId = StaffId::fromString('01955c60-0000-7000-8000-000000000901');
        $facility = new FacilitySummary($facilityId, 'Kita Konflikt', FacilityType::Kita, 2026);
        $week1 = new WeekScheduleRecord(
            weekNumber: 1,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                ]),
            ],
        );
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            staffMembers: [
                new StaffMemberRecord($staffId, 'Konflikt Kraft', null, null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
            weeks: [$week1],
        );

        $repo = $this->createInMemoryRepo($snapshot);
        $calculator = new WeekScheduleCalculatorService();
        $handler = new SaveWeekScheduleHandler($this->createDirectory($facility, []), $repo, $calculator);
        $leitung = $this->createActor(UserRole::Leitung, $facilityId);

        // Matching revision succeeds
        $currentRev = $calculator->computeWeekRevision(new IsoWeek(2026, 1), $week1);
        $handler->handle(new SaveWeekScheduleCommand(
            facilityId: $facilityId,
            year: 2026,
            weekNumber: 1,
            actor: $leitung,
            employeeRows: [
                new EmployeeWeekInput($staffId, [1 => new DayScheduleInput('08:00', '16:30')]),
            ],
            expectedServerRevision: $currentRev,
        ));
        self::assertSame(1, $repo->saveCount);

        // Saving again with the now-stale revision throws ScheduleConflictException without saving!
        $this->expectException(ScheduleConflictException::class);
        try {
            $handler->handle(new SaveWeekScheduleCommand(
                facilityId: $facilityId,
                year: 2026,
                weekNumber: 1,
                actor: $leitung,
                employeeRows: [
                    new EmployeeWeekInput($staffId, [1 => new DayScheduleInput('09:00', '17:00')]),
                ],
                expectedServerRevision: $currentRev,
            ));
        } finally {
            self::assertSame(1, $repo->saveCount);
        }
    }

    public function testWeekScopedWriterAndFacilityDayNoticeAuditNotifications(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000091');
        $staffA = StaffId::fromString('01955c60-0000-7000-8000-000000000911');
        $staffB = StaffId::fromString('01955c60-0000-7000-8000-000000000912');
        $facility = new FacilitySummary($facilityId, 'Kita NoticeAudit', FacilityType::Kita, 2026);
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            staffMembers: [
                new StaffMemberRecord($staffA, 'Aktiv A', null, null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
                new StaffMemberRecord($staffB, 'Aktiv B', null, null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 1, true),
            ],
        );

        $repo = $this->createInMemoryRepo($snapshot);
        $weekWriter = new class implements WeekScopedWorkspaceRepositoryInterface {
            /** @var list<int> */
            public array $savedWeeks = [];
            /** @var list<int> */
            public array $deletedWeeks = [];

            public function saveWeek(FacilityId $facilityId, int $planningYear, WeekScheduleRecord $week): void
            {
                $this->savedWeeks[] = $week->weekNumber;
            }

            public function deleteWeek(FacilityId $facilityId, int $planningYear, int $weekNumber): void
            {
                $this->deletedWeeks[] = $weekNumber;
            }
        };
        $notifier = new class implements TimesheetSignatureChangeNotifierInterface {
            /** @var list<array{staffId: string, year: int, month: int, source: string, noticeChanged: bool}> */
            public array $events = [];

            public function notifyMonthDataChanged(
                FacilityId $facilityId,
                StaffId $staffId,
                int $year,
                int $month,
                string $source,
                ?AuthenticatedActorInterface $actor = null,
                array $metadata = [],
            ): void {
                $this->events[] = [
                    'staffId' => $staffId->toString(),
                    'year' => $year,
                    'month' => $month,
                    'source' => $source,
                    'noticeChanged' => (bool) ($metadata['facility_day_notice_changed'] ?? false),
                ];
            }

            public function notifyStaffSignedMonthsChanged(
                FacilityId $facilityId,
                StaffId $staffId,
                string $source,
                ?AuthenticatedActorInterface $actor = null,
                array $metadata = [],
            ): void {
            }

            public function notifyFacilitySignedMonthsChanged(
                FacilityId $facilityId,
                string $source,
                ?AuthenticatedActorInterface $actor = null,
                array $metadata = [],
            ): void {
            }
        };

        $handler = new SaveWeekScheduleHandler(
            facilityDirectory: $this->createDirectory($facility, []),
            workspaceRepository: $repo,
            signatureChangeNotifier: $notifier,
            weekScopedRepository: $weekWriter,
        );

        $handler->handle(new SaveWeekScheduleCommand(
            facilityId: $facilityId,
            year: 2026,
            weekNumber: 2,
            actor: $this->createActor(UserRole::Leitung, $facilityId),
            facilityDayNotices: [3 => 'Feiertag'],
        ));

        self::assertSame(0, $repo->saveCount);
        self::assertSame([2], $weekWriter->savedWeeks);
        self::assertCount(2, $notifier->events);
        self::assertTrue($notifier->events[0]['noticeChanged']);
        self::assertTrue($notifier->events[1]['noticeChanged']);
        self::assertSame(2026, $notifier->events[0]['year']);
        self::assertSame(1, $notifier->events[0]['month']);
    }

    public function testPlanerCannotEditStaffOutsideAllowedAreaIds(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000006');
        $areaA = AreaId::fromString('01955c60-0000-7000-8000-000000000061');
        $areaB = AreaId::fromString('01955c60-0000-7000-8000-000000000062');
        $staffBId = StaffId::fromString('01955c60-0000-7000-8000-000000000602');

        $facility = new FacilitySummary($facilityId, 'Kita Scope', FacilityType::Kita, 2026);
        $areas = [
            new FacilityAreaSummary($areaA, $facilityId, 'Bereich A', 0),
            new FacilityAreaSummary($areaB, $facilityId, 'Bereich B', 1),
        ];

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: [
                new StaffMemberRecord($staffBId, 'Clara Bereich B', null, $areaB, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
        );

        $repo = $this->createInMemoryRepo($snapshot);
        $handler = new SaveWeekScheduleHandler($this->createDirectory($facility, $areas), $repo);
        $planerAreaA = $this->createActor(UserRole::Planer, $facilityId, null, [$areaA]);

        $this->expectException(ScheduleAccessDeniedException::class);

        try {
            $handler->handle(new SaveWeekScheduleCommand(
                facilityId: $facilityId,
                year: 2026,
                weekNumber: 1,
                actor: $planerAreaA,
                employeeRows: [
                    new EmployeeWeekInput($staffBId, [
                        1 => new DayScheduleInput('08:00', '16:00'),
                    ]),
                ],
            ));
        } finally {
            self::assertSame(0, $repo->saveCount);
        }
    }

    public function testAreaRestrictedPlanerCannotModifyFacilityDayNotices(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000007');
        $areaA = AreaId::fromString('01955c60-0000-7000-8000-000000000071');

        $facility = new FacilitySummary($facilityId, 'Kita Notices', FacilityType::Kita, 2026);
        $areas = [new FacilityAreaSummary($areaA, $facilityId, 'Bereich A', 0)];

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
        );

        $repo = $this->createInMemoryRepo($snapshot);
        $handler = new SaveWeekScheduleHandler($this->createDirectory($facility, $areas), $repo);
        $planerAreaA = $this->createActor(UserRole::Planer, $facilityId, null, [$areaA]);

        $this->expectException(ScheduleAccessDeniedException::class);

        $handler->handle(new SaveWeekScheduleCommand(
            facilityId: $facilityId,
            year: 2026,
            weekNumber: 1,
            actor: $planerAreaA,
            facilityDayNotices: [1 => 'Feiertag'],
        ));
    }

    public function testSaveRejectsIncompleteTimePairWhilePreviewReportsValidationErrorWithoutPersisting(): void
    {
        $facilityId = FacilityId::fromString('01955c60-0000-7000-8000-000000000008');
        $staffId = StaffId::fromString('01955c60-0000-7000-8000-000000000801');

        $facility = new FacilitySummary($facilityId, 'Kita Preview', FacilityType::Kita, 2026);
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            staffMembers: [
                new StaffMemberRecord($staffId, 'Dana Vorschau', null, null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
        );

        $repo = $this->createInMemoryRepo($snapshot);
        $directory = $this->createDirectory($facility, []);
        $leitung = $this->createActor(UserRole::Leitung, $facilityId);

        $previewHandler = new PreviewWeekScheduleHandler($directory, $repo);
        $preview = $previewHandler->handle(new PreviewWeekScheduleQuery(
            facilityId: $facilityId,
            year: 2026,
            weekNumber: 1,
            actor: $leitung,
            employeeRows: [
                new EmployeeWeekInput($staffId, [
                    1 => new DayScheduleInput('08:00', null),
                ]),
            ],
        ));

        self::assertSame(0, $repo->saveCount);
        self::assertCount(1, $preview->rows[0]->validationErrors);
        self::assertSame(ShiftValidationErrorCode::IncompleteTimePair->value, $preview->rows[0]->validationErrors[0]->code);

        $saveHandler = new SaveWeekScheduleHandler($directory, $repo);
        $this->expectException(ScheduleInputValidationException::class);

        $saveHandler->handle(new SaveWeekScheduleCommand(
            facilityId: $facilityId,
            year: 2026,
            weekNumber: 1,
            actor: $leitung,
            employeeRows: [
                new EmployeeWeekInput($staffId, [
                    1 => new DayScheduleInput('08:00', null),
                ]),
            ],
        ));
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    private function createDirectory(FacilitySummary $facility, array $areas): FacilityDirectoryInterface
    {
        return new readonly class($facility, $areas) implements FacilityDirectoryInterface {
            /**
             * @param list<FacilityAreaSummary> $areas
             */
            public function __construct(
                private FacilitySummary $facility,
                private array $areas,
            ) {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                return $this->facility->id->equals($facilityId) ? $this->facility : null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return $this->facility->kioskCode === strtolower(trim($code)) ? $this->facility : null;
            }

            public function findAllSummaries(): array
            {
                return [$this->facility];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return $this->facility->carrierId !== null && $this->facility->carrierId->equals($carrierId) ? [$this->facility] : [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return $this->facility->id->equals($facilityId) ? $this->areas : [];
            }
        };
    }

    /**
     * @return PlanningWorkspaceRepositoryInterface&object{snapshot: ?WorkspaceSnapshot, saveCount: int}
     */
    private function createInMemoryRepo(?WorkspaceSnapshot $snapshot): PlanningWorkspaceRepositoryInterface
    {
        return new class($snapshot) implements PlanningWorkspaceRepositoryInterface {
            public ?WorkspaceSnapshot $snapshot;
            public int $saveCount = 0;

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
                ++$this->saveCount;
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
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function createActor(
        UserRole $role,
        FacilityId $facilityId,
        ?StaffId $linkedStaffId = null,
        array $allowedAreaIds = [],
    ): AuthenticatedActorInterface {
        return new readonly class($role, $facilityId, $linkedStaffId, $allowedAreaIds) implements AuthenticatedActorInterface {
            /**
             * @param list<AreaId> $allowedAreaIds
             */
            public function __construct(
                private UserRole $role,
                private FacilityId $facilityId,
                private ?StaffId $linkedStaffId,
                private array $allowedAreaIds,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('01955c60-0000-7000-8000-000000009998');
            }

            public function getEmail(): string
            {
                return 'editor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Editor';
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
                return $this->allowedAreaIds;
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
