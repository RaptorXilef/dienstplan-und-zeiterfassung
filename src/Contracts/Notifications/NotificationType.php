<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

enum NotificationType: string
{
    case ShiftSwapRequested = 'shift_swap_requested';
    case ShiftSwapApproved = 'shift_swap_approved';
    case ShiftSwapRejected = 'shift_swap_rejected';
    case ShiftAdjustmentRequested = 'shift_adjustment_requested';
    case ShiftAdjustmentApproved = 'shift_adjustment_approved';
    case ShiftAdjustmentRejected = 'shift_adjustment_rejected';
    case AbsenceRequestApproved = 'absence_request_approved';
    case AbsenceRequestRejected = 'absence_request_rejected';
    case TimeCorrectionApproved = 'time_correction_approved';
    case TimeCorrectionRejected = 'time_correction_rejected';
    case TimeRecordEditConfirmationRequired = 'time_record_edit_confirmation_required';
    case OwnScheduleChanged = 'own_schedule_changed';
    case SchedulePublished = 'schedule_published';
    case OvertimeCreditGranted = 'overtime_credit_granted';
    case OvertimeCreditRevoked = 'overtime_credit_revoked';
    case RemoteWorkRequested = 'remote_work_requested';
    case RemoteWorkApproved = 'remote_work_approved';
    case RemoteWorkRejected = 'remote_work_rejected';
    case SickReportSubmitted = 'sick_report_submitted';
    case SickCertificateRequested = 'sick_certificate_requested';
    case AbsenceCancellationRequested = 'absence_cancellation_requested';
    case AbsenceCancellationApproved = 'absence_cancellation_approved';
    case AbsenceCancellationRejected = 'absence_cancellation_rejected';
    case AbsenceRequestSubmitted = 'absence_request_submitted';
    case AbsenceRecordedConfirmationRequired = 'absence_recorded_confirmation_required';
    case AbsenceRecordedDisputed = 'absence_recorded_disputed';
    case AbsenceRecordedConfirmed = 'absence_recorded_confirmed';
    case TimeCorrectionRequested = 'time_correction_requested';
    case LeadApprovalEmergencyFallback = 'lead_approval_emergency_fallback';
    case SupportTicketCreated = 'support_ticket_created';
    case SupportTicketAssigned = 'support_ticket_assigned';
    case SupportTicketResolved = 'support_ticket_resolved';
    case SupportTicketAdminReplied = 'support_ticket_admin_replied';
    case SupportTicketReporterReplied = 'support_ticket_reporter_replied';

    public function label(): string
    {
        return match ($this) {
            self::ShiftSwapRequested => 'Tauschanfrage',
            self::ShiftSwapApproved => 'Tausch angenommen',
            self::ShiftSwapRejected => 'Tausch abgelehnt',
            self::ShiftAdjustmentRequested => 'Zeitanpassung angefragt',
            self::ShiftAdjustmentApproved => 'Zeitanpassung genehmigt',
            self::ShiftAdjustmentRejected => 'Zeitanpassung abgelehnt',
            self::AbsenceRequestApproved => 'Antrag genehmigt',
            self::AbsenceRequestRejected => 'Antrag abgelehnt',
            self::TimeCorrectionApproved => 'Zeitkorrektur genehmigt',
            self::TimeCorrectionRejected => 'Zeitkorrektur abgelehnt',
            self::TimeRecordEditConfirmationRequired => 'Zeitkorrektur bestaetigen',
            self::OwnScheduleChanged => 'Dienstplan geaendert',
            self::SchedulePublished => 'Dienstplan veroeffentlicht',
            self::OvertimeCreditGranted => 'Mehrzeit gutgeschrieben',
            self::OvertimeCreditRevoked => 'Mehrzeit-Gutschrift storniert',
            self::RemoteWorkRequested => 'Homeoffice beantragt',
            self::RemoteWorkApproved => 'Homeoffice freigeschaltet',
            self::RemoteWorkRejected => 'Homeoffice abgelehnt',
            self::SickReportSubmitted => 'Krankmeldung eingegangen',
            self::SickCertificateRequested => 'Attest angefordert',
            self::AbsenceCancellationRequested => 'Ruecknahme angefragt',
            self::AbsenceCancellationApproved => 'Ruecknahme genehmigt',
            self::AbsenceCancellationRejected => 'Ruecknahme abgelehnt',
            self::AbsenceRequestSubmitted => 'Antrag eingegangen',
            self::AbsenceRecordedConfirmationRequired => 'Abwesenheit bestaetigen',
            self::AbsenceRecordedDisputed => 'Rueckfrage zu Abwesenheit',
            self::AbsenceRecordedConfirmed => 'Abwesenheit bestaetigt',
            self::TimeCorrectionRequested => 'Zeitkorrektur angefragt',
            self::LeadApprovalEmergencyFallback => 'Leitungs-Freigabe (Notfall-Fallback)',
            self::SupportTicketCreated => 'Neue Support-Meldung',
            self::SupportTicketAssigned => 'Support-Meldung zugewiesen',
            self::SupportTicketResolved => 'Support-Meldung erledigt',
            self::SupportTicketAdminReplied => 'Rueckfrage / Antwort vom Support',
            self::SupportTicketReporterReplied => 'Neue Antwort vom Melder',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::ShiftSwapRequested,
            self::ShiftAdjustmentRequested,
            self::TimeRecordEditConfirmationRequired,
            self::OwnScheduleChanged,
            self::RemoteWorkRequested,
            self::SickReportSubmitted,
            self::SickCertificateRequested,
            self::AbsenceCancellationRequested,
            self::AbsenceRequestSubmitted,
            self::AbsenceRecordedConfirmationRequired,
            self::TimeCorrectionRequested,
            self::SupportTicketAssigned,
            self::SupportTicketAdminReplied => 'info',
            self::AbsenceRecordedDisputed,
            self::SupportTicketCreated,
            self::SupportTicketReporterReplied => 'warning',
            self::ShiftSwapApproved,
            self::ShiftAdjustmentApproved,
            self::AbsenceRequestApproved,
            self::AbsenceRecordedConfirmed,
            self::TimeCorrectionApproved,
            self::SchedulePublished,
            self::OvertimeCreditGranted,
            self::RemoteWorkApproved,
            self::AbsenceCancellationApproved,
            self::SupportTicketResolved => 'success',
            self::ShiftSwapRejected,
            self::ShiftAdjustmentRejected,
            self::AbsenceRequestRejected,
            self::TimeCorrectionRejected,
            self::OvertimeCreditRevoked,
            self::RemoteWorkRejected,
            self::AbsenceCancellationRejected,
            self::LeadApprovalEmergencyFallback => 'danger',
        };
    }
}
