<?php

declare(strict_types=1);

namespace App\Support\Domain;

enum SupportTicketUrgency: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Critical = 'critical';

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Hat Zeit',
            self::Normal => 'Normal',
            self::High => 'Zeitnah loesen',
            self::Critical => 'Kritisch (Sofort loesen)',
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Low => 10,
            self::Normal => 20,
            self::High => 30,
            self::Critical => 40,
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::Low => 'muted',
            self::Normal => 'info',
            self::High => 'warning',
            self::Critical => 'danger',
        };
    }

    /**
     * @return list<self>
     */
    public static function orderedCases(): array
    {
        return [
            self::Low,
            self::Normal,
            self::High,
            self::Critical,
        ];
    }
}
