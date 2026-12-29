<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\DeleteStaffMember;

final class StaffHasSignedTimesheetsException extends \DomainException
{
    public static function create(): self
    {
        return new self(
            'Diese/r Mitarbeiter/in besitzt bereits elektronisch unterschriebene Monats-Zeiterfassungen (gesetzliche Aufbewahrungspflicht nach Sec. 16 Abs. 2 ArbZG). Bitte deaktivieren Sie die Person stattdessen.',
        );
    }
}
