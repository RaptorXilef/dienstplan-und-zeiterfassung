<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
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
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Application\MultiYearScheduleWorkspaceResolver;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;
use App\ShiftPlanning\Domain\CrossWeekRestPeriodChecker;
use App\ShiftPlanning\Domain\ShiftValidationErrorCode;
use PHPUnit\Framework\TestCase;

final class CrossWeekRestPeriodCheckerTest extends TestCase
{
    private CrossWeekRestPeriodChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new CrossWeekRestPeriodChecker();
    }

    public function testSundayToMondayRestViolationAndValidThresholds(): void
    {
        // Adult: Sun 22:00 -> Mon 08:00 = 10:00h (< 11h ArbZG -> violation)
        $adultViolation = $this->checker->evaluate(
            previousWeekLastDayEnd: new TimeOfDay(22, 0),
            previousWeekLastDayOfWeek: 7,
            mondayEarliestStartMinutes: 8 * 60,
            isYouth: false,
        );
        self::assertNotNull($adultViolation);
        self::assertSame(ShiftValidationErrorCode::RestPeriodViolation, $adultViolation->code);
        self::assertSame(1, $adultViolation->dayOfWeek);
        self::assertSame(1, $adultViolation->blockNumber);
        self::assertStringContainsString('Vorwoche So -> Mo', $adultViolation->message);
        self::assertStringContainsString('10:00', $adultViolation->message);
        self::assertStringContainsString('11 Std.', $adultViolation->message);
        self::assertStringContainsString('ArbZG', $adultViolation->message);

        // Adult: Sun 21:00 -> Mon 08:00 = 11:00h (exact threshold -> ok)
        self::assertNull($this->checker->evaluate(
            previousWeekLastDayEnd: new TimeOfDay(21, 0),
            previousWeekLastDayOfWeek: 7,
            mondayEarliestStartMinutes: 8 * 60,
            isYouth: false,
        ));

        // Minor: Sun 21:00 -> Mon 08:00 = 11:00h (< 12h JArbSchG -> violation)
        $minorViolation = $this->checker->evaluate(
            previousWeekLastDayEnd: new TimeOfDay(21, 0),
            previousWeekLastDayOfWeek: 7,
            mondayEarliestStartMinutes: 8 * 60,
            isYouth: true,
        );
        self::assertNotNull($minorViolation);
        self::assertStringContainsString('12 Std.', $minorViolation->message);
        self::assertStringContainsString('JArbSchG', $minorViolation->message);

        // Minor: Sun 20:00 -> Mon 08:00 = 12:00h (exact threshold -> ok)
        self::assertNull($this->checker->evaluate(
            previousWeekLastDayEnd: new TimeOfDay(20, 0),
            previousWeekLastDayOfWeek: 7,
            mondayEarliestStartMinutes: 8 * 60,
            isYouth: true,
        ));

        // Saturday 22:00 -> Monday 06:00 = 32h (>= 11h -> ok)
        self::assertNull($this->checker->evaluate(
            previousWeekLastDayEnd: new TimeOfDay(22, 0),
            previousWeekLastDayOfWeek: 6,
            mondayEarliestStartMinutes: 6 * 60,
            isYouth: false,
        ));

        // Friday 22:00 -> Monday 06:00 = 56h (>= 11h -> ok)
        self::assertNull($this->checker->evaluate(
            previousWeekLastDayEnd: new TimeOfDay(22, 0),
            previousWeekLastDayOfWeek: 5,
            mondayEarliestStartMinutes: 6 * 60,
            isYouth: false,
        ));

        // Missing / out-of-range inputs -> null
        self::assertNull($this->checker->evaluate(null, 7, 480, false));
        self::assertNull($this->checker->evaluate(new TimeOfDay(22, 0), null, 480, false));
        self::assertNull($this->checker->evaluate(new TimeOfDay(22, 0), 0, 480, false));
        self::assertNull($this->checker->evaluate(new TimeOfDay(22, 0), 8, 480, false));
        self::assertNull($this->checker->evaluate(new TimeOfDay(22, 0), 1, 480, false));
        self::assertNull($this->checker->evaluate(new TimeOfDay(22, 0), 7, null, false));
    }

    public function testExtractPreviousWeekLastShiftEndPrefersSundayAndActualCorrections(): void
    {
        $staffId = StaffId::fromString('22222222-2222-4222-8222-222222222222');

        self::assertSame([null, null], $this->checker->extractPreviousWeekLastShiftEnd(null, true));

        // Friday-only shift (Sat/Sun absent -> must fall through loop down to day 5!)
        $fridayOnlyRow = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                5 => new DayEntryRecord(
                    dayOfWeek: 5,
                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                    block2: new ShiftBlockRecord(15, 0, 17, 0),
                    additionalBlocks: [new ShiftBlockRecord(18, 0, 19, 30)],
                ),
            ],
        );
        [$friEnd, $friDay] = $this->checker->extractPreviousWeekLastShiftEnd($fridayOnlyRow, false);
        self::assertSame(5, $friDay);
        self::assertSame('19:30', $friEnd?->format());

        $row = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 17, 0)),
                7 => new DayEntryRecord(
                    dayOfWeek: 7,
                    block1: new ShiftBlockRecord(10, 0, 18, 0),
                    actualBlock1: new ShiftBlockRecord(10, 0, 22, 30),
                ),
            ],
        );

        [$actualEnd, $actualDay] = $this->checker->extractPreviousWeekLastShiftEnd($row, true);
        self::assertSame(7, $actualDay);
        self::assertSame('22:30', $actualEnd?->format());

        [$plannedEnd, $plannedDay] = $this->checker->extractPreviousWeekLastShiftEnd($row, false);
        self::assertSame(7, $plannedDay);
        self::assertSame('18:00', $plannedEnd?->format());
    }

    public function testCrossYearIsoWeek1DetectsPreviousYearWeek53RestViolation(): void
    {
        $facilityId = FacilityId::fromString('33333333-3333-4333-8333-333333333333');
        $staffId = StaffId::fromString('44444444-4444-4444-8444-444444444444');
        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Silvester Testperson',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
        );

        // 2026 has 53 ISO weeks; Sun of KW 53/2026 is 2027-01-03, Mon of KW 1/2027 is 2027-01-04
        $snapshot2026 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Jahreswechsel',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staff],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 53,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                7 => new DayEntryRecord(7, new ShiftBlockRecord(14, 0, 22, 0)),
                            ],
                        ),
                    ],
                ),
            ],
        );

        $snapshot2027 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Jahreswechsel',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staff],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 16, 0)),
                            ],
                        ),
                    ],
                ),
            ],
        );

        $repo = new class([$snapshot2026, $snapshot2027]) implements PlanningWorkspaceRepositoryInterface {
            /** @var array<int, WorkspaceSnapshot> */
            private array $byYear = [];

            /** @param list<WorkspaceSnapshot> $snapshots */
            public function __construct(array $snapshots)
            {
                foreach ($snapshots as $s) {
                    $this->byYear[$s->planningYear] = $s;
                }
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->byYear[$planningYear] ?? null;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
                $this->byYear[$snapshot->planningYear] = $snapshot;
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
                unset($this->byYear[$planningYear]);
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return isset($this->byYear[$planningYear]);
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return false;
            }
        };

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Jahreswechsel',
            type: FacilityType::Kita,
            planningYear: 2027,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
        );

        $resolver = new MultiYearScheduleWorkspaceResolver($repo);
        $resolved = $resolver->resolveForWeek($facility, [], new IsoWeek(2027, 1), 2027);
        self::assertNotNull($resolved);
        self::assertArrayHasKey(2026, $resolved['snapshotsByYear']);

        $calculator = new WeekScheduleCalculatorService();
        $actor = new readonly class($facilityId) implements AuthenticatedActorInterface {
            public function __construct(private FacilityId $facilityId)
            {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('0195b6a0-0000-7000-8000-000000009998');
            }

            public function getEmail(): string
            {
                return 'leitung@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Leitung Test';
            }

            public function getPrimaryRole(): UserRole
            {
                return UserRole::Leitung;
            }

            public function highestRole(): UserRole
            {
                return UserRole::Leitung;
            }

            public function getFacilityId(): FacilityId
            {
                return $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return null;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return null;
            }

            public function getAllowedAreaIds(): array
            {
                return [];
            }

            public function effectivePermissions(): array
            {
                return RoleDefaultPermissions::forRole(UserRole::Leitung);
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
                return false;
            }

            public function isSystemAdmin(): bool
            {
                return false;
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
        $view = $calculator->calculateWeekView(
            facility: $facility,
            areas: [],
            snapshot: $resolved['snapshot'],
            isoWeek: new IsoWeek(2027, 1),
            actor: $actor,
            selectedAreaId: null,
            requestedDetailLevel: 6,
            isDirty: false,
            snapshotsByYear: $resolved['snapshotsByYear'],
        );

        self::assertCount(1, $view->rows);
        self::assertCount(1, $view->rows[0]->validationErrors);
        self::assertSame(ShiftValidationErrorCode::RestPeriodViolation->value, $view->rows[0]->validationErrors[0]->code);
        self::assertStringContainsString('Vorwoche So -> Mo', $view->rows[0]->validationErrors[0]->message);
        self::assertStringContainsString('09:30', $view->rows[0]->validationErrors[0]->message);
    }
}
