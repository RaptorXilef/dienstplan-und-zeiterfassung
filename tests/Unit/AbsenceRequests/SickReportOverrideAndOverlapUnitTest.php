<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Support\SickLeaveAbsenceOverrideService;
use App\AbsenceRequests\Domain\AbsenceRangeSplitter;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use PHPUnit\Framework\TestCase;

final class SickReportOverrideAndOverlapUnitTest extends TestCase
{
    public function testRangeSplitterHandlesFullEdgeMiddleWeekendAndNoOverlapCases(): void
    {
        $expander = new WorkdayRangeExpander();
        $splitter = new AbsenceRangeSplitter();

        // Mon 2026-11-09 .. Fri 2026-11-13 (5 workdays)
        $monToFri = $expander->expand('2026-11-09', '2026-11-13');
        self::assertCount(5, $monToFri);

        // 1) No overlap
        $noOverlap = $splitter->split($monToFri, ['2026-11-16' => true]);
        self::assertFalse($noOverlap->hasOverlap());
        self::assertFalse($noOverlap->isFullOverlap());
        self::assertFalse($noOverlap->isPartialOverlap());

        // 2) Full overlap
        $fullOverlap = $splitter->split($monToFri, [
            '2026-11-09' => true,
            '2026-11-10' => true,
            '2026-11-11' => true,
            '2026-11-12' => true,
            '2026-11-13' => true,
        ]);
        self::assertTrue($fullOverlap->hasOverlap());
        self::assertTrue($fullOverlap->isFullOverlap());
        self::assertFalse($fullOverlap->isPartialOverlap());
        self::assertSame(5, $fullOverlap->overlappingCount());
        self::assertSame([], $fullOverlap->remainingSegments);

        // 3) Middle single-day overlap (Wed 2026-11-11) -> splits into Mon-Tue (2) and Thu-Fri (2)
        $middleSplit = $splitter->split($monToFri, ['2026-11-11' => true]);
        self::assertTrue($middleSplit->isPartialOverlap());
        self::assertSame(['2026-11-11'], $middleSplit->overlappingDates);
        self::assertCount(2, $middleSplit->remainingSegments);
        self::assertSame('2026-11-09', $middleSplit->remainingSegments[0]->startDateIso);
        self::assertSame('2026-11-10', $middleSplit->remainingSegments[0]->endDateIso);
        self::assertSame(2, $middleSplit->remainingSegments[0]->workdayCount());
        self::assertSame('2026-11-12', $middleSplit->remainingSegments[1]->startDateIso);
        self::assertSame('2026-11-13', $middleSplit->remainingSegments[1]->endDateIso);
        self::assertSame(2, $middleSplit->remainingSegments[1]->workdayCount());

        // 4) Start edge overlap (Mon-Tue) -> trims to Wed-Fri (3)
        $startTrim = $splitter->split($monToFri, ['2026-11-09' => true, '2026-11-10' => true]);
        self::assertTrue($startTrim->isPartialOverlap());
        self::assertCount(1, $startTrim->remainingSegments);
        self::assertSame('2026-11-11', $startTrim->remainingSegments[0]->startDateIso);
        self::assertSame('2026-11-13', $startTrim->remainingSegments[0]->endDateIso);
        self::assertSame(3, $startTrim->remainingSegments[0]->workdayCount());

        // 5) End edge overlap (Fri) -> trims to Mon-Thu (4)
        $endTrim = $splitter->split($monToFri, ['2026-11-13' => true]);
        self::assertTrue($endTrim->isPartialOverlap());
        self::assertCount(1, $endTrim->remainingSegments);
        self::assertSame('2026-11-09', $endTrim->remainingSegments[0]->startDateIso);
        self::assertSame('2026-11-12', $endTrim->remainingSegments[0]->endDateIso);
        self::assertSame(4, $endTrim->remainingSegments[0]->workdayCount());

        // 6) Weekend bridging (Fri 2026-12-18 .. Wed 2026-12-23, sick on Wed 2026-12-23) -> Fri-Tue stays 1 segment!
        $bridged = $expander->expand('2026-12-18', '2026-12-23');
        $bridgedSplit = $splitter->split($bridged, ['2026-12-23' => true]);
        self::assertTrue($bridgedSplit->isPartialOverlap());
        self::assertCount(1, $bridgedSplit->remainingSegments);
        self::assertSame('2026-12-18', $bridgedSplit->remainingSegments[0]->startDateIso);
        self::assertSame('2026-12-22', $bridgedSplit->remainingSegments[0]->endDateIso);
        self::assertSame(3, $bridgedSplit->remainingSegments[0]->workdayCount());
    }

    public function testReplaceAbsenceWithSickLeavePreservesHintTokensAndUpdatesPublishedSnapshot(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000016901');
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000016902');
        $publishedAt = new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC'));

        $customSu = new ScheduleCodeDefinition(
            id: 'su-1',
            code: 'SU',
            fullName: 'Sonderurlaub',
            effect: ScheduleCodeEffect::PaidNeutralDay,
            counter: ScheduleCodeCounter::None,
            requestableOnAbsenceHub: true,
        );
        $customHint = new ScheduleCodeDefinition(
            id: 'int-1',
            code: 'INT',
            fullName: 'Interne Notiz',
            effect: ScheduleCodeEffect::HintOnly,
            counter: ScheduleCodeCounter::None,
        );
        $effectiveCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog(
            ScheduleCodeCatalog::merge(facilityCodes: [$customSu, $customHint]),
        );

        $row = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                1 => new DayEntryRecord(1, null, null, 'Urlaub'),
                2 => new DayEntryRecord(2, null, null, 'Urlaub | DB'),
                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 12, 0), null, 'Mehrzeit 12:00-14:00 | INT'),
                4 => new DayEntryRecord(4, null, null, 'SU | MPA'),
                5 => new DayEntryRecord(5, null, null, 'Urlaub'),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Unit 16I',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [
                new StaffMemberRecord($staffId, 'Test Person', 'PN-1', null, false, 5, 40.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 46, // 2026-11-09..2026-11-13
                    facilityDayNotices: [],
                    employeeRows: [$row],
                    publishedAt: $publishedAt,
                    publishedByUserId: '01950000-0000-7000-8000-000000016999',
                    publishedSnapshot: new PublishedWeekSnapshot([], [$row]),
                ),
            ],
        );

        $expander = new WorkdayRangeExpander();
        $applier = new AbsenceScheduleApplier();
        // Sick Tue..Thu (2026-11-10..2026-11-12); Mon & Fri must stay untouched!
        $sickSlots = $expander->expand('2026-11-10', '2026-11-12');

        $updated = $applier->replaceAbsenceWithSickLeave(
            snapshot: $snapshot,
            staffId: $staffId,
            workdays: $sickSlots,
            canonicalSickDayNote: SickLeaveType::KrankMitAttest->value,
            catalogOverride: $effectiveCatalog,
        );

        $draftDays = $updated->weeks[0]->employeeRows[0]->days;
        $pubDays = $updated->weeks[0]->publishedSnapshot?->employeeRows[0]->days ?? [];

        self::assertSame('Urlaub', $draftDays[1]->dayNote);
        self::assertSame('Krank mit Attest | DB', $draftDays[2]->dayNote);
        self::assertSame('Krank mit Attest | INT', $draftDays[3]->dayNote);
        self::assertNull($draftDays[3]->block1);
        self::assertSame('Krank mit Attest | MPA', $draftDays[4]->dayNote);
        self::assertSame('Urlaub', $draftDays[5]->dayNote);

        // Published snapshot must stay 100% in sync!
        self::assertSame('Urlaub', $pubDays[1]->dayNote);
        self::assertSame('Krank mit Attest | DB', $pubDays[2]->dayNote);
        self::assertSame('Krank mit Attest | INT', $pubDays[3]->dayNote);
        self::assertNull($pubDays[3]->block1);
        self::assertSame('Krank mit Attest | MPA', $pubDays[4]->dayNote);
        self::assertSame('Urlaub', $pubDays[5]->dayNote);
    }

    public function testOverrideServiceSplitsPendingApprovedAndClosesCancellationRequested(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000016911');
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000016912');
        $userId = UserId::fromString('01950000-0000-7000-8000-000000016913');
        $leitungId = UserId::fromString('01950000-0000-7000-8000-000000016914');
        $now = new \DateTimeImmutable('2026-11-11 08:00:00');

        // 1) Approved Mon-Fri Urlaub (partial overlap on Wed)
        $approvedMonFri = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000016921',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $userId,
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-11-09'),
            endDate: new \DateTimeImmutable('2026-11-13'),
            employeeNote: 'Herbsturlaub',
            createdAt: new \DateTimeImmutable('2026-10-01 09:00:00'),
        );
        $approvedMonFri->approve($leitungId, 'Leitung Test', new \DateTimeImmutable('2026-10-02 10:00:00'), 'OK');

        // 2) Pending 3-day AZV (Mon-Wed next week, full overlap when sick Mon-Wed)
        $pendingFull = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000016922',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $userId,
            type: AbsenceRequestType::Azv,
            startDate: new \DateTimeImmutable('2026-11-16'),
            endDate: new \DateTimeImmutable('2026-11-18'),
            employeeNote: 'AZV Planung',
        );

        // 3) Pending 3-day BU (Mon-Wed in week 48, partial overlap on Mon)
        $pendingPartial = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000016924',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $userId,
            type: AbsenceRequestType::Bildungsurlaub,
            startDate: new \DateTimeImmutable('2026-11-23'),
            endDate: new \DateTimeImmutable('2026-11-25'),
            employeeNote: 'Seminar',
        );

        // 4) CancellationRequested single day (full overlap)
        $cancelReq = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000016923',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $userId,
            type: AbsenceRequestType::Regenerationstag,
            startDate: new \DateTimeImmutable('2026-11-20'),
            endDate: new \DateTimeImmutable('2026-11-20'),
        );
        $cancelReq->approve($leitungId, 'Leitung Test', new \DateTimeImmutable('2026-10-03 10:00:00'));
        $cancelReq->requestCancellation(new \DateTimeImmutable('2026-11-10 10:00:00'), 'Doch da');

        $repo = $this->createInMemoryRepo([$approvedMonFri, $pendingFull, $pendingPartial, $cancelReq]);
        $idGen = $this->createSequentialIdGenerator();
        $expander = new WorkdayRangeExpander();
        $service = new SickLeaveAbsenceOverrideService($repo, $idGen, $expander);

        // Case A: Partial overlap on Wed 2026-11-11
        $summariesA = $service->resolveOverlappingRequests(
            facilityId: $facilityId,
            staffId: $staffId,
            sickLeaveType: SickLeaveType::KrankMitAttest,
            sickStartDate: new \DateTimeImmutable('2026-11-11'),
            sickEndDate: new \DateTimeImmutable('2026-11-11'),
            sickWorkdays: $expander->expand('2026-11-11', '2026-11-11'),
            noticesByYearWeek: [],
            now: $now,
        );

        self::assertCount(1, $summariesA);
        self::assertStringContainsString('gutgeschrieben', $summariesA[0]);
        self::assertSame(AbsenceRequestStatus::Cancelled, $approvedMonFri->getStatus());
        self::assertSame('Leitung Test', $approvedMonFri->getDecidedByDisplayName());
        self::assertNotNull($approvedMonFri->getCancellationDecisionReason());

        $activeNovWeek = $repo->findActiveOverlappingForStaff(
            $facilityId,
            $staffId,
            new \DateTimeImmutable('2026-11-09'),
            new \DateTimeImmutable('2026-11-13'),
        );
        self::assertCount(2, $activeNovWeek);
        self::assertSame('2026-11-09', $activeNovWeek[0]->getStartDateIso());
        self::assertSame('2026-11-10', $activeNovWeek[0]->getEndDateIso());
        self::assertSame(AbsenceRequestStatus::Approved, $activeNovWeek[0]->getStatus());
        self::assertSame('Herbsturlaub', $activeNovWeek[0]->getEmployeeNote());
        self::assertSame('2026-11-12', $activeNovWeek[1]->getStartDateIso());
        self::assertSame('2026-11-13', $activeNovWeek[1]->getEndDateIso());
        self::assertSame(AbsenceRequestStatus::Approved, $activeNovWeek[1]->getStatus());

        // Case B: Full overlap on pending AZV & CancellationRequested RT (2026-11-16..2026-11-20)
        $summariesB = $service->resolveOverlappingRequests(
            facilityId: $facilityId,
            staffId: $staffId,
            sickLeaveType: SickLeaveType::Karenztag,
            sickStartDate: new \DateTimeImmutable('2026-11-16'),
            sickEndDate: new \DateTimeImmutable('2026-11-20'),
            sickWorkdays: $expander->expand('2026-11-16', '2026-11-20'),
            noticesByYearWeek: [],
            now: $now,
        );

        self::assertCount(2, $summariesB);
        self::assertSame(AbsenceRequestStatus::Cancelled, $pendingFull->getStatus());
        self::assertSame(AbsenceRequestStatus::Cancelled, $cancelReq->getStatus());
        self::assertStringContainsString('Ruecknahme-Antrag', $summariesB[1]);

        // Case C: Partial overlap on pending BU (Mon 2026-11-23) -> trimmed to pending Tue-Wed preserving note!
        $summariesC = $service->resolveOverlappingRequests(
            facilityId: $facilityId,
            staffId: $staffId,
            sickLeaveType: SickLeaveType::Kindkrank,
            sickStartDate: new \DateTimeImmutable('2026-11-23'),
            sickEndDate: new \DateTimeImmutable('2026-11-23'),
            sickWorkdays: $expander->expand('2026-11-23', '2026-11-23'),
            noticesByYearWeek: [],
            now: $now,
        );

        self::assertCount(1, $summariesC);
        self::assertSame(AbsenceRequestStatus::Cancelled, $pendingPartial->getStatus());
        $remainingPending = $repo->findActiveOverlappingForStaff(
            $facilityId,
            $staffId,
            new \DateTimeImmutable('2026-11-23'),
            new \DateTimeImmutable('2026-11-25'),
        );
        self::assertCount(1, $remainingPending);
        self::assertSame(AbsenceRequestStatus::Pending, $remainingPending[0]->getStatus());
        self::assertSame('2026-11-24', $remainingPending[0]->getStartDateIso());
        self::assertSame('2026-11-25', $remainingPending[0]->getEndDateIso());
        self::assertSame('Seminar', $remainingPending[0]->getEmployeeNote());
    }

    public function testCancelDueToSickLeaveRejectsAlreadyRejectedRequest(): void
    {
        $req = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000016931',
            facilityId: FacilityId::fromString('01950000-0000-7000-8000-000000016911'),
            staffId: StaffId::fromString('01950000-0000-7000-8000-000000016912'),
            requestedByUserId: UserId::fromString('01950000-0000-7000-8000-000000016913'),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-11-09'),
            endDate: new \DateTimeImmutable('2026-11-09'),
        );
        $req->reject(UserId::fromString('01950000-0000-7000-8000-000000016914'), 'Leitung', new \DateTimeImmutable('2026-10-01'));

        $this->expectException(\InvalidArgumentException::class);
        $req->cancelDueToSickLeave(new \DateTimeImmutable('2026-11-09'), 'Krank');
    }

    /**
     * @param list<AbsenceRequestEntity> $initial
     */
    private function createInMemoryRepo(array $initial): AbsenceRequestRepositoryInterface
    {
        return new class($initial) implements AbsenceRequestRepositoryInterface {
            /** @var array<string, AbsenceRequestEntity> */
            private array $items = [];

            /**
             * @param list<AbsenceRequestEntity> $initial
             */
            public function __construct(array $initial)
            {
                foreach ($initial as $item) {
                    $this->items[$item->getId()] = $item;
                }
            }

            public function findById(string $id): ?AbsenceRequestEntity
            {
                return $this->items[$id] ?? null;
            }

            public function findByIdForUpdate(string $id): ?AbsenceRequestEntity
            {
                return $this->findById($id);
            }

            public function findByFacility(FacilityId $facilityId): array
            {
                return array_values(array_filter(
                    $this->items,
                    static fn (AbsenceRequestEntity $r): bool => $r->getFacilityId()->equals($facilityId),
                ));
            }

            public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array
            {
                return array_values(array_filter(
                    $this->items,
                    static fn (AbsenceRequestEntity $r): bool => $r->getFacilityId()->equals($facilityId) && $r->getStaffId()->equals($staffId),
                ));
            }

            public function findApprovedOverlappingRange(
                FacilityId $facilityId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
            ): array {
                return $this->findOverlappingRangeByStatuses(
                    $facilityId,
                    $fromDate,
                    $toDate,
                    [AbsenceRequestStatus::Approved, AbsenceRequestStatus::CancellationRequested],
                );
            }

            public function findOverlappingRangeByStatuses(
                FacilityId $facilityId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
                array $statuses,
            ): array {
                $fromIso = $fromDate->format('Y-m-d');
                $toIso = $toDate->format('Y-m-d');

                return array_values(array_filter(
                    $this->items,
                    static fn (AbsenceRequestEntity $r): bool => $r->getFacilityId()->equals($facilityId)
                        && in_array($r->getStatus(), $statuses, true)
                        && $r->getStartDateIso() <= $toIso
                        && $r->getEndDateIso() >= $fromIso,
                ));
            }

            public function findActiveOverlappingForStaff(
                FacilityId $facilityId,
                StaffId $staffId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
            ): array {
                $fromIso = $fromDate->format('Y-m-d');
                $toIso = $toDate->format('Y-m-d');

                $matching = array_values(array_filter(
                    $this->items,
                    static fn (AbsenceRequestEntity $r): bool => $r->getFacilityId()->equals($facilityId)
                        && $r->getStaffId()->equals($staffId)
                        && in_array($r->getStatus(), [AbsenceRequestStatus::Pending, AbsenceRequestStatus::Approved, AbsenceRequestStatus::CancellationRequested], true)
                        && $r->getStartDateIso() <= $toIso
                        && $r->getEndDateIso() >= $fromIso,
                ));

                usort(
                    $matching,
                    static fn (AbsenceRequestEntity $a, AbsenceRequestEntity $b): int => $a->getStartDateIso() <=> $b->getStartDateIso(),
                );

                return $matching;
            }

            public function save(AbsenceRequestEntity $request): void
            {
                $this->items[$request->getId()] = $request;
            }
        };
    }

    private function createSequentialIdGenerator(): IdGeneratorInterface
    {
        return new class implements IdGeneratorInterface {
            private int $counter = 1;

            public function generateUuidV7(): string
            {
                return sprintf('01950000-0000-7000-8000-%012d', $this->counter++);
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
}
