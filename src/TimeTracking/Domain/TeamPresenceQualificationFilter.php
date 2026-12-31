<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

enum TeamPresenceQualificationFilter: string
{
    case All = 'all';
    case Specialist = 'specialist';
    case NonSpecialist = 'non_specialist';

    public function matches(bool $isSpecialist): bool
    {
        return match ($this) {
            self::All => true,
            self::Specialist => $isSpecialist,
            self::NonSpecialist => !$isSpecialist,
        };
    }

    public static function tryParse(?string $raw): self
    {
        if ($raw === null) {
            return self::All;
        }

        return self::tryFrom(trim($raw)) ?? self::All;
    }
}
