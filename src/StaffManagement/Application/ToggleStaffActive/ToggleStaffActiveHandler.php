<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ToggleStaffActive;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\ClockInterface;
use App\StaffManagement\Application\StaffMemberNotFoundException;

final readonly class ToggleStaffActiveHandler
{
    private const string OPEN_ENDED_DEACTIVATION_TO_DATE = '9999-12-31';

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?ClockInterface $clock = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(ToggleStaffActiveCommand $command): StaffMemberRecord
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $today = ($this->clock?->today() ?? new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->setTime(0, 0, 0);
        $todayIso = $today->format('Y-m-d');

        $toggled = null;
        $updatedStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $nextIsActive = !$member->isActive;
                $nextInactivePeriods = $nextIsActive
                    ? $this->closeOpenDeactivationPeriods($member->inactivePeriods, $today, $todayIso)
                    : $this->appendOpenDeactivationPeriod($member, $todayIso);
                $toggled = $member->withActiveAndInactivePeriods($nextIsActive, $nextInactivePeriods);
                $updatedStaff[] = $toggled;
            } else {
                $updatedStaff[] = $member;
            }
        }

        if ($toggled === null) {
            throw StaffMemberNotFoundException::withId($command->staffId);
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveStaffMembers($facility->id, $facility->planningYear, $updatedStaff);
        } else {
            $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaff));
        }

        return $toggled;
    }

    /**
     * @return list<InactivePeriodRecord>
     */
    private function appendOpenDeactivationPeriod(StaffMemberRecord $member, string $todayIso): array
    {
        $periods = $member->inactivePeriods;
        foreach ($periods as $period) {
            if ($period->type === InactivePeriodType::Deaktiviert && $period->toDate === self::OPEN_ENDED_DEACTIVATION_TO_DATE) {
                return $periods;
            }
        }

        $effectiveFromIso = ($member->entryDate !== null && $member->entryDate > $todayIso)
            ? $member->entryDate
            : $todayIso;

        $periods[] = new InactivePeriodRecord(
            type: InactivePeriodType::Deaktiviert,
            fromDate: $effectiveFromIso,
            toDate: self::OPEN_ENDED_DEACTIVATION_TO_DATE,
            note: 'Inaktiv',
        );

        return $periods;
    }

    /**
     * @param list<InactivePeriodRecord> $periods
     *
     * @return list<InactivePeriodRecord>
     */
    private function closeOpenDeactivationPeriods(
        array $periods,
        \DateTimeImmutable $today,
        string $todayIso,
    ): array {
        $yesterdayIso = $today->modify('-1 day')->format('Y-m-d');
        $updated = [];

        foreach ($periods as $period) {
            if ($period->type === InactivePeriodType::Deaktiviert && $period->toDate === self::OPEN_ENDED_DEACTIVATION_TO_DATE) {
                if ($todayIso <= $period->fromDate) {
                    continue;
                }

                $updated[] = new InactivePeriodRecord(
                    type: InactivePeriodType::Deaktiviert,
                    fromDate: $period->fromDate,
                    toDate: $yesterdayIso,
                    note: $period->note,
                );
                continue;
            }

            $updated[] = $period;
        }

        return $updated;
    }
}
