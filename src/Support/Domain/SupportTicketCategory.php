<?php

declare(strict_types=1);

namespace App\Support\Domain;

enum SupportTicketCategory: string
{
    case Bug = 'bug';
    case Usability = 'usability';
    case Feature = 'feature';

    public function label(): string
    {
        return match ($this) {
            self::Bug => 'Fehler / Bug',
            self::Usability => 'Problem bei der Bedienung',
            self::Feature => 'Verbesserungsvorschlag',
        };
    }

    /**
     * @return list<self>
     */
    public static function orderedCases(): array
    {
        return [
            self::Bug,
            self::Usability,
            self::Feature,
        ];
    }
}
