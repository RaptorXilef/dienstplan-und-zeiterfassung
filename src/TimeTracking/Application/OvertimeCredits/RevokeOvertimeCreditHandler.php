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
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\OvertimeCreditPolicy;
use Psr\Log\LoggerInterface;

final readonly class RevokeOvertimeCreditHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private OvertimeCreditRepositoryInterface $overtimeCreditRepository,
        private ClockInterface $clock,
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

    public function handle(RevokeOvertimeCreditCommand $command): OvertimeCreditRecord
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        $existing = $this->overtimeCreditRepository->findById($facility->id, $command->creditId);
        if ($existing === null) {
            throw new TimeTrackingNotFoundException('Mehrzeit-Gutschrift wurde nicht gefunden.');
        }

        $targetStaffId = StaffId::fromString($existing->staffId);
        $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $targetStaffId) ?? false;
        $canApproveAsLeadApprover = $requiresLeadApproval
            && $this->leadApprovalPolicy->canActorApproveFacilityLeadRequest($command->actor, $facility->id);

        if ($requiresLeadApproval && !$canApproveAsLeadApprover) {
            throw new TimeTrackingAccessDeniedException('Bei aktiver Freigabepflicht duerfen Mehrzeit-Gutschriften fuer die Einrichtungsleitung nur durch zugewiesene Freigeber storniert werden.');
        }

        if (!$canApproveAsLeadApprover && !$this->accessPolicy->canManageOvertimeCredits($command->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Keine Berechtigung zum Stornieren manueller Mehrzeit-Gutschriften.');
        }

        $revoked = $this->policy->revoke(
            record: $existing,
            revokedByUserId: $command->actor->getActorUserId()->toString(),
            revokedByName: $command->actor->getDisplayName(),
            revokedAt: $this->clock->now(),
            revocationReason: $command->revocationReason,
        );

        $this->overtimeCreditRepository->save($revoked);

        try {
            $this->signatureChangeNotifier?->notifyMonthDataChanged(
                facilityId: $facility->id,
                staffId: $targetStaffId,
                year: $revoked->calendarYear(),
                month: $revoked->calendarMonth(),
                source: 'time_tracking.overtime_credit_revoked',
                actor: $command->actor,
                metadata: [
                    'overtime_credit_id' => $revoked->id,
                    'credit_date' => $revoked->creditDate,
                ],
            );
        } catch (\Throwable $exception) {
            $this->logger?->error('Post-commit signature change notification failed after overtime credit revoke: {message}', [
                'creditId' => $revoked->id,
                'message' => $exception->getMessage(),
            ]);
        }

        try {
            $this->auditRecorder?->recordAuditEvent(
                actor: $command->actor,
                action: 'overtime_credit.revoked',
                targetType: 'overtime_credit',
                targetId: $revoked->id,
                metadata: [
                    'facility_id' => $revoked->facilityId,
                    'staff_id' => $revoked->staffId,
                    'credit_date' => $revoked->creditDate,
                    'minutes' => $revoked->minutes,
                    'revocation_reason' => $revoked->revocationReason,
                ],
            );
        } catch (\Throwable $exception) {
            $this->logger?->error('Post-commit audit logging failed after overtime credit revoke: {message}', [
                'creditId' => $revoked->id,
                'message' => $exception->getMessage(),
            ]);
        }

        try {
            $this->notifyEmployee(
                facilityId: $facility->id,
                record: $revoked,
                timeTrackingAvailable: $facility->timeTrackingEnabled,
            );
        } catch (\Throwable $exception) {
            $this->logger?->error('Post-commit notification dispatch failed after overtime credit revoke: {message}', [
                'creditId' => $revoked->id,
                'message' => $exception->getMessage(),
            ]);
        }

        return $revoked;
    }

    private function notifyEmployee(
        FacilityId $facilityId,
        OvertimeCreditRecord $record,
        bool $timeTrackingAvailable,
    ): void {
        if ($this->recipientLookup === null || $this->notificationDispatcher === null) {
            return;
        }

        $staffId = StaffId::fromString($record->staffId);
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
            type: NotificationType::OvertimeCreditRevoked,
            title: sprintf('Mehrzeit-Gutschrift storniert (%s h)', $record->formattedSignedDuration()),
            body: sprintf(
                '%s hat die Mehrzeit-Gutschrift vom %s (%s h) storniert. Stornierungsgrund: %s',
                $record->revokedByName ?? 'Leitung',
                $record->creditDateGerman(),
                $record->formattedSignedDuration(),
                $record->revocationReason ?? '',
            ),
            actionUrl: $actionUrl,
        ));
    }
}
