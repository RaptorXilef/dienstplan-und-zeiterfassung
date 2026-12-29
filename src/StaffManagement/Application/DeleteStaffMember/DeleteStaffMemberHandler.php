<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\DeleteStaffMember;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignaturePresenceLookupInterface;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\StaffManagement\Application\StaffMemberNotFoundException;

final readonly class DeleteStaffMemberHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?TimesheetSignaturePresenceLookupInterface $signaturePresenceLookup = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(DeleteStaffMemberCommand $command): void
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $found = false;
        $remainingStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $found = true;
                continue;
            }

            $remainingStaff[] = $member;
        }

        if (!$found) {
            throw StaffMemberNotFoundException::withId($command->staffId);
        }

        if ($this->signaturePresenceLookup?->hasAnySignatureForStaff($facility->id, $command->staffId) === true) {
            throw StaffHasSignedTimesheetsException::create();
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->deleteStaffMemberFromYear($facility->id, $facility->planningYear, $command->staffId);

            return;
        }

        $updatedWeeks = array_map(
            static fn (WeekScheduleRecord $week): WeekScheduleRecord => new WeekScheduleRecord(
                weekNumber: $week->weekNumber,
                facilityDayNotices: $week->facilityDayNotices,
                employeeRows: array_values(array_filter(
                    $week->employeeRows,
                    static fn (EmployeeWeekRecord $row): bool => !$row->staffId->equals($command->staffId),
                )),
                publishedAt: $week->publishedAt,
                publishedByUserId: $week->publishedByUserId,
                publishedSnapshot: $week->publishedSnapshot !== null
                    ? new PublishedWeekSnapshot(
                        facilityDayNotices: $week->publishedSnapshot->facilityDayNotices,
                        employeeRows: array_values(array_filter(
                            $week->publishedSnapshot->employeeRows,
                            static fn (EmployeeWeekRecord $row): bool => !$row->staffId->equals($command->staffId),
                        )),
                    )
                    : null,
            ),
            $snapshot->weeks,
        );

        $this->workspaceRepository->save(
            $snapshot
                ->withStaffMembers($remainingStaff)
                ->withWeeks($updatedWeeks),
        );
    }
}
