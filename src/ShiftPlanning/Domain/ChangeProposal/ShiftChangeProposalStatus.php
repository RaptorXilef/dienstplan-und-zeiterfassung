<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain\ChangeProposal;

enum ShiftChangeProposalStatus: string
{
    case PendingPartner = 'pending_partner';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PendingPartner => 'Zustimmung Kollege/in ausstehend',
            self::PendingApproval => 'Bestaetigung Leitung/Planung ausstehend',
            self::Approved => 'Bestaetigt & uebernommen',
            self::Rejected => 'Abgelehnt',
            self::Cancelled => 'Zurueckgezogen',
        };
    }

    public function isOpen(): bool
    {
        return $this === self::PendingPartner || $this === self::PendingApproval;
    }
}
