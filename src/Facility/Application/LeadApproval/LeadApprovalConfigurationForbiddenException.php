<?php

declare(strict_types=1);

namespace App\Facility\Application\LeadApproval;

final class LeadApprovalConfigurationForbiddenException extends \RuntimeException
{
    public static function forActor(): self
    {
        return new self('Nur die zugeordnete Regionalleitung, die Organisation oder die System-Administration darf die Freigabekette fuer Einrichtungsleitungen konfigurieren.');
    }
}
