<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\ChangeProposal;

use App\Contracts\Facility\FacilitySummary;

final readonly class ShiftChangeHubView
{
    /**
     * @param list<array{id: string, displayName: string, areaName: ?string, isOwn: bool, canEdit: bool, statusHint: ?string, isSickOnSelectedDate: bool}> $staffOptions
     * @param list<ShiftChangeProposalView>                                                                                                                $incomingForPartner
     * @param list<ShiftChangeProposalView>                                                                                                                $plannerQueue
     * @param list<ShiftChangeProposalView>                                                                                                                $ownProposals
     * @param list<ShiftChangeProposalView>                                                                                                                $historyProposals
     */
    public function __construct(
        public FacilitySummary $facility,
        public bool $isDatabaseMode,
        public bool $workspaceLoaded,
        public bool $isPlannerOrManager,
        public bool $hasLinkedStaff,
        public ?string $linkedStaffId,
        public ?string $linkedStaffName,
        public string $defaultDateIso,
        public int $defaultIsoYear,
        public int $defaultIsoWeek,
        public array $staffOptions,
        public array $incomingForPartner,
        public array $plannerQueue,
        public array $ownProposals,
        public array $historyProposals,
    ) {
    }
}
