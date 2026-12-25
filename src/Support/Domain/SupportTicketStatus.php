<?php

declare(strict_types=1);

namespace App\Support\Domain;

enum SupportTicketStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Offen',
            self::InProgress => 'In Arbeit',
            self::Resolved => 'Erledigt',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::Open => 'info',
            self::InProgress => 'warning',
            self::Resolved => 'success',
        };
    }

    /**
     * @return list<self>
     */
    public static function orderedCases(): array
    {
        return [
            self::Open,
            self::InProgress,
            self::Resolved,
        ];
    }
}
