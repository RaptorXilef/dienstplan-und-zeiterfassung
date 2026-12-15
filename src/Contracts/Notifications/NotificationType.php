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
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::ShiftSwapRequested, self::ShiftAdjustmentRequested => 'info',
            self::ShiftSwapApproved, self::ShiftAdjustmentApproved, self::AbsenceRequestApproved, self::TimeCorrectionApproved => 'success',
            self::ShiftSwapRejected, self::ShiftAdjustmentRejected, self::AbsenceRequestRejected, self::TimeCorrectionRejected => 'danger',
        };
    }
}
