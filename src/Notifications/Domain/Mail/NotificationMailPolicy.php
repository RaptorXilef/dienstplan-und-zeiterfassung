<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

use App\Contracts\Notifications\MailRecipientProfile;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\NotificationType;

final readonly class NotificationMailPolicy
{
    public function __construct(
        private FictionalEmailGuard $fictionalEmailGuard = new FictionalEmailGuard(),
    ) {
    }

    public function triggerForNotificationType(NotificationType $type): MailTriggerType
    {
        return match ($type) {
            NotificationType::ShiftSwapRequested,
            NotificationType::ShiftAdjustmentRequested,
            NotificationType::TimeRecordEditConfirmationRequired,
            NotificationType::OvertimeCreditGranted,
            NotificationType::OvertimeCreditRevoked,
            NotificationType::RemoteWorkRequested,
            NotificationType::SickReportSubmitted,
            NotificationType::AbsenceCancellationRequested,
            NotificationType::AbsenceRequestSubmitted,
            NotificationType::AbsenceRecordedConfirmationRequired,
            NotificationType::AbsenceRecordedDisputed,
            NotificationType::AbsenceRecordedConfirmed,
            NotificationType::TimeCorrectionRequested,
            NotificationType::LeadApprovalEmergencyFallback,
            NotificationType::SupportTicketCreated,
            NotificationType::SupportTicketAssigned,
            NotificationType::SupportTicketReporterReplied => MailTriggerType::Notifications,
            NotificationType::ShiftSwapApproved,
            NotificationType::ShiftSwapRejected,
            NotificationType::ShiftAdjustmentApproved,
            NotificationType::ShiftAdjustmentRejected,
            NotificationType::AbsenceRequestApproved,
            NotificationType::AbsenceRequestRejected,
            NotificationType::TimeCorrectionApproved,
            NotificationType::TimeCorrectionRejected,
            NotificationType::RemoteWorkApproved,
            NotificationType::RemoteWorkRejected,
            NotificationType::SickCertificateRequested,
            NotificationType::AbsenceCancellationApproved,
            NotificationType::AbsenceCancellationRejected,
            NotificationType::SupportTicketResolved,
            NotificationType::SupportTicketAdminReplied => MailTriggerType::RequestDecisions,
            NotificationType::OwnScheduleChanged => MailTriggerType::OwnScheduleChanges,
            NotificationType::SchedulePublished => MailTriggerType::SchedulePublish,
        };
    }

    public function shouldSendEmail(
        MailRecipientProfile $recipient,
        MailTriggerType $trigger,
        bool $scopeTriggerEnabled,
        ?string $carrierShortCode,
        ?string $carrierDomainSuffix,
        ?NotificationType $notificationType = null,
    ): bool {
        if (!$recipient->isActive || $recipient->isFictionalEmail) {
            return false;
        }

        if (!$scopeTriggerEnabled) {
            return false;
        }

        if (in_array(
            $notificationType,
            [
                NotificationType::SupportTicketCreated,
                NotificationType::SupportTicketAssigned,
                NotificationType::SupportTicketReporterReplied,
            ],
            true,
        )) {
            if (!$recipient->preferences->receiveSupportTicketEmails) {
                return false;
            }
        } elseif (!$recipient->preferences->allowsTrigger($trigger)) {
            return false;
        }

        return !$this->fictionalEmailGuard->isFictionalOrNonRoutable(
            email: $recipient->email,
            carrierShortCode: $carrierShortCode,
            carrierLoginDomainSuffix: $carrierDomainSuffix,
        );
    }
}
