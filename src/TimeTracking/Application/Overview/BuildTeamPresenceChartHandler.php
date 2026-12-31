<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Overview;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\TeamPresenceChartCalculator;
use App\TimeTracking\Domain\TeamPresenceChartSeries;
use App\TimeTracking\Domain\TeamPresenceRecordInput;
use App\TimeTracking\Domain\TeamPresenceStaffInput;

final readonly class BuildTeamPresenceChartHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private ClockInterface $clock,
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private OvernightShiftPolicy $overnightPolicy = new OvernightShiftPolicy(),
        private TeamPresenceChartCalculator $calculator = new TeamPresenceChartCalculator(),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(BuildTeamPresenceChartQuery $query): array
    {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canViewAll($query->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Keine Berechtigung zur Einsicht der Anwesenheitsdiagramme.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw new TimeTrackingDisabledException('Die Zeiterfassung ist fuer diese Einrichtung deaktiviert.');
        }

        $berlinTz = new \DateTimeZone(OvernightShiftPolicy::DEFAULT_TIMEZONE);
        $now = $this->clock->now();
        $todayLocal = $now->setTimezone($berlinTz);
        $todayIso = $todayLocal->format('Y-m-d');

        $dateIso = $this->resolveDateIso($query->dateIso, $todayIso);
        $targetDate = new \DateTimeImmutable($dateIso.' 00:00:00', $berlinTz);
        $isoWeek = IsoWeek::fromDate($targetDate);
        $dayOfWeek = (int) $targetDate->format('N');

        $isAreaRestricted = $query->actor->highestRole() === UserRole::Planer
            && $query->actor->getAllowedAreaIds() !== [];

        $visibleAreas = [];
        foreach ($this->facilityDirectory->findAreasByFacilityId($query->facilityId) as $area) {
            if ($this->accessPolicy->canViewStaffInOverview($query->actor, $facility, $area->id)) {
                $visibleAreas[] = [
                    'id' => $area->id->toString(),
                    'name' => $area->name,
                ];
            }
        }

        $snapshot = $this->workspaceRepository->load($query->facilityId, $isoWeek->year);
        if ($snapshot === null && (int) $targetDate->format('Y') !== $isoWeek->year) {
            $snapshot = $this->workspaceRepository->load($query->facilityId, (int) $targetDate->format('Y'));
        }
        if ($snapshot === null && $facility->planningYear !== $isoWeek->year) {
            $snapshot = $this->workspaceRepository->load($query->facilityId, $facility->planningYear);
        }

        $outgoingSecondedIds = [];
        $incomingSecondments = [];
        if ($this->secondmentLookup !== null) {
            foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($query->facilityId, $dateIso, $dateIso) as $outgoing) {
                $outgoingSecondedIds[$outgoing->staffId] = true;
            }
            $incomingSecondments = $this->secondmentLookup->findActiveForTargetFacilityInRange($query->facilityId, $dateIso, $dateIso);
        }

        /** @var array<string, bool> $scheduledStaffIds */
        $scheduledStaffIds = [];
        if ($snapshot !== null) {
            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber !== $isoWeek->week) {
                    continue;
                }
                $publishedWeek = $week->publishedAsWeekRecord();
                if ($publishedWeek === null) {
                    continue;
                }
                foreach ($publishedWeek->employeeRows as $row) {
                    $dayEntry = $row->days[$dayOfWeek] ?? null;
                    if ($dayEntry === null || $dayEntry->isFlextimeDay) {
                        continue;
                    }
                    if ($dayEntry->allPlannedBlocks() !== []) {
                        $scheduledStaffIds[$row->staffId->toString()] = true;
                    }
                }
            }
        }

        /** @var array<string, array{staff: StaffMemberRecord, effectiveAreaId: ?string, isEmployed: bool, isSpecialist: bool}> $staffMetaById */
        $staffMetaById = [];
        $staffInputs = [];

        if ($snapshot !== null) {
            foreach ($snapshot->staffMembers as $member) {
                $staffIdStr = $member->id->toString();
                $isEmployed = !isset($outgoingSecondedIds[$staffIdStr])
                    && $this->employmentResolver->isEmployedAndActiveOnDate($member, $targetDate);
                $isSpecialist = $this->employmentResolver->effectiveCountsAsQualifiedSpecialist($member);
                $effectiveAreaId = $member->areaId?->toString();

                $staffMetaById[$staffIdStr] = [
                    'staff' => $member,
                    'effectiveAreaId' => $effectiveAreaId,
                    'isEmployed' => $isEmployed,
                    'isSpecialist' => $isSpecialist,
                ];

                $staffInputs[] = new TeamPresenceStaffInput(
                    staffId: $staffIdStr,
                    areaId: $effectiveAreaId,
                    isSpecialist: $isSpecialist,
                    isEmployedOnDate: $isEmployed,
                    hasScheduledShiftOnDate: $isEmployed && isset($scheduledStaffIds[$staffIdStr]),
                );
            }
        }

        if ($incomingSecondments !== []) {
            /** @var array<string, list<StaffSecondmentRecord>> $incomingBySource */
            $incomingBySource = [];
            foreach ($incomingSecondments as $secondment) {
                $incomingBySource[$secondment->sourceFacilityId][] = $secondment;
            }

            foreach ($incomingBySource as $sourceFacilityIdStr => $secondments) {
                $sourceFacilityId = FacilityId::fromString($sourceFacilityIdStr);
                $sourceSnapshot = $this->workspaceRepository->load($sourceFacilityId, $isoWeek->year);
                if ($sourceSnapshot === null && (int) $targetDate->format('Y') !== $isoWeek->year) {
                    $sourceSnapshot = $this->workspaceRepository->load($sourceFacilityId, (int) $targetDate->format('Y'));
                }
                if ($sourceSnapshot === null) {
                    continue;
                }

                $sourceStaffById = [];
                foreach ($sourceSnapshot->staffMembers as $sourceMember) {
                    $sourceStaffById[$sourceMember->id->toString()] = $sourceMember;
                }

                foreach ($secondments as $secondment) {
                    $staffIdStr = $secondment->staffId;
                    if (isset($staffMetaById[$staffIdStr])) {
                        continue;
                    }
                    $sourceStaff = $sourceStaffById[$staffIdStr] ?? null;
                    if ($sourceStaff === null) {
                        continue;
                    }

                    $isEmployed = $this->employmentResolver->isEmployedAndActiveOnDate($sourceStaff, $targetDate);
                    $isSpecialist = $this->employmentResolver->effectiveCountsAsQualifiedSpecialist($sourceStaff);
                    $effectiveAreaId = $secondment->targetAreaId ?? $sourceStaff->areaId?->toString();

                    $staffMetaById[$staffIdStr] = [
                        'staff' => $sourceStaff,
                        'effectiveAreaId' => $effectiveAreaId,
                        'isEmployed' => $isEmployed,
                        'isSpecialist' => $isSpecialist,
                    ];

                    $staffInputs[] = new TeamPresenceStaffInput(
                        staffId: $staffIdStr,
                        areaId: $effectiveAreaId,
                        isSpecialist: $isSpecialist,
                        isEmployedOnDate: $isEmployed,
                        hasScheduledShiftOnDate: $isEmployed && isset($scheduledStaffIds[$staffIdStr]),
                    );
                }
            }
        }

        $utcTz = new \DateTimeZone('UTC');
        $rangeStart = new \DateTimeImmutable($dateIso.' 00:00:00', $utcTz);
        $records = $this->timeRecordRepository->findByFacilityInRange(
            $query->facilityId,
            $rangeStart->modify('-1 day'),
            $rangeStart,
        );

        $recordInputs = [];
        foreach ($records as $record) {
            $staffIdStr = $record->getStaffIdString();
            $meta = $staffMetaById[$staffIdStr] ?? null;
            $effectiveAreaId = $meta['effectiveAreaId'] ?? null;
            $isSpecialist = $meta['isSpecialist'] ?? false;

            $workDateIso = $record->getWorkDateIso();
            $physicalSegments = $record->getPhysicalSegments();
            $billedSegments = $record->getSegments();
            $openCapAt = null;
            if ($workDateIso === $todayIso) {
                $openCapAt = $now;
            } elseif (
                $workDateIso < $todayIso
                && $this->overnightPolicy->isActiveOvernightFromIntervals(
                    status: $record->getStatus(),
                    workDate: $record->getWorkDate(),
                    physicalSegments: $physicalSegments,
                    billedSegments: $billedSegments,
                    now: $now,
                )
            ) {
                $openCapAt = $now;
            }

            $recordInputs[] = new TeamPresenceRecordInput(
                staffId: $staffIdStr,
                areaId: $effectiveAreaId,
                isSpecialist: $isSpecialist,
                workIntervals: $physicalSegments,
                breakIntervals: $record->getPhysicalBreaks(),
                openSegmentCapAt: $openCapAt,
            );
        }

        $result = $this->calculator->calculate(
            dateIso: $dateIso,
            staffInputs: $staffInputs,
            recordInputs: $recordInputs,
            visibleAreas: $visibleAreas,
            qualification: $query->qualification,
            isAreaRestricted: $isAreaRestricted,
            now: $now,
        );

        return [
            'date' => $result['date'],
            'dateLabel' => $result['dateLabel'],
            'isToday' => $result['isToday'],
            'currentMinuteOfDay' => $result['currentMinuteOfDay'],
            'qualification' => $result['qualification'],
            'windowStartMinute' => $result['windowStartMinute'],
            'windowEndMinute' => $result['windowEndMinute'],
            'stepMinutes' => $result['stepMinutes'],
            'isAreaRestricted' => $result['isAreaRestricted'],
            'house' => $result['house']?->toArray(),
            'areas' => array_map(
                static fn (TeamPresenceChartSeries $series): array => $series->toArray(),
                $result['areas'],
            ),
        ];
    }

    private function resolveDateIso(?string $rawDate, string $todayIso): string
    {
        if ($rawDate === null || trim($rawDate) === '') {
            return $todayIso;
        }

        $trimmed = trim($rawDate);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $matches) !== 1) {
            throw new \InvalidArgumentException('Ungueltiges Datum (erwartet JJJJ-MM-TT).');
        }

        if (!checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            throw new \InvalidArgumentException('Ungueltiges Kalendersdatum.');
        }

        return $trimmed;
    }
}
