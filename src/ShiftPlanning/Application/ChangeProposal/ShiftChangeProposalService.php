<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\ChangeProposal;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Application\MultiYearScheduleWorkspaceResolver;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalValidationInput;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalValidator;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class ShiftChangeProposalService
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ShiftChangeProposalRepositoryInterface $proposalRepository,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private ShiftChangeCoverageWarningFormatter $coverageWarningFormatter,
        private ShiftChangeProposalValidator $validator = new ShiftChangeProposalValidator(),
        private ShiftChangeApplier $applier = new ShiftChangeApplier(),
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function loadHub(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        ?string $selectedDateIso = null,
        bool $personalHomeOnly = false,
    ): ShiftChangeHubView {
        $facility = $this->requireFacility($facilityId);
        $defaultDate = $this->resolveDefaultWorkDate($selectedDateIso);
        $defaultWeek = IsoWeek::fromDate($defaultDate);
        $canApproveLead = !$personalHomeOnly && ($this->leadApprovalPolicy?->canActorApproveFacilityLeadRequest($actor, $facility->id) ?? false);
        $isPlannerOrManager = !$personalHomeOnly && ($this->policy->canEditAny($actor) || $canApproveLead);
        $linkedStaffId = $actor->getLinkedStaffId();

        $snapshot = $this->resolveSnapshotForYear($facility, $defaultWeek->year);
        if ($snapshot === null) {
            return new ShiftChangeHubView(
                facility: $facility,
                isDatabaseMode: true,
                workspaceLoaded: false,
                isPlannerOrManager: $isPlannerOrManager,
                hasLinkedStaff: $linkedStaffId !== null,
                linkedStaffId: $linkedStaffId?->toString(),
                linkedStaffName: null,
                defaultDateIso: $defaultDate->format('Y-m-d'),
                defaultIsoYear: $defaultWeek->year,
                defaultIsoWeek: $defaultWeek->week,
                staffOptions: [],
                incomingForPartner: [],
                plannerQueue: [],
                ownProposals: [],
                historyProposals: [],
            );
        }

        $areaNamesById = [];
        foreach ($snapshot->areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshot->staffMembers as $member) {
            $staffById[$member->id->toString()] = $member;
        }

        $linkedStaffName = $linkedStaffId !== null ? ($staffById[$linkedStaffId->toString()]->displayName ?? null) : null;

        $isEmployeeViewer = $personalHomeOnly || $actor->highestRole() === UserRole::Mitarbeiter;
        $isAreaRestrictedPlaner = !$personalHomeOnly && $actor->highestRole() === UserRole::Planer && $actor->getAllowedAreaIds() !== [];
        $staffOptions = [];
        foreach ($snapshot->staffMembers as $member) {
            if (!$member->isActive || !$member->isScheduledInRoster) {
                continue;
            }
            $isOwn = $this->policy->isOwnStaffRow($actor, $member);
            $canEdit = !$personalHomeOnly && $this->policy->canEditStaffRow($actor, $member);
            if ($isEmployeeViewer && !$facility->employeesCanViewTeamSchedule && !$isOwn) {
                continue;
            }
            if ($isAreaRestrictedPlaner && !$isOwn && !$canEdit) {
                continue;
            }
            $dayEntry = $this->findDayEntry($snapshot, $member->id, $defaultDate, publishedOnly: $isEmployeeViewer);
            $maskSensitive = $personalHomeOnly ? !$isOwn : $this->policy->shouldMaskSensitiveNote($actor, $member, $isOwn);
            $isSick = !$maskSensitive && $dayEntry !== null && $this->absenceCatalog->isSickLeaveNote($dayEntry->dayNote);
            $statusHint = null;
            if ($maskSensitive) {
                if ($dayEntry !== null && $this->absenceCatalog->isAbsenceNoteForColleagueMasking($dayEntry->dayNote)) {
                    $statusHint = ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
                } elseif ($dayEntry !== null && $dayEntry->block1 !== null) {
                    $statusHint = $this->formatDaySummary($dayEntry, true);
                }
            } else {
                if ($isSick) {
                    $statusHint = $dayEntry->dayNote ?? 'Krank';
                } elseif ($dayEntry !== null && $dayEntry->block1 !== null) {
                    $statusHint = $this->formatDaySummary($dayEntry, false);
                }
            }

            $staffOptions[] = [
                'id' => $member->id->toString(),
                'displayName' => ($isEmployeeViewer && !$isOwn) ? $member->publicScheduleName() : $member->displayName,
                'areaName' => $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                'isOwn' => $isOwn,
                'canEdit' => $canEdit,
                'statusHint' => $statusHint,
                'isSickOnSelectedDate' => $isSick,
            ];
        }

        $allProposals = $this->proposalRepository->findByFacility($facility->id);
        $incomingForPartner = [];
        $plannerQueue = [];
        $ownProposals = [];
        $historyProposals = [];

        foreach ($allProposals as $proposal) {
            $initiatorStaff = $staffById[$proposal->getInitiatorStaffIdString()] ?? null;
            $partnerStaff = $proposal->getPartnerStaffIdString() !== null
                ? ($staffById[$proposal->getPartnerStaffIdString()] ?? null)
                : null;

            $isInitiator = ($linkedStaffId !== null && $linkedStaffId->equals($proposal->getInitiatorStaffId()))
                || $actor->getActorUserId()->equals($proposal->getInitiatorUserId());
            $isPartner = $linkedStaffId !== null
                && $proposal->getPartnerStaffId() !== null
                && $linkedStaffId->equals($proposal->getPartnerStaffId());
            $requiresLead = $this->requiresLeadApprovalForProposal($facility->id, $proposal->getInitiatorStaffId(), $proposal->getPartnerStaffId());
            $canManage = !$personalHomeOnly && $this->canManageProposalForFacility($facility, $actor, $initiatorStaff, $partnerStaff, $requiresLead);
            $canViewInPlannerQueue = !$personalHomeOnly && ($canManage || ($requiresLead && $this->canManageProposal($actor, $initiatorStaff, $partnerStaff)));

            if (!$isInitiator && !$isPartner && !$canViewInPlannerQueue) {
                continue;
            }

            $view = $this->toProposalView(
                proposal: $proposal,
                actor: $actor,
                initiatorStaff: $initiatorStaff,
                partnerStaff: $partnerStaff,
                isInitiator: $isInitiator,
                isPartner: $isPartner,
                canManage: $canManage,
            );

            if ($view->canPartnerAccept) {
                $incomingForPartner[] = $view;
            }

            if ($proposal->getStatus()->isOpen() && $canViewInPlannerQueue) {
                $plannerQueue[] = $view;
            }

            if ($isInitiator) {
                $ownProposals[] = $view;
            }

            if (!$proposal->getStatus()->isOpen()) {
                $historyProposals[] = $view;
            }
        }

        return new ShiftChangeHubView(
            facility: $facility,
            isDatabaseMode: true,
            workspaceLoaded: true,
            isPlannerOrManager: $isPlannerOrManager,
            hasLinkedStaff: $linkedStaffId !== null,
            linkedStaffId: $linkedStaffId?->toString(),
            linkedStaffName: $linkedStaffName,
            defaultDateIso: $defaultDate->format('Y-m-d'),
            defaultIsoYear: $defaultWeek->year,
            defaultIsoWeek: $defaultWeek->week,
            staffOptions: $staffOptions,
            incomingForPartner: $incomingForPartner,
            plannerQueue: $plannerQueue,
            ownProposals: $ownProposals,
            historyProposals: $historyProposals,
        );
    }

    public function submitProposal(SubmitShiftChangeProposalCommand $command): ShiftChangeProposalEntity
    {
        $facility = $this->requireFacility($command->facilityId);
        $workDate = $this->parseWorkDate($command->workDateIso);
        $initiatorYear = IsoWeek::fromDate($workDate)->year;
        $snapshot = $this->requireSnapshot($facility, $initiatorYear);

        $partnerWorkDate = null;
        if ($command->type === ShiftChangeProposalType::ShiftSwap && $command->partnerWorkDateIso !== null && trim($command->partnerWorkDateIso) !== '') {
            $parsedPartnerDate = $this->parseWorkDate($command->partnerWorkDateIso);
            if ($parsedPartnerDate->format('Y-m-d') !== $workDate->format('Y-m-d')) {
                $partnerWorkDate = $parsedPartnerDate;
            }
        }
        $effectivePartnerDate = $partnerWorkDate ?? $workDate;
        $partnerYear = IsoWeek::fromDate($effectivePartnerDate)->year;
        $partnerSnapshot = ($command->type === ShiftChangeProposalType::ShiftSwap && $partnerYear !== $initiatorYear)
            ? $this->requireSnapshot($facility, $partnerYear)
            : $snapshot;

        $isPlannerOrManager = !$command->personalHomeOnly && $this->policy->canEditAny($command->actor);
        $linkedStaffId = $command->actor->getLinkedStaffId();

        if ($command->initiatorStaffId !== null) {
            $initiatorStaffId = $command->initiatorStaffId;
        } elseif ($linkedStaffId !== null) {
            $initiatorStaffId = $linkedStaffId;
        } else {
            throw new ScheduleInputValidationException('Es wurde kein Mitarbeiter ausgewaehlt und Ihr Benutzerkonto ist keinem Mitarbeiterprofil zugeordnet.');
        }

        $initiatorStaff = $this->findStaffById($snapshot, $initiatorStaffId);
        if ($initiatorStaff === null || !$initiatorStaff->isActive || !$initiatorStaff->isScheduledInRoster) {
            throw new ScheduleInputValidationException('Der ausgewaehlte Mitarbeiter wurde nicht gefunden, ist inaktiv oder nicht im Wochen-Dienstplan eingeplant.');
        }

        $isSelf = $linkedStaffId !== null && $linkedStaffId->equals($initiatorStaffId);
        if (!$isSelf) {
            if (!$isPlannerOrManager || !$this->policy->canEditStaffRow($command->actor, $initiatorStaff)) {
                throw new ScheduleAccessDeniedException('Sie duerfen keinen Diensttausch oder eine Vertretung fuer andere Mitarbeitende ausserhalb Ihrer Freigabe einreichen.');
            }
        }

        $partnerStaff = null;
        if ($command->partnerStaffId !== null) {
            $partnerStaff = $this->findStaffById($partnerSnapshot, $command->partnerStaffId)
                ?? $this->findStaffById($snapshot, $command->partnerStaffId);
            if ($partnerStaff === null || !$partnerStaff->isActive || !$partnerStaff->isScheduledInRoster) {
                throw new ScheduleInputValidationException('Der ausgewaehlte Kollege wurde nicht gefunden, ist inaktiv oder nicht im Wochen-Dienstplan eingeplant.');
            }
        }

        $proposedInitiatorRange = $this->parseOptionalTimeRange(
            $command->proposedInitiatorStartTime,
            $command->proposedInitiatorEndTime,
            'Gewuenschte Arbeitszeit (Initiator)',
        );
        $proposedPartnerRange = $this->parseOptionalTimeRange(
            $command->proposedPartnerStartTime,
            $command->proposedPartnerEndTime,
            'Vorgeschlagene Arbeitszeit (Tauschpartner)',
        );

        $initiatorRange1 = $proposedInitiatorRange ?? $this->parseRequiredTimeRange(
            $command->initiatorBlock1Start,
            $command->initiatorBlock1End,
            'Neue Zeit (Block 1)',
        );
        $initiatorRange2 = $this->parseOptionalTimeRange($command->initiatorBlock2Start, $command->initiatorBlock2End, 'Neue Zeit (Block 2)');

        $partnerRange1 = null;
        $partnerRange2 = null;
        if ($command->type === ShiftChangeProposalType::ShiftSwap) {
            $partnerRange1 = $proposedPartnerRange ?? $this->parseRequiredTimeRange(
                $command->partnerBlock1Start ?? '',
                $command->partnerBlock1End ?? '',
                'Neue Zeit Tauschpartner (Block 1)',
            );
            $partnerRange2 = $this->parseOptionalTimeRange($command->partnerBlock2Start, $command->partnerBlock2End, 'Neue Zeit Tauschpartner (Block 2)');
        }

        $readPublishedOnly = $command->personalHomeOnly || $command->actor->highestRole() === UserRole::Mitarbeiter;
        $partnerEntry = $partnerStaff !== null ? $this->findDayEntry($partnerSnapshot, $partnerStaff->id, $effectivePartnerDate, publishedOnly: $readPublishedOnly) : null;
        $initiatorEntry = $this->findDayEntry($snapshot, $initiatorStaff->id, $workDate, publishedOnly: $readPublishedOnly);

        $initiatorOriginalDurationMinutes = $this->calculateEntryNetMinutes($facility, $initiatorStaff, $initiatorEntry);
        $partnerOriginalDurationMinutes = $partnerStaff !== null
            ? $this->calculateEntryNetMinutes($facility, $partnerStaff, $partnerEntry)
            : null;

        $proposedInitiatorStartTime = $proposedInitiatorRange?->start->format();
        $proposedInitiatorEndTime = $proposedInitiatorRange?->end->format();
        $proposedPartnerStartTime = $proposedPartnerRange?->start->format();
        $proposedPartnerEndTime = $proposedPartnerRange?->end->format();

        $timeAdjustmentRequested = $command->type === ShiftChangeProposalType::ShiftSwap
            && ($proposedInitiatorRange !== null || $proposedPartnerRange !== null);
        if (!$timeAdjustmentRequested && $command->type === ShiftChangeProposalType::ShiftSwap && $command->adjustTimesEnabled) {
            $verbatimInitStart = $partnerEntry?->block1 !== null
                ? sprintf('%02d:%02d', $partnerEntry->block1->startHour, $partnerEntry->block1->startMinute)
                : null;
            $verbatimInitEnd = $partnerEntry?->block1 !== null
                ? sprintf('%02d:%02d', $partnerEntry->block1->endHour, $partnerEntry->block1->endMinute)
                : null;
            $verbatimPartnerStart = $initiatorEntry?->block1 !== null
                ? sprintf('%02d:%02d', $initiatorEntry->block1->startHour, $initiatorEntry->block1->startMinute)
                : null;
            $verbatimPartnerEnd = $initiatorEntry?->block1 !== null
                ? sprintf('%02d:%02d', $initiatorEntry->block1->endHour, $initiatorEntry->block1->endMinute)
                : null;

            $initDiffers = $verbatimInitStart !== null && ($initiatorRange1->start->format() !== $verbatimInitStart || $initiatorRange1->end->format() !== $verbatimInitEnd);
            $partnerDiffers = $verbatimPartnerStart !== null && ($partnerRange1->start->format() !== $verbatimPartnerStart || $partnerRange1->end->format() !== $verbatimPartnerEnd);

            if ($initDiffers || $partnerDiffers) {
                $timeAdjustmentRequested = true;
                $proposedInitiatorStartTime = $initiatorRange1->start->format();
                $proposedInitiatorEndTime = $initiatorRange1->end->format();
                $proposedPartnerStartTime = $partnerRange1->start->format();
                $proposedPartnerEndTime = $partnerRange1->end->format();
            }
        }

        $requiresLeadApproval = $this->requiresLeadApprovalForProposal($facility->id, $initiatorStaff->id, $partnerStaff?->id);
        $canManageThisProposal = !$command->personalHomeOnly && $this->canManageProposalForFacility($facility, $command->actor, $initiatorStaff, $partnerStaff);
        $applyDirectly = $command->applyImmediately
            && $command->type !== ShiftChangeProposalType::ShiftSwap
            && !$requiresLeadApproval;

        if ($applyDirectly && !$canManageThisProposal) {
            throw new ScheduleAccessDeniedException('Direkte Uebernahme erfordert Planungs- oder Leitungsberechtigung fuer die betroffenen Bereiche.');
        }

        try {
            $this->validator->validate(new ShiftChangeProposalValidationInput(
                type: $command->type,
                workDate: $workDate,
                initiatorStaffId: $initiatorStaff->id,
                partnerStaffId: $partnerStaff?->id,
                initiatorBlock1: $initiatorRange1,
                initiatorBlock2: $initiatorRange2,
                partnerBlock1: $partnerRange1,
                partnerBlock2: $partnerRange2,
                partnerExistingDayNote: $partnerEntry?->dayNote,
                submittedByPlannerOrManager: $canManageThisProposal,
                partnerWorkDate: $partnerWorkDate,
            ));
        } catch (\InvalidArgumentException $exception) {
            throw new ScheduleInputValidationException($exception->getMessage(), previous: $exception);
        }

        $initiatorBlock1 = $this->rangeToBlock($initiatorRange1);
        $initiatorBlock2 = $initiatorRange2 !== null ? $this->rangeToBlock($initiatorRange2) : null;
        $partnerBlock1 = $partnerRange1 !== null ? $this->rangeToBlock($partnerRange1) : null;
        $partnerBlock2 = $partnerRange2 !== null ? $this->rangeToBlock($partnerRange2) : null;

        $proposal = $this->runInTransaction(function () use (
            $facility,
            $command,
            $workDate,
            $initiatorStaff,
            $partnerStaff,
            $initiatorBlock1,
            $initiatorBlock2,
            $partnerBlock1,
            $partnerBlock2,
            $partnerWorkDate,
            $initiatorYear,
            $partnerYear,
            $initiatorEntry,
            $partnerEntry,
            $proposedInitiatorStartTime,
            $proposedInitiatorEndTime,
            $proposedPartnerStartTime,
            $proposedPartnerEndTime,
            $timeAdjustmentRequested,
            $initiatorOriginalDurationMinutes,
            $partnerOriginalDurationMinutes,
            $applyDirectly,
        ): ShiftChangeProposalEntity {
            $freshSnapshot = $this->requireSnapshot($facility, $initiatorYear);
            $freshPartnerSnapshot = ($command->type === ShiftChangeProposalType::ShiftSwap && $partnerYear !== $initiatorYear)
                ? $this->requireSnapshot($facility, $partnerYear)
                : null;

            // Validate live conflicts (active absences/sick leaves, outgoing secondments) and simulate resulting week(s)
            $applied = $this->applyProposalAcrossYears(
                facility: $facility,
                type: $command->type,
                workDate: $workDate,
                initiatorStaffId: $initiatorStaff->id,
                partnerStaffId: $partnerStaff?->id,
                initiatorBlock1: $initiatorBlock1,
                initiatorBlock2: $initiatorBlock2,
                partnerBlock1: $partnerBlock1,
                partnerBlock2: $partnerBlock2,
                partnerWorkDate: $partnerWorkDate,
                initiatorSnapshot: $freshSnapshot,
                partnerSnapshot: $freshPartnerSnapshot,
            );
            $coverageWarning = $applied['coverageWarning'];

            $now = $this->clock->now();
            $initialStatus = match ($command->type) {
                ShiftChangeProposalType::ShiftSwap => ShiftChangeProposalStatus::PendingPartner,
                ShiftChangeProposalType::ShiftAdjustment,
                ShiftChangeProposalType::SickCoverage,
                ShiftChangeProposalType::ShiftExtension => ShiftChangeProposalStatus::PendingApproval,
            };

            $proposal = new ShiftChangeProposalEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $facility->id,
                workDate: $workDate,
                type: $command->type,
                initialStatus: $initialStatus,
                initiatorStaffId: $initiatorStaff->id,
                initiatorUserId: $command->actor->getActorUserId(),
                partnerStaffId: $partnerStaff?->id,
                initiatorOriginalSummary: $this->formatDaySummary($initiatorEntry, false),
                initiatorProposedBlock1: $initiatorBlock1,
                initiatorProposedBlock2: $initiatorBlock2,
                partnerOriginalSummary: $partnerStaff !== null ? $this->formatDaySummary($partnerEntry, false) : null,
                partnerProposedBlock1: $partnerBlock1,
                partnerProposedBlock2: $partnerBlock2,
                reason: $command->reason,
                coverageWarningSummary: $coverageWarning,
                createdAt: $now,
                partnerWorkDate: $partnerWorkDate,
                proposedInitiatorStartTime: $proposedInitiatorStartTime,
                proposedInitiatorEndTime: $proposedInitiatorEndTime,
                proposedPartnerStartTime: $proposedPartnerStartTime,
                proposedPartnerEndTime: $proposedPartnerEndTime,
                timeAdjustmentRequested: $timeAdjustmentRequested,
                initiatorOriginalDurationMinutes: $initiatorOriginalDurationMinutes,
                partnerOriginalDurationMinutes: $partnerOriginalDurationMinutes,
            );

            if ($applyDirectly) {
                $proposal->approveByPlannerOrManager(
                    approverUserId: $command->actor->getActorUserId(),
                    approverDisplayName: $command->actor->getDisplayName(),
                    decidedAt: $now,
                    decisionReason: 'Direkt durch Planung/Leitung uebernommen',
                    updatedCoverageWarningSummary: $coverageWarning,
                );
                $this->persistChangedWeeks($freshSnapshot, $applied['initiatorSnapshot']);
                if ($applied['partnerSnapshot'] !== null && $freshPartnerSnapshot !== null) {
                    $this->persistChangedWeeks($freshPartnerSnapshot, $applied['partnerSnapshot']);
                }
            }

            $this->proposalRepository->save($proposal);
            $this->proposalRepository->flush();

            return $proposal;
        });

        if ($applyDirectly) {
            $this->runBestEffortPostCommit('shift_change.submit_direct.signature', function () use ($facility, $proposal, $command): void {
                $this->notifyChangedMonthsForProposal($facility->id, $proposal, $command->actor);
            });
        } else {
            $this->runBestEffortPostCommit('shift_change.submit.notify', function () use ($facility, $proposal, $initiatorStaff, $partnerStaff): void {
                $this->notifyOnProposalSubmitted($facility, $proposal, $initiatorStaff, $partnerStaff);
            });
        }

        return $proposal;
    }

    public function acceptAsPartner(
        FacilityId $facilityId,
        string $proposalId,
        AuthenticatedActorInterface $actor,
    ): ShiftChangeProposalEntity {
        $facility = $this->requireFacility($facilityId);

        /** @var array{proposal: ShiftChangeProposalEntity, requiresLeadApproval: bool, initiatorStaff: ?StaffMemberRecord} $outcome */
        $outcome = $this->runInTransaction(function () use ($facility, $proposalId, $actor): array {
            $proposal = $this->requireProposalForUpdate($facility->id, $proposalId);

            if ($proposal->getType() !== ShiftChangeProposalType::ShiftSwap) {
                throw new ScheduleInputValidationException('Nur Diensttausche koennen durch einen Tauschpartner bestaetigt werden.');
            }

            $linkedStaffId = $actor->getLinkedStaffId();
            $partnerStaffId = $proposal->getPartnerStaffId();
            if ($linkedStaffId === null || $partnerStaffId === null || !$linkedStaffId->equals($partnerStaffId)) {
                throw new ScheduleAccessDeniedException('Nur der angesprochene Tauschpartner darf diesem Diensttausch zustimmen.');
            }

            if ($proposal->getStatus() !== ShiftChangeProposalStatus::PendingPartner) {
                throw new ScheduleInputValidationException('Dieser Diensttausch wartet nicht mehr auf die Zustimmung des Tauschpartners.');
            }

            $initiatorYear = IsoWeek::fromDate($proposal->getWorkDate())->year;
            $effectivePartnerDate = $proposal->getPartnerWorkDate() ?? $proposal->getWorkDate();
            $partnerYear = IsoWeek::fromDate($effectivePartnerDate)->year;

            $snapshot = $this->requireSnapshot($facility, $initiatorYear);
            $partnerSnapshot = $partnerYear !== $initiatorYear
                ? $this->requireSnapshot($facility, $partnerYear)
                : null;

            $applied = $this->applyProposalAcrossYears(
                facility: $facility,
                type: $proposal->getType(),
                workDate: $proposal->getWorkDate(),
                initiatorStaffId: $proposal->getInitiatorStaffId(),
                partnerStaffId: $partnerStaffId,
                initiatorBlock1: $proposal->getInitiatorProposedBlock1(),
                initiatorBlock2: $proposal->getInitiatorProposedBlock2(),
                partnerBlock1: $proposal->getPartnerProposedBlock1(),
                partnerBlock2: $proposal->getPartnerProposedBlock2(),
                partnerWorkDate: $proposal->getPartnerWorkDate(),
                initiatorSnapshot: $snapshot,
                partnerSnapshot: $partnerSnapshot,
            );
            $coverageWarning = $applied['coverageWarning'];

            if ($this->requiresLeadApprovalForProposal($facility->id, $proposal->getInitiatorStaffId(), $partnerStaffId)) {
                $proposal->acceptByPartnerPendingApproval(
                    partnerUserId: $actor->getActorUserId(),
                    acceptedAt: $this->clock->now(),
                    updatedCoverageWarningSummary: $coverageWarning,
                );
                $this->proposalRepository->flush();

                return [
                    'proposal' => $proposal,
                    'requiresLeadApproval' => true,
                    'initiatorStaff' => $this->findStaffById($snapshot, $proposal->getInitiatorStaffId()),
                ];
            }

            $this->persistChangedWeeks($snapshot, $applied['initiatorSnapshot']);
            if ($applied['partnerSnapshot'] !== null && $partnerSnapshot !== null) {
                $this->persistChangedWeeks($partnerSnapshot, $applied['partnerSnapshot']);
            }
            $proposal->acceptByPartnerAndApprove(
                partnerUserId: $actor->getActorUserId(),
                partnerDisplayName: $actor->getDisplayName(),
                decidedAt: $this->clock->now(),
                updatedCoverageWarningSummary: $coverageWarning,
            );
            $this->proposalRepository->flush();

            return [
                'proposal' => $proposal,
                'requiresLeadApproval' => false,
                'initiatorStaff' => null,
            ];
        });

        $proposal = $outcome['proposal'];
        if ($outcome['requiresLeadApproval']) {
            $initiatorStaff = $outcome['initiatorStaff'];
            if ($initiatorStaff !== null) {
                $this->runBestEffortPostCommit('shift_change.accept_partner.lead_notify', function () use ($facility, $proposal, $initiatorStaff, $actor): void {
                    $this->notifyLeadApproversOnProposalSubmitted($facility, $proposal, $initiatorStaff, $actor->getActorUserId());
                });
            }

            return $proposal;
        }

        $this->runBestEffortPostCommit('shift_change.accept_partner.signature', function () use ($facility, $proposal, $actor): void {
            $this->notifyChangedMonthsForProposal($facility->id, $proposal, $actor);
        });
        $this->runBestEffortPostCommit('shift_change.accept_partner.notify', function () use ($facility, $proposal, $actor): void {
            $this->notifyOnProposalDecided($facility, $proposal, approved: true, deciderName: $actor->getDisplayName(), decisionReason: null);
        });

        return $proposal;
    }

    public function approveAsPlanner(
        FacilityId $facilityId,
        string $proposalId,
        AuthenticatedActorInterface $actor,
        ?string $decisionReason = null,
    ): ShiftChangeProposalEntity {
        $facility = $this->requireFacility($facilityId);

        /** @var array{proposal: ShiftChangeProposalEntity, requiresLeadApproval: bool} $outcome */
        $outcome = $this->runInTransaction(function () use ($facility, $proposalId, $actor, $decisionReason): array {
            $proposal = $this->requireProposalForUpdate($facility->id, $proposalId);

            if (!$proposal->getStatus()->isOpen()) {
                throw new ScheduleInputValidationException('Dieser Aenderungsvorschlag wurde bereits abgeschlossen.');
            }

            $initiatorYear = IsoWeek::fromDate($proposal->getWorkDate())->year;
            $effectivePartnerDate = $proposal->getPartnerWorkDate() ?? $proposal->getWorkDate();
            $partnerYear = IsoWeek::fromDate($effectivePartnerDate)->year;

            $snapshot = $this->requireSnapshot($facility, $initiatorYear);
            $partnerSnapshot = ($proposal->getType() === ShiftChangeProposalType::ShiftSwap && $partnerYear !== $initiatorYear)
                ? $this->requireSnapshot($facility, $partnerYear)
                : null;

            $initiatorStaff = $this->findStaffById($snapshot, $proposal->getInitiatorStaffId());
            $partnerStaff = null;
            if ($proposal->getPartnerStaffId() !== null) {
                $partnerStaff = ($partnerSnapshot !== null ? $this->findStaffById($partnerSnapshot, $proposal->getPartnerStaffId()) : null)
                    ?? $this->findStaffById($snapshot, $proposal->getPartnerStaffId());
            }

            $requiresLeadApproval = $this->requiresLeadApprovalForProposal($facility->id, $proposal->getInitiatorStaffId(), $proposal->getPartnerStaffId());
            if (!$this->canManageProposalForFacility($facility, $actor, $initiatorStaff, $partnerStaff)) {
                throw new ScheduleAccessDeniedException($requiresLeadApproval ? 'Schichtaenderungen der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber entschieden werden.' : 'Keine Planungs- oder Leitungsberechtigung fuer die betroffenen Mitarbeitenden/Bereiche.');
            }

            $applied = $this->applyProposalAcrossYears(
                facility: $facility,
                type: $proposal->getType(),
                workDate: $proposal->getWorkDate(),
                initiatorStaffId: $proposal->getInitiatorStaffId(),
                partnerStaffId: $proposal->getPartnerStaffId(),
                initiatorBlock1: $proposal->getInitiatorProposedBlock1(),
                initiatorBlock2: $proposal->getInitiatorProposedBlock2(),
                partnerBlock1: $proposal->getPartnerProposedBlock1(),
                partnerBlock2: $proposal->getPartnerProposedBlock2(),
                partnerWorkDate: $proposal->getPartnerWorkDate(),
                initiatorSnapshot: $snapshot,
                partnerSnapshot: $partnerSnapshot,
            );
            $coverageWarning = $applied['coverageWarning'];

            $this->persistChangedWeeks($snapshot, $applied['initiatorSnapshot']);
            if ($applied['partnerSnapshot'] !== null && $partnerSnapshot !== null) {
                $this->persistChangedWeeks($partnerSnapshot, $applied['partnerSnapshot']);
            }
            $proposal->approveByPlannerOrManager(
                approverUserId: $actor->getActorUserId(),
                approverDisplayName: $actor->getDisplayName(),
                decidedAt: $this->clock->now(),
                decisionReason: $decisionReason,
                updatedCoverageWarningSummary: $coverageWarning,
            );
            $this->proposalRepository->flush();

            return [
                'proposal' => $proposal,
                'requiresLeadApproval' => $requiresLeadApproval,
            ];
        });

        $proposal = $outcome['proposal'];
        $requiresLeadApproval = $outcome['requiresLeadApproval'];

        $this->runBestEffortPostCommit('shift_change.approve.signature', function () use ($facility, $proposal, $actor): void {
            $this->notifyChangedMonthsForProposal($facility->id, $proposal, $actor);
        });

        if ($requiresLeadApproval && $this->auditRecorder !== null) {
            $auditRecorder = $this->auditRecorder;
            $this->runBestEffortPostCommit('shift_change.approve.audit', function () use ($auditRecorder, $facility, $proposal, $actor, $decisionReason): void {
                $auditRecorder->recordAuditEvent(
                    actor: $actor,
                    action: 'lead_approval.request_approved',
                    targetType: 'shift_change_proposal',
                    targetId: $proposal->getId(),
                    metadata: [
                        'facility_id' => $facility->id->toString(),
                        'request_type' => 'shift_change_proposal',
                        'proposal_type' => $proposal->getType()->value,
                        'request_id' => $proposal->getId(),
                        'requester_staff_id' => $proposal->getInitiatorStaffIdString(),
                        'requester_user_id' => $proposal->getInitiatorUserId()->toString(),
                        'decision_reason' => $decisionReason,
                        'is_admin_override' => $actor->isSystemAdmin(),
                        'emergency_fallback_active' => $this->leadApprovalPolicy?->isEmergencyFallbackActive($facility->id) ?? false,
                    ],
                );
            });
        }

        $this->runBestEffortPostCommit('shift_change.approve.notify', function () use ($facility, $proposal, $actor, $decisionReason): void {
            $this->notifyOnProposalDecided($facility, $proposal, approved: true, deciderName: $actor->getDisplayName(), decisionReason: $decisionReason);
        });

        return $proposal;
    }

    public function rejectProposal(
        FacilityId $facilityId,
        string $proposalId,
        AuthenticatedActorInterface $actor,
        ?string $decisionReason = null,
        bool $personalHomeOnly = false,
    ): ShiftChangeProposalEntity {
        $facility = $this->requireFacility($facilityId);

        /** @var array{proposal: ShiftChangeProposalEntity, requiresLeadApproval: bool, isPartnerOnPendingSwap: bool} $outcome */
        $outcome = $this->runInTransaction(function () use ($facility, $proposalId, $actor, $decisionReason, $personalHomeOnly): array {
            $proposal = $this->requireProposalForUpdate($facility->id, $proposalId);

            if (!$proposal->getStatus()->isOpen()) {
                throw new ScheduleInputValidationException('Dieser Aenderungsvorschlag wurde bereits abgeschlossen.');
            }

            $snapshot = $this->requireSnapshot($facility, IsoWeek::fromDate($proposal->getWorkDate())->year);
            $initiatorStaff = $this->findStaffById($snapshot, $proposal->getInitiatorStaffId());
            $partnerStaff = $proposal->getPartnerStaffId() !== null
                ? $this->findStaffById($snapshot, $proposal->getPartnerStaffId())
                : null;

            $linkedStaffId = $actor->getLinkedStaffId();
            $isPartnerOnPendingSwap = $proposal->getType() === ShiftChangeProposalType::ShiftSwap
                && $proposal->getStatus() === ShiftChangeProposalStatus::PendingPartner
                && $linkedStaffId !== null
                && $proposal->getPartnerStaffId() !== null
                && $linkedStaffId->equals($proposal->getPartnerStaffId());

            $requiresLeadApproval = $this->requiresLeadApprovalForProposal($facility->id, $proposal->getInitiatorStaffId(), $proposal->getPartnerStaffId());
            if (!$isPartnerOnPendingSwap && ($personalHomeOnly || !$this->canManageProposalForFacility($facility, $actor, $initiatorStaff, $partnerStaff))) {
                throw new ScheduleAccessDeniedException($requiresLeadApproval ? 'Schichtaenderungen der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber entschieden werden.' : 'Keine Berechtigung zum Ablehnen dieses Aenderungsvorschlags.');
            }

            $proposal->reject(
                deciderUserId: $actor->getActorUserId(),
                deciderDisplayName: $actor->getDisplayName(),
                decidedAt: $this->clock->now(),
                decisionReason: $decisionReason,
            );
            $this->proposalRepository->flush();

            return [
                'proposal' => $proposal,
                'requiresLeadApproval' => $requiresLeadApproval,
                'isPartnerOnPendingSwap' => $isPartnerOnPendingSwap,
            ];
        });

        $proposal = $outcome['proposal'];

        if ($outcome['requiresLeadApproval'] && !$outcome['isPartnerOnPendingSwap'] && $this->auditRecorder !== null) {
            $auditRecorder = $this->auditRecorder;
            $this->runBestEffortPostCommit('shift_change.reject.audit', function () use ($auditRecorder, $facility, $proposal, $actor, $decisionReason): void {
                $auditRecorder->recordAuditEvent(
                    actor: $actor,
                    action: 'lead_approval.request_rejected',
                    targetType: 'shift_change_proposal',
                    targetId: $proposal->getId(),
                    metadata: [
                        'facility_id' => $facility->id->toString(),
                        'request_type' => 'shift_change_proposal',
                        'proposal_type' => $proposal->getType()->value,
                        'request_id' => $proposal->getId(),
                        'requester_staff_id' => $proposal->getInitiatorStaffIdString(),
                        'requester_user_id' => $proposal->getInitiatorUserId()->toString(),
                        'decision_reason' => $decisionReason,
                        'is_admin_override' => $actor->isSystemAdmin(),
                        'emergency_fallback_active' => $this->leadApprovalPolicy?->isEmergencyFallbackActive($facility->id) ?? false,
                    ],
                );
            });
        }

        $this->runBestEffortPostCommit('shift_change.reject.notify', function () use ($facility, $proposal, $actor, $decisionReason): void {
            $this->notifyOnProposalDecided($facility, $proposal, approved: false, deciderName: $actor->getDisplayName(), decisionReason: $decisionReason);
        });

        return $proposal;
    }

    public function cancelProposal(
        FacilityId $facilityId,
        string $proposalId,
        AuthenticatedActorInterface $actor,
    ): ShiftChangeProposalEntity {
        $facility = $this->requireFacility($facilityId);

        return $this->runInTransaction(function () use ($facility, $proposalId, $actor): ShiftChangeProposalEntity {
            $proposal = $this->requireProposalForUpdate($facility->id, $proposalId);

            if (!$proposal->getStatus()->isOpen()) {
                throw new ScheduleInputValidationException('Nur offene Aenderungsvorschlaege koennen zurueckgezogen werden.');
            }

            $linkedStaffId = $actor->getLinkedStaffId();
            $isInitiator = $actor->getActorUserId()->equals($proposal->getInitiatorUserId())
                || ($linkedStaffId !== null && $linkedStaffId->equals($proposal->getInitiatorStaffId()));

            if (!$isInitiator) {
                throw new ScheduleAccessDeniedException('Nur die einreichende Person darf diesen Vorschlag zurueckziehen.');
            }

            $proposal->cancel($this->clock->now());
            $this->proposalRepository->flush();

            return $proposal;
        });
    }

    private function requiresLeadApprovalForProposal(
        FacilityId $facilityId,
        StaffId $initiatorStaffId,
        ?StaffId $partnerStaffId,
    ): bool {
        if ($this->leadApprovalPolicy === null) {
            return false;
        }

        if ($this->leadApprovalPolicy->requiresLeadApprovalForStaff($facilityId, $initiatorStaffId)) {
            return true;
        }

        return $partnerStaffId !== null && $this->leadApprovalPolicy->requiresLeadApprovalForStaff($facilityId, $partnerStaffId);
    }

    private function canManageProposalForFacility(
        FacilitySummary $facility,
        AuthenticatedActorInterface $actor,
        ?StaffMemberRecord $initiatorStaff,
        ?StaffMemberRecord $partnerStaff,
        ?bool $requiresLead = null,
    ): bool {
        if ($initiatorStaff === null) {
            return false;
        }

        $effectiveRequiresLead = $requiresLead
            ?? $this->requiresLeadApprovalForProposal($facility->id, $initiatorStaff->id, $partnerStaff?->id);
        if ($effectiveRequiresLead) {
            return $this->leadApprovalPolicy?->canActorApproveFacilityLeadRequest($actor, $facility->id) ?? false;
        }

        return $this->canManageProposal($actor, $initiatorStaff, $partnerStaff);
    }

    private function canManageProposal(
        AuthenticatedActorInterface $actor,
        ?StaffMemberRecord $initiatorStaff,
        ?StaffMemberRecord $partnerStaff,
    ): bool {
        if (!$this->policy->canEditAny($actor) || $initiatorStaff === null) {
            return false;
        }

        if (!$this->policy->canEditStaffRow($actor, $initiatorStaff)) {
            return false;
        }

        if ($partnerStaff !== null && !$this->policy->canEditStaffRow($actor, $partnerStaff)) {
            return false;
        }

        return true;
    }

    private function toProposalView(
        ShiftChangeProposalEntity $proposal,
        AuthenticatedActorInterface $actor,
        ?StaffMemberRecord $initiatorStaff,
        ?StaffMemberRecord $partnerStaff,
        bool $isInitiator,
        bool $isPartner,
        bool $canManage,
    ): ShiftChangeProposalView {
        $isoWeek = IsoWeek::fromDate($proposal->getWorkDate());
        $maskInitiatorSensitive = $initiatorStaff !== null
            ? $this->policy->shouldMaskSensitiveNote($actor, $initiatorStaff, $isInitiator)
            : !$this->policy->canViewSensitive($actor);
        $maskPartnerSensitive = $partnerStaff !== null
            ? $this->policy->shouldMaskSensitiveNote($actor, $partnerStaff, $isPartner)
            : !$this->policy->canViewSensitive($actor);

        $initiatorOriginalSummary = $proposal->getInitiatorOriginalSummary();
        if ($maskInitiatorSensitive && $this->containsAbsenceOrSensitiveNote($initiatorOriginalSummary)) {
            $initiatorOriginalSummary = ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
        }

        $partnerOriginalSummary = $proposal->getPartnerOriginalSummary();
        if ($maskPartnerSensitive && $partnerOriginalSummary !== null && $this->containsAbsenceOrSensitiveNote($partnerOriginalSummary)) {
            $partnerOriginalSummary = ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
        }

        $canPartnerAccept = $proposal->getType() === ShiftChangeProposalType::ShiftSwap
            && $proposal->getStatus() === ShiftChangeProposalStatus::PendingPartner
            && $isPartner;

        $canPlannerApprove = $proposal->getStatus()->isOpen() && $canManage;
        $canReject = $proposal->getStatus()->isOpen() && ($canPartnerAccept || $canManage);
        $canCancel = $proposal->getStatus()->isOpen() && $isInitiator;

        $isEmployeeViewer = $actor->highestRole() === UserRole::Mitarbeiter;
        $initiatorName = $initiatorStaff === null
            ? 'Unbekannt'
            : (($isEmployeeViewer && !$isInitiator) ? $initiatorStaff->publicScheduleName() : $initiatorStaff->displayName);
        $partnerName = $partnerStaff === null
            ? null
            : (($isEmployeeViewer && !$isPartner) ? $partnerStaff->publicScheduleName() : $partnerStaff->displayName);

        return new ShiftChangeProposalView(
            id: $proposal->getId(),
            workDateIso: $proposal->getWorkDateIso(),
            workDateFormatted: $proposal->getWorkDate()->format('d.m.Y'),
            isoYear: $isoWeek->year,
            isoWeek: $isoWeek->week,
            type: $proposal->getType(),
            status: $proposal->getStatus(),
            initiatorStaffId: $proposal->getInitiatorStaffIdString(),
            initiatorName: $initiatorName,
            partnerStaffId: $proposal->getPartnerStaffIdString(),
            partnerName: $partnerName,
            initiatorOriginalSummary: $initiatorOriginalSummary,
            initiatorProposedSummary: $this->formatProposedBlocks(
                $proposal->getInitiatorProposedBlock1(),
                $proposal->getInitiatorProposedBlock2(),
            ),
            partnerOriginalSummary: $partnerOriginalSummary,
            partnerProposedSummary: $proposal->getPartnerProposedBlock1() !== null
                ? $this->formatProposedBlocks($proposal->getPartnerProposedBlock1(), $proposal->getPartnerProposedBlock2())
                : null,
            reason: $proposal->getReason(),
            coverageWarningSummary: $proposal->getCoverageWarningSummary(),
            approvedByDisplayName: $proposal->getApprovedByDisplayName(),
            decisionReason: $proposal->getDecisionReason(),
            decidedAtFormatted: $proposal->getDecidedAt()?->format('d.m.Y H:i'),
            createdAtFormatted: $proposal->getCreatedAt()->format('d.m.Y H:i'),
            canPartnerAccept: $canPartnerAccept,
            canPlannerApprove: $canPlannerApprove,
            canReject: $canReject,
            canCancel: $canCancel,
            partnerWorkDateIso: $proposal->getPartnerWorkDateIso(),
            partnerWorkDateFormatted: $proposal->getPartnerWorkDate()?->format('d.m.Y'),
            timeAdjustmentRequested: $proposal->hasTimeAdjustmentRequested(),
            proposedInitiatorStartTime: $proposal->getProposedInitiatorStartTime(),
            proposedInitiatorEndTime: $proposal->getProposedInitiatorEndTime(),
            proposedPartnerStartTime: $proposal->getProposedPartnerStartTime(),
            proposedPartnerEndTime: $proposal->getProposedPartnerEndTime(),
            initiatorOriginalDurationMinutes: $proposal->getInitiatorOriginalDurationMinutes(),
            partnerOriginalDurationMinutes: $proposal->getPartnerOriginalDurationMinutes(),
            durationDeltaMinutes: $proposal->getDurationDeltaMinutes(),
        );
    }

    private function notifyOnProposalSubmitted(
        FacilitySummary $facility,
        ShiftChangeProposalEntity $proposal,
        StaffMemberRecord $initiatorStaff,
        ?StaffMemberRecord $partnerStaff,
    ): void {
        if ($this->notificationDispatcher === null || $this->recipientLookup === null) {
            return;
        }

        $actionUrl = sprintf('/facilities/%s/schedule/changes', $facility->id->toString());
        $dateLabel = $proposal->getWorkDate()->format('d.m.Y');
        $partnerDateLabel = $proposal->getPartnerWorkDate()?->format('d.m.Y');
        $initiatorNew = $this->formatProposedBlocks($proposal->getInitiatorProposedBlock1(), $proposal->getInitiatorProposedBlock2());
        $reasonSuffix = $proposal->getReason() !== null ? sprintf(' Grund: %s', $proposal->getReason()) : '';

        if ($proposal->getType() === ShiftChangeProposalType::ShiftSwap && $partnerStaff !== null) {
            $partnerUserId = $this->recipientLookup->findUserIdForLinkedStaff($facility->id, $partnerStaff->id);
            if ($partnerUserId === null) {
                return;
            }

            $partnerNew = $proposal->getPartnerProposedBlock1() !== null
                ? $this->formatProposedBlocks($proposal->getPartnerProposedBlock1(), $proposal->getPartnerProposedBlock2())
                : '-';
            $dateText = ($partnerDateLabel !== null && $partnerDateLabel !== $dateLabel)
                ? sprintf('%s / %s', $dateLabel, $partnerDateLabel)
                : $dateLabel;
            $adjustmentTag = $proposal->hasTimeAdjustmentRequested() ? ' inkl. Zeitanpassung' : '';
            $safeInitSummaryForPartner = $this->containsAbsenceOrSensitiveNote($proposal->getInitiatorOriginalSummary())
                ? ScheduleViewPolicy::MASKED_ABSENCE_LABEL
                : $proposal->getInitiatorOriginalSummary();
            $safePartnerSummary = $proposal->getPartnerOriginalSummary() ?? 'Kein Dienst';
            if ($this->containsSensitiveNote($safePartnerSummary)) {
                $safePartnerSummary = ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
            }
            $adjustmentHint = $proposal->hasTimeAdjustmentRequested()
                ? sprintf(
                    ' (Zeitanpassung: %s %s -> %s, Sie %s -> %s)',
                    $initiatorStaff->publicScheduleName(),
                    $safeInitSummaryForPartner,
                    $initiatorNew,
                    $safePartnerSummary,
                    $partnerNew,
                )
                : '';

            $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                recipientUserId: $partnerUserId,
                facilityId: $facility->id,
                type: NotificationType::ShiftSwapRequested,
                title: sprintf('Neue Tauschanfrage%s (%s)', $adjustmentTag, $dateText),
                body: sprintf(
                    '%s moechte am %s tauschen: %s (%s) / Sie (%s).%s%s',
                    $initiatorStaff->publicScheduleName(),
                    $dateText,
                    $initiatorStaff->publicScheduleName(),
                    $initiatorNew,
                    $partnerNew,
                    $adjustmentHint,
                    $reasonSuffix,
                ),
                actionUrl: $actionUrl,
            ));

            return;
        }

        if ($proposal->getType() !== ShiftChangeProposalType::ShiftSwap) {
            if ($this->requiresLeadApprovalForProposal($facility->id, $proposal->getInitiatorStaffId(), $proposal->getPartnerStaffId())) {
                $this->notifyLeadApproversOnProposalSubmitted($facility, $proposal, $initiatorStaff, $proposal->getInitiatorUserId());

                return;
            }
        }

        if ($proposal->getType() === ShiftChangeProposalType::ShiftAdjustment) {
            $recipientIds = $this->recipientLookup->findPlannerAndLeitungUserIds($facility->id, $initiatorStaff->areaId);
            $items = [];
            foreach ($recipientIds as $recipientUserId) {
                if ($recipientUserId->equals($proposal->getInitiatorUserId())) {
                    continue;
                }
                $items[] = new NotificationDispatchItem(
                    recipientUserId: $recipientUserId,
                    facilityId: $facility->id,
                    type: NotificationType::ShiftAdjustmentRequested,
                    title: sprintf('Zeitanpassung angefragt (%s)', $dateLabel),
                    body: sprintf(
                        '%s beantragt fuer %s eine Zeitanpassung: %s -> %s.%s',
                        $initiatorStaff->displayName,
                        $dateLabel,
                        $proposal->getInitiatorOriginalSummary(),
                        $initiatorNew,
                        $reasonSuffix,
                    ),
                    actionUrl: $actionUrl,
                );
            }

            if ($items !== []) {
                $this->notificationDispatcher->dispatch(...$items);
            }
        }
    }

    private function notifyLeadApproversOnProposalSubmitted(
        FacilitySummary $facility,
        ShiftChangeProposalEntity $proposal,
        StaffMemberRecord $initiatorStaff,
        UserId $excludeUserId,
    ): void {
        if ($this->notificationDispatcher === null || $this->leadApprovalPolicy === null) {
            return;
        }

        $assignedApprovers = $this->leadApprovalPolicy->assignedApproverUserIds($facility->id);
        $isEmergencyFallback = $assignedApprovers === [];
        $recipientIds = $isEmergencyFallback
            ? $this->leadApprovalPolicy->emergencyFallbackAdminUserIds()
            : $this->mergeOptInAdmins($assignedApprovers);

        $actionUrl = sprintf('/facilities/%s/schedule/changes', $facility->id->toString());
        $dateLabel = $proposal->getWorkDate()->format('d.m.Y');
        $initiatorNew = $this->formatProposedBlocks($proposal->getInitiatorProposedBlock1(), $proposal->getInitiatorProposedBlock2());
        $reasonSuffix = $proposal->getReason() !== null ? sprintf(' Grund: %s', $proposal->getReason()) : '';
        $fallbackSuffix = $isEmergencyFallback
            ? ' Hinweis: Aktuell ist kein aktiver Freigeber zugewiesen (Notfall-Fallback).'
            : '';

        $items = [];
        foreach ($recipientIds as $recipientUserId) {
            if ($recipientUserId->equals($excludeUserId)) {
                continue;
            }

            $items[] = new NotificationDispatchItem(
                recipientUserId: $recipientUserId,
                facilityId: $facility->id,
                type: $isEmergencyFallback ? NotificationType::LeadApprovalEmergencyFallback : NotificationType::ShiftAdjustmentRequested,
                title: sprintf('Leitungs-%s angefragt (%s)', $proposal->getType()->label(), $dateLabel),
                body: sprintf(
                    '%s (Einrichtungsleitung) beantragt fuer %s eine %s: %s -> %s.%s%s',
                    $initiatorStaff->displayName,
                    $dateLabel,
                    $proposal->getType()->label(),
                    $proposal->getInitiatorOriginalSummary(),
                    $initiatorNew,
                    $reasonSuffix,
                    $fallbackSuffix,
                ),
                actionUrl: $actionUrl,
            );
        }

        if ($items !== []) {
            $this->notificationDispatcher->dispatch(...$items);
        }
    }

    /**
     * @param list<UserId> $recipients
     *
     * @return list<UserId>
     */
    private function mergeOptInAdmins(array $recipients): array
    {
        $merged = [];
        foreach ($recipients as $userId) {
            $merged[$userId->toString()] = $userId;
        }

        if ($this->recipientLookup === null) {
            return array_values($merged);
        }

        foreach ($this->recipientLookup->findOptInAdminUserIds() as $adminUserId) {
            $merged[$adminUserId->toString()] = $adminUserId;
        }

        return array_values($merged);
    }

    private function notifyOnProposalDecided(
        FacilitySummary $facility,
        ShiftChangeProposalEntity $proposal,
        bool $approved,
        string $deciderName,
        ?string $decisionReason,
    ): void {
        if ($this->notificationDispatcher === null) {
            return;
        }

        /** @var array<string, UserId> $recipientIds */
        $recipientIds = [];
        $initiatorUserId = $proposal->getInitiatorUserId();
        $recipientIds[$initiatorUserId->toString()] = $initiatorUserId;

        if ($this->recipientLookup !== null) {
            $linkedInitiatorUserId = $this->recipientLookup->findUserIdForLinkedStaff($facility->id, $proposal->getInitiatorStaffId());
            if ($linkedInitiatorUserId !== null) {
                $recipientIds[$linkedInitiatorUserId->toString()] = $linkedInitiatorUserId;
            }
        }

        $actionUrl = sprintf('/facilities/%s/schedule/changes', $facility->id->toString());
        $dateLabel = $proposal->getWorkDate()->format('d.m.Y');
        $partnerDateLabel = $proposal->getPartnerWorkDate()?->format('d.m.Y');
        $dateText = ($partnerDateLabel !== null && $partnerDateLabel !== $dateLabel)
            ? sprintf('%s / %s', $dateLabel, $partnerDateLabel)
            : $dateLabel;

        $initiatorNew = $this->formatProposedBlocks($proposal->getInitiatorProposedBlock1(), $proposal->getInitiatorProposedBlock2());
        $partnerNew = $proposal->getPartnerProposedBlock1() !== null
            ? $this->formatProposedBlocks($proposal->getPartnerProposedBlock1(), $proposal->getPartnerProposedBlock2())
            : null;
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $reasonSuffix = $trimmedReason !== '' ? sprintf(' Grund: %s', $trimmedReason) : '';

        if ($proposal->getType() === ShiftChangeProposalType::ShiftSwap) {
            $type = $approved ? NotificationType::ShiftSwapApproved : NotificationType::ShiftSwapRejected;
            $adjustmentTag = $proposal->hasTimeAdjustmentRequested() ? ' inkl. Zeitanpassung' : '';
            $title = $approved
                ? sprintf('Diensttausch%s angenommen (%s)', $adjustmentTag, $dateText)
                : sprintf('Diensttausch%s abgelehnt (%s)', $adjustmentTag, $dateText);
            $timesSummary = $partnerNew !== null
                ? sprintf('Zeiten: Sie %s, Tauschpartner %s', $initiatorNew, $partnerNew)
                : sprintf('Neue Zeit: %s', $initiatorNew);
            $body = sprintf(
                '%s hat Ihren Diensttausch%s fuer %s %s. %s.%s',
                $deciderName,
                $adjustmentTag,
                $dateText,
                $approved ? 'angenommen' : 'abgelehnt',
                $timesSummary,
                $reasonSuffix,
            );
        } else {
            $type = $approved ? NotificationType::ShiftAdjustmentApproved : NotificationType::ShiftAdjustmentRejected;
            $title = $approved
                ? sprintf('%s genehmigt (%s)', $proposal->getType()->label(), $dateLabel)
                : sprintf('%s abgelehnt (%s)', $proposal->getType()->label(), $dateLabel);
            $safeOriginalSummary = ($proposal->getType() === ShiftChangeProposalType::SickCoverage || $this->containsSensitiveNote($proposal->getInitiatorOriginalSummary()))
                ? ScheduleViewPolicy::MASKED_ABSENCE_LABEL
                : $proposal->getInitiatorOriginalSummary();
            $body = sprintf(
                '%s hat Ihre %s fuer %s (%s -> %s) %s.%s',
                $deciderName,
                $proposal->getType()->label(),
                $dateLabel,
                $safeOriginalSummary,
                $initiatorNew,
                $approved ? 'genehmigt' : 'abgelehnt',
                $reasonSuffix,
            );
        }

        $items = [];
        foreach ($recipientIds as $recipientUserId) {
            $items[] = new NotificationDispatchItem(
                recipientUserId: $recipientUserId,
                facilityId: $facility->id,
                type: $type,
                title: $title,
                body: $body,
                actionUrl: $actionUrl,
            );
        }

        $this->notificationDispatcher->dispatch(...$items);
    }

    private function containsSensitiveNote(string $summary): bool
    {
        if ($this->absenceCatalog->isSensitiveHealthNote($summary)) {
            return true;
        }

        foreach (explode('/', $summary) as $part) {
            if ($this->absenceCatalog->isSensitiveHealthNote(trim($part))) {
                return true;
            }
        }

        return false;
    }

    private function containsAbsenceOrSensitiveNote(string $summary): bool
    {
        if ($this->absenceCatalog->isAbsenceNoteForColleagueMasking($summary)) {
            return true;
        }

        foreach (explode('/', $summary) as $part) {
            if ($this->absenceCatalog->isAbsenceNoteForColleagueMasking(trim($part))) {
                return true;
            }
        }

        return false;
    }

    private function requireFacility(FacilityId $facilityId): FacilitySummary
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($facilityId);
        }

        return $facility;
    }

    private function requireSnapshot(FacilitySummary $facility, ?int $targetYear = null): WorkspaceSnapshot
    {
        $resolvedYear = $targetYear ?? $facility->planningYear;
        $snapshot = $this->resolveSnapshotForYear($facility, $resolvedYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $resolvedYear);
        }

        return $snapshot;
    }

    private function resolveSnapshotForYear(FacilitySummary $facility, int $year): ?WorkspaceSnapshot
    {
        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        $resolver = new MultiYearScheduleWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $resolved = $resolver->resolveForWeek(
            facility: $facility,
            areas: $areas,
            isoWeek: new IsoWeek($year, 1),
            currentCalendarYear: (int) $this->clock->now()->format('Y'),
        );

        return $resolved['snapshot'] ?? null;
    }

    private function requireProposalForUpdate(FacilityId $facilityId, string $proposalId): ShiftChangeProposalEntity
    {
        $proposal = $this->proposalRepository->findByIdForUpdate($facilityId, $proposalId);
        if ($proposal === null) {
            throw new ShiftChangeNotFoundException('Aenderungsvorschlag wurde nicht gefunden.');
        }

        return $proposal;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function runInTransaction(callable $callback): mixed
    {
        if ($this->entityManager === null) {
            return $callback();
        }

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $callback();
            $this->entityManager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    private function persistChangedWeeks(WorkspaceSnapshot $before, WorkspaceSnapshot $after): void
    {
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter === null) {
            $this->workspaceRepository->save($after);

            return;
        }

        /** @var array<int, WeekScheduleRecord> $beforeByNumber */
        $beforeByNumber = [];
        foreach ($before->weeks as $week) {
            $beforeByNumber[$week->weekNumber] = $week;
        }

        /** @var array<int, WeekScheduleRecord> $afterByNumber */
        $afterByNumber = [];
        /** @var list<WeekScheduleRecord> $weeksToSave */
        $weeksToSave = [];
        foreach ($after->weeks as $week) {
            $afterByNumber[$week->weekNumber] = $week;
            if (!isset($beforeByNumber[$week->weekNumber]) || $beforeByNumber[$week->weekNumber] != $week) {
                $weeksToSave[] = $week;
            }
        }

        if ($weeksToSave !== []) {
            $scopedWriter->saveWeeks($after->facilityId, $after->planningYear, $weeksToSave);
        }

        foreach (array_keys($beforeByNumber) as $weekNumber) {
            if (!isset($afterByNumber[$weekNumber])) {
                $scopedWriter->deleteWeek($after->facilityId, $after->planningYear, $weekNumber);
            }
        }
    }

    /**
     * @param callable(): void $callback
     */
    private function runBestEffortPostCommit(string $context, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $exception) {
            $this->logger?->error('Post-commit hook "{context}" failed: {message}', [
                'context' => $context,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function findStaffById(WorkspaceSnapshot $snapshot, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    private function findDayEntry(
        WorkspaceSnapshot $snapshot,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
        bool $publishedOnly = false,
    ): ?DayEntryRecord {
        $isoWeek = IsoWeek::fromDate($workDate);
        if ($isoWeek->year !== $snapshot->planningYear) {
            return null;
        }

        $dayOfWeek = (int) $workDate->format('N');
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber !== $isoWeek->week) {
                continue;
            }

            $effectiveWeek = $publishedOnly ? $week->publishedAsWeekRecord() : $week;
            if ($effectiveWeek === null) {
                return null;
            }

            foreach ($effectiveWeek->employeeRows as $row) {
                if ($row->staffId->equals($staffId)) {
                    return $row->days[$dayOfWeek] ?? null;
                }
            }
        }

        return null;
    }

    private function formatDaySummary(?DayEntryRecord $entry, bool $maskSensitive): string
    {
        if ($entry === null) {
            return 'Kein Dienst';
        }

        $parts = [];
        if ($entry->block1 !== null) {
            $parts[] = $this->formatBlock($entry->block1);
        }
        if ($entry->block2 !== null) {
            $parts[] = $this->formatBlock($entry->block2);
        }
        if ($entry->dayNote !== null && trim($entry->dayNote) !== '') {
            if ($maskSensitive && $this->absenceCatalog->isAbsenceNoteForColleagueMasking($entry->dayNote)) {
                $parts[] = ScheduleViewPolicy::MASKED_ABSENCE_LABEL;
            } else {
                $parts[] = $entry->dayNote;
            }
        }

        return $parts !== [] ? implode(' / ', $parts) : 'Kein Dienst';
    }

    private function formatProposedBlocks(ShiftBlockRecord $block1, ?ShiftBlockRecord $block2): string
    {
        if ($block2 === null) {
            return $this->formatBlock($block1);
        }

        return $this->formatBlock($block1).' + '.$this->formatBlock($block2);
    }

    private function formatBlock(ShiftBlockRecord $block): string
    {
        return sprintf('%02d:%02d-%02d:%02d', $block->startHour, $block->startMinute, $block->endHour, $block->endMinute);
    }

    private function parseWorkDate(string $rawDate): \DateTimeImmutable
    {
        $trimmed = trim($rawDate);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $trimmed) {
            throw new ScheduleInputValidationException('Ungueltiges Datum (erwartet JJJJ-MM-TT).');
        }

        $isoWeek = IsoWeek::fromDate($date);
        if ($isoWeek->year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $isoWeek->year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new ScheduleInputValidationException(sprintf('Das gewaehlte Datum liegt ausserhalb des unterstuetzten Bereichs (%d-%d).', WorkspaceSnapshot::MIN_PLANNING_YEAR, WorkspaceSnapshot::MAX_PLANNING_YEAR));
        }

        return $date;
    }

    private function resolveDefaultWorkDate(?string $selectedDateIso): \DateTimeImmutable
    {
        if ($selectedDateIso !== null && trim($selectedDateIso) !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($selectedDateIso), new \DateTimeZone('UTC'));
            if ($parsed !== false && $parsed->format('Y-m-d') === trim($selectedDateIso)) {
                $isoYear = IsoWeek::fromDate($parsed)->year;
                if ($isoYear >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $isoYear <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                    return $parsed;
                }
            }
        }

        $today = $this->clock->now()->setTime(0, 0, 0);
        $dow = (int) $today->format('N');
        if ($dow <= 5) {
            return $today;
        }

        return $today->modify('next monday');
    }

    private function parseRequiredTimeRange(string $startRaw, string $endRaw, string $label): TimeRange
    {
        $startTrimmed = trim($startRaw);
        $endTrimmed = trim($endRaw);
        if ($startTrimmed === '' || $endTrimmed === '') {
            throw new ScheduleInputValidationException(sprintf('%s: Start- und Enduhrzeit (HH:MM) sind erforderlich.', $label));
        }

        try {
            return new TimeRange(TimeOfDay::fromString($startTrimmed), TimeOfDay::fromString($endTrimmed));
        } catch (\InvalidArgumentException $exception) {
            throw new ScheduleInputValidationException(sprintf('%s: %s', $label, $exception->getMessage()), previous: $exception);
        }
    }

    private function parseOptionalTimeRange(?string $startRaw, ?string $endRaw, string $label): ?TimeRange
    {
        $startTrimmed = $startRaw !== null ? trim($startRaw) : '';
        $endTrimmed = $endRaw !== null ? trim($endRaw) : '';

        if ($startTrimmed === '' && $endTrimmed === '') {
            return null;
        }

        return $this->parseRequiredTimeRange($startTrimmed, $endTrimmed, $label);
    }

    private function rangeToBlock(TimeRange $range): ShiftBlockRecord
    {
        return new ShiftBlockRecord(
            startHour: $range->start->hour,
            startMinute: $range->start->minute,
            endHour: $range->end->hour,
            endMinute: $range->end->minute,
        );
    }

    private function calculateEntryNetMinutes(
        FacilitySummary $facility,
        StaffMemberRecord $staff,
        ?DayEntryRecord $entry,
    ): ?int {
        if ($entry === null || $entry->block1 === null) {
            return null;
        }

        $range1 = $this->blockToTimeRange($entry->block1);
        if ($range1 === null) {
            return null;
        }

        $range2 = $entry->block2 !== null ? $this->blockToTimeRange($entry->block2) : null;
        $additionalRanges = [];
        foreach ($entry->additionalBlocks as $extra) {
            $extraRange = $this->blockToTimeRange($extra);
            if ($extraRange !== null) {
                $additionalRanges[] = $extraRange;
            }
        }

        $grossMinutes = $range1->duration()->value + ($range2?->duration()->value ?? 0);
        foreach ($additionalRanges as $extraRange) {
            $grossMinutes += $extraRange->duration()->value;
        }

        $breakMode = match ($facility->breakCalculationSetting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };

        $breakCalculator = new BreakCalculator($this->absenceCatalog);
        $breakResult = $breakCalculator->calculate(
            firstBlock: $range1,
            secondBlock: $range2,
            isYouth: $staff->isMinor,
            mode: $breakMode,
            note: $entry->dayNote,
            facilityDayInfo: null,
            manualCorrection: new Minutes($entry->manualBreakCorrectionMinutes),
            additionalBlocks: $additionalRanges,
        );

        return max(0, $grossMinutes - $breakResult->totalBreak->value);
    }

    private function blockToTimeRange(ShiftBlockRecord $block): ?TimeRange
    {
        $start = new TimeOfDay($block->startHour, $block->startMinute);
        $end = new TimeOfDay($block->endHour, $block->endMinute);
        if (!$end->isAfter($start)) {
            return null;
        }

        return new TimeRange($start, $end);
    }

    /**
     * Validates live absences/secondments and applies a shift change proposal cleanly,
     * supporting cross-year ShiftSwaps across two separate planning-year WorkspaceSnapshots.
     *
     * @return array{
     *     initiatorSnapshot: WorkspaceSnapshot,
     *     partnerSnapshot: ?WorkspaceSnapshot,
     *     coverageWarning: ?string,
     * }
     */
    private function applyProposalAcrossYears(
        FacilitySummary $facility,
        ShiftChangeProposalType $type,
        \DateTimeImmutable $workDate,
        StaffId $initiatorStaffId,
        ?StaffId $partnerStaffId,
        ShiftBlockRecord $initiatorBlock1,
        ?ShiftBlockRecord $initiatorBlock2,
        ?ShiftBlockRecord $partnerBlock1,
        ?ShiftBlockRecord $partnerBlock2,
        ?\DateTimeImmutable $partnerWorkDate,
        WorkspaceSnapshot $initiatorSnapshot,
        ?WorkspaceSnapshot $partnerSnapshot,
    ): array {
        $effectivePartnerDate = $partnerWorkDate ?? $workDate;
        $resolvedPartnerSnapshot = $partnerSnapshot ?? $initiatorSnapshot;

        $this->assertNoLiveConflictForDate($facility->id, $initiatorSnapshot, $initiatorStaffId, $workDate, 'Initiator');
        if ($type === ShiftChangeProposalType::ShiftSwap && $partnerStaffId !== null) {
            $this->assertNoLiveConflictForDate($facility->id, $resolvedPartnerSnapshot, $partnerStaffId, $effectivePartnerDate, 'Tauschpartner');
        }

        try {
            if ($type === ShiftChangeProposalType::ShiftSwap && $partnerSnapshot !== null) {
                if ($partnerStaffId === null || $partnerBlock1 === null) {
                    throw new \InvalidArgumentException('Ein Diensttausch benoetigt Tauschpartner und dessen neue Dienstzeiten.');
                }

                $updatedInitiator = $this->applier->applySingle(
                    snapshot: $initiatorSnapshot,
                    workDate: $workDate,
                    staffId: $initiatorStaffId,
                    block1: $initiatorBlock1,
                    block2: $initiatorBlock2,
                );
                $updatedPartner = $this->applier->applySingle(
                    snapshot: $partnerSnapshot,
                    workDate: $effectivePartnerDate,
                    staffId: $partnerStaffId,
                    block1: $partnerBlock1,
                    block2: $partnerBlock2,
                );

                $warningParts = array_values(array_filter([
                    $this->coverageWarningFormatter->evaluateWarningForDate($updatedInitiator, $workDate),
                    $this->coverageWarningFormatter->evaluateWarningForDate($updatedPartner, $effectivePartnerDate),
                ], static fn (?string $w): bool => $w !== null && $w !== ''));

                return [
                    'initiatorSnapshot' => $updatedInitiator,
                    'partnerSnapshot' => $updatedPartner,
                    'coverageWarning' => $warningParts !== [] ? implode(' | ', array_unique($warningParts)) : null,
                ];
            }

            $updatedSnapshot = $this->applier->apply(
                snapshot: $initiatorSnapshot,
                type: $type,
                workDate: $workDate,
                initiatorStaffId: $initiatorStaffId,
                partnerStaffId: $partnerStaffId,
                initiatorBlock1: $initiatorBlock1,
                initiatorBlock2: $initiatorBlock2,
                partnerBlock1: $partnerBlock1,
                partnerBlock2: $partnerBlock2,
                partnerWorkDate: $partnerWorkDate,
            );

            $warningParts = [];
            $primaryWarning = $this->coverageWarningFormatter->evaluateWarningForDate($updatedSnapshot, $workDate);
            if ($primaryWarning !== null && $primaryWarning !== '') {
                $warningParts[] = $primaryWarning;
            }
            if ($type === ShiftChangeProposalType::ShiftSwap && $partnerWorkDate !== null) {
                $partnerWarning = $this->coverageWarningFormatter->evaluateWarningForDate($updatedSnapshot, $partnerWorkDate);
                if ($partnerWarning !== null && $partnerWarning !== '') {
                    $warningParts[] = $partnerWarning;
                }
            }

            return [
                'initiatorSnapshot' => $updatedSnapshot,
                'partnerSnapshot' => null,
                'coverageWarning' => $warningParts !== [] ? implode(' | ', array_unique($warningParts)) : null,
            ];
        } catch (\InvalidArgumentException $exception) {
            throw new ScheduleInputValidationException($exception->getMessage(), previous: $exception);
        }
    }

    private function assertNoLiveConflictForDate(
        FacilityId $facilityId,
        WorkspaceSnapshot $snapshot,
        StaffId $staffId,
        \DateTimeImmutable $date,
        string $roleLabel,
    ): void {
        $dateIso = $date->format('Y-m-d');
        if ($this->secondmentLookup !== null) {
            foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($facilityId, $dateIso, $dateIso) as $sec) {
                if ($sec->staffId === $staffId->toString() && $sec->coversDate($dateIso)) {
                    throw new ScheduleInputValidationException(sprintf('Schichtaenderung nicht moeglich: %s ist am %s an eine andere Einrichtung abgeordnet.', $roleLabel, $date->format('d.m.Y')));
                }
            }
        }

        $entry = $this->findDayEntry($snapshot, $staffId, $date, publishedOnly: false);
        if ($entry !== null && $entry->dayNote !== null) {
            $category = $this->absenceCatalog->classify($entry->dayNote);
            if (
                $this->absenceCatalog->isSickLeaveNote($entry->dayNote)
                || in_array($category, [AbsenceCategory::FullPaid, AbsenceCategory::UnpaidNoTargetReduction, AbsenceCategory::NonWorkingDayTargetReduction], true)
            ) {
                throw new ScheduleInputValidationException(sprintf('Schichtaenderung nicht moeglich: Fuer %s liegt am %s eine aktive Abwesenheit/Krankmeldung vor.', $roleLabel, $date->format('d.m.Y')));
            }
        }
    }

    private function notifyChangedMonthsForProposal(
        FacilityId $facilityId,
        ShiftChangeProposalEntity $proposal,
        AuthenticatedActorInterface $actor,
    ): void {
        if ($this->signatureChangeNotifier === null) {
            return;
        }

        /** @var array<string, array{staffId: StaffId, year: int, month: int}> $targets */
        $targets = [];
        $workDate = $proposal->getWorkDate();
        $initY = (int) $workDate->format('Y');
        $initM = (int) $workDate->format('n');
        $targets[sprintf('%s:%04d-%02d', $proposal->getInitiatorStaffIdString(), $initY, $initM)] = [
            'staffId' => $proposal->getInitiatorStaffId(),
            'year' => $initY,
            'month' => $initM,
        ];

        if ($proposal->getType() === ShiftChangeProposalType::ShiftSwap && $proposal->getPartnerStaffId() !== null) {
            $partnerDate = $proposal->getPartnerWorkDate() ?? $workDate;
            $partY = (int) $partnerDate->format('Y');
            $partM = (int) $partnerDate->format('n');
            $targets[sprintf('%s:%04d-%02d', $proposal->getPartnerStaffId()->toString(), $partY, $partM)] = [
                'staffId' => $proposal->getPartnerStaffId(),
                'year' => $partY,
                'month' => $partM,
            ];
        }

        foreach ($targets as $target) {
            $this->signatureChangeNotifier->notifyMonthDataChanged(
                facilityId: $facilityId,
                staffId: $target['staffId'],
                year: $target['year'],
                month: $target['month'],
                source: 'shift_planning.shift_change_applied',
                actor: $actor,
                metadata: [
                    'proposal_id' => $proposal->getId(),
                    'proposal_type' => $proposal->getType()->value,
                    'work_date' => $proposal->getWorkDateIso(),
                    'partner_work_date' => $proposal->getPartnerWorkDateIso(),
                ],
            );
        }
    }
}
