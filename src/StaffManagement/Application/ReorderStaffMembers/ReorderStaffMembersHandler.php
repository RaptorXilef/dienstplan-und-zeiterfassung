<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ReorderStaffMembers;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\StaffManagement\Application\StaffMemberNotFoundException;

final readonly class ReorderStaffMembersHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    /**
     * @return list<StaffMemberRecord>
     */
    public function handle(ReorderStaffMembersCommand $command): array
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        /** @var array<string, StaffMemberRecord> $byId */
        $byId = [];
        foreach ($snapshot->staffMembers as $member) {
            $byId[$member->id->toString()] = $member;
        }

        $reordered = [];
        $handled = [];
        $sortOrder = 0;

        foreach ($command->orderedStaffIds as $staffId) {
            $key = $staffId->toString();
            if (!isset($byId[$key])) {
                throw StaffMemberNotFoundException::withId($staffId);
            }

            if (isset($handled[$key])) {
                continue;
            }

            $reordered[] = $this->withSortOrder($byId[$key], $sortOrder);
            $handled[$key] = true;
            ++$sortOrder;
        }

        foreach ($snapshot->staffMembers as $member) {
            $key = $member->id->toString();
            if (isset($handled[$key])) {
                continue;
            }

            $reordered[] = $this->withSortOrder($member, $sortOrder);
            ++$sortOrder;
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveStaffMembers($facility->id, $facility->planningYear, $reordered);
        } else {
            $this->workspaceRepository->save($snapshot->withStaffMembers($reordered));
        }

        return $reordered;
    }

    private function withSortOrder(StaffMemberRecord $member, int $sortOrder): StaffMemberRecord
    {
        return $member->withSortOrder($sortOrder);
    }
}
