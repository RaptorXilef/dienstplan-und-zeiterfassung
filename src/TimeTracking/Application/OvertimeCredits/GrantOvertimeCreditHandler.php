<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\OvertimeCredits;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\OvertimeCreditPolicy;
use App\TimeTracking\Domain\OvertimeCreditValidationException;
use Psr\Log\LoggerInterface;

final readonly class GrantOvertimeCreditHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private OvertimeCreditRepositoryInterface $overtimeCreditRepository,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private OvertimeCreditPolicy $policy = new OvertimeCreditPolicy(),
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(GrantOvertimeCreditCommand $command): OvertimeCreditRecord
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $command->staffId) ?? false;
        $canApproveAsLeadApprover = $requiresLeadApproval
            && $this->leadApprovalPolicy->canActorApproveFacilityLeadRequest($command->actor, $facility->id);

        if ($requiresLeadApproval && !$canApproveAsLeadApprover) {
            throw new TimeTrackingAccessDeniedException('Bei aktiver Freigabepflicht duerfen Mehrzeit-Gutschriften fuer die Einrichtungsleitung nur durch zugewiesene Freigeber vergeben werden.');
        }

        if (!$canApproveAsLeadApprover && !$this->accessPolicy->canManageOvertimeCredits($command->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Keine Berechtigung zum Gutschreiben manueller Mehrzeit.');
        }

        $totalMinutes = $this->policy->calculateMinutesFromHoursAndMinutes($command->hours, $command->minutes);

        $record = $this->policy->createGrant(
            id: $this->idGenerator->generateUuidV7(),
            facilityId: $facility->id->toString(),
            staffId: $command->staffId->toString(),
            creditDateIso: $command->creditDateIso,
            minutes: $totalMinutes,
            reasonPreset: $command->reasonPreset,
            customReasonNote: $command->reasonNote,
            grantedByUserId: $command->actor->getActorUserId()->toString(),
            grantedByName: $command->actor->getDisplayName(),
            grantedAt: $this->clock->now(),
        );

        $staffMember = $this->findStaffInFacility($facility->id, $command->staffId, $record->calendarYear(), $facility->planningYear);
        if ($staffMember === null) {
            throw new OvertimeCreditValidationException('Der ausgewaehlte Mitarbeiter gehoert nicht zu dieser Einrichtung.');
        }

        $this->overtimeCreditRepository->save($record);

        try {
            $this->signatureChangeNotifier?->notifyMonthDataChanged(
                facilityId: $facility->id,
                staffId: $command->staffId,
                year: $record->calendarYear(),
                month: $record->calendarMonth(),
                source: 'time_tracking.overtime_credit_granted',
                actor: $command->actor,
                metadata: [
                    'overtime_credit_id' => $record->id,
                    'credit_date' => $record->creditDate,
                ],
            );
        } catch (\Throwable $exception) {
            $this->logger?->error('Post-commit signature change notification failed after overtime credit grant: {message}', [
                'creditId' => $record->id,
                'message' => $exception->getMessage(),
            ]);
        }

        try {
            $this->auditRecorder?->recordAuditEvent(
                actor: $command->actor,
                action: 'overtime_credit.granted',
                targetType: 'overtime_credit',
                targetId: $record->id,
                metadata: [
                    'facility_id' => $record->facilityId,
                    'staff_id' => $record->staffId,
                    'credit_date' => $record->creditDate,
                    'minutes' => $record->minutes,
                    'reason_preset' => $record->reasonPreset,
                    'reason' => $record->reason,
                ],
            );
        } catch (\Throwable $exception) {
            $this->logger?->error('Post-commit audit logging failed after overtime credit grant: {message}', [
                'creditId' => $record->id,
                'message' => $exception->getMessage(),
            ]);
        }

        try {
            $this->notifyEmployee(
                facilityId: $facility->id,
                staffId: $command->staffId,
                record: $record,
                timeTrackingAvailable: $facility->timeTrackingEnabled,
            );
        } catch (\Throwable $exception) {
            $this->logger?->error('Post-commit notification dispatch failed after overtime credit grant: {message}', [
                'creditId' => $record->id,
                'message' => $exception->getMessage(),
            ]);
        }

        return $record;
    }

    private function findStaffInFacility(
        FacilityId $facilityId,
        StaffId $staffId,
        int $creditYear,
        int $facilityPlanningYear,
    ): ?StaffMemberRecord {
        $availableYears = $this->workspaceCatalog?->listAvailableYears($facilityId) ?? [];
        $yearsToCheck = array_values(array_unique([
            $creditYear,
            $facilityPlanningYear,
            ...array_reverse($availableYears),
        ]));

        foreach ($yearsToCheck as $year) {
            $snapshot = $this->workspaceRepository->load($facilityId, $year);
            if ($snapshot === null) {
                continue;
            }

            foreach ($snapshot->staffMembers as $member) {
                if ($member->id->equals($staffId)) {
                    return $member;
                }
            }
        }

        return null;
    }

    private function notifyEmployee(
        FacilityId $facilityId,
        StaffId $staffId,
        OvertimeCreditRecord $record,
        bool $timeTrackingAvailable,
    ): void {
        if ($this->recipientLookup === null || $this->notificationDispatcher === null) {
            return;
        }

        $recipientUserId = $this->recipientLookup->findUserIdForLinkedStaff($facilityId, $staffId);
        if ($recipientUserId === null) {
            return;
        }

        $actionUrl = $timeTrackingAvailable
            ? sprintf('/facilities/%s/time-tracking', $facilityId->toString())
            : sprintf('/facilities/%s/reports/timesheet/%s/%d/%d', $facilityId->toString(), $staffId->toString(), $record->calendarYear(), $record->calendarMonth());

        $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $recipientUserId,
            facilityId: $facilityId,
            type: NotificationType::OvertimeCreditGranted,
            title: sprintf('Mehrzeit gutgeschrieben (%s h)', $record->formattedSignedDuration()),
            body: sprintf(
                '%s hat Ihnen fuer den %s eine Mehrzeit-Gutschrift von %s h erteilt. Begruendung: %s',
                $record->grantedByName,
                $record->creditDateGerman(),
                $record->formattedSignedDuration(),
                $record->reason,
            ),
            actionUrl: $actionUrl,
        ));
    }
}
