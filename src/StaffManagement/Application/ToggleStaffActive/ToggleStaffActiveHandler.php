<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ToggleStaffActive;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\StaffManagement\Application\StaffMemberNotFoundException;

final readonly class ToggleStaffActiveHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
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

        $toggled = null;
        $updatedStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $toggled = $member->withActive(!$member->isActive);
                $updatedStaff[] = $toggled;
            } else {
                $updatedStaff[] = $member;
            }
        }

        if ($toggled === null) {
            throw StaffMemberNotFoundException::withId($command->staffId);
        }

        $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaff));

        return $toggled;
    }
}
