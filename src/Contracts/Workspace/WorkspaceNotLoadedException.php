<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

final class WorkspaceNotLoadedException extends \RuntimeException
{
    public static function forFacilityYear(FacilityId $facilityId, int $planningYear): self
    {
        return new self(sprintf(
            'Kein aktiver Arbeitsbereich fuer Einrichtung "%s" im Planungsjahr %d geladen.',
            $facilityId->toString(),
            $planningYear,
        ));
    }
}
