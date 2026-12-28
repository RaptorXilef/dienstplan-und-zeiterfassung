<?php

declare(strict_types=1);

namespace App\Identity\Application;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\PrivilegeEscalationException;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffLinkScopeValidator
{
    public function __construct(
        private ?StaffHomeFacilityLookupInterface $staffHomeFacilityLookup = null,
    ) {
    }

    public function assertCanLinkStaff(
        ?AuthenticatedActorInterface $actor,
        UserRole $targetRole,
        ?FacilityId $targetFacilityId,
        ?FacilitySummary $targetFacility,
        ?CarrierId $targetCarrierId,
        StaffId $linkedStaffId,
    ): void {
        if ($this->staffHomeFacilityLookup === null) {
            return;
        }

        $homeInfo = $this->staffHomeFacilityLookup->findByStaffId($linkedStaffId);
        if ($homeInfo === null) {
            throw new \InvalidArgumentException('Der ausgewaehlte Mitarbeiter-Datensatz fuer die Kontoverknuepfung wurde nicht gefunden.');
        }

        if ($actor !== null && !$actor->isSystemAdmin()) {
            if ($actor->highestRole() === UserRole::Carrier || $actor->highestRole() === UserRole::RegionalLead) {
                if ($actor->carrierId() === null || $homeInfo->carrierId === null || !$homeInfo->carrierId->equals($actor->carrierId())) {
                    throw new PrivilegeEscalationException('Keine Berechtigung zur Verknuepfung mit einem Mitarbeiter eines anderen Traegers oder einer eigenstaendigen Einrichtung.');
                }
            } elseif ($actor->highestRole()->isFacilityScoped()) {
                if ($actor->getFacilityId() === null || !$homeInfo->facilityId->equals($actor->getFacilityId())) {
                    throw new PrivilegeEscalationException('Keine Berechtigung zur Verknuepfung mit einem Mitarbeiter einer anderen Einrichtung.');
                }
            }
        }

        $isNonAdmin = $actor !== null && !$actor->isSystemAdmin();

        if ($targetRole === UserRole::Mitarbeiter || $targetRole === UserRole::Planer) {
            if ($targetFacilityId === null || !$homeInfo->facilityId->equals($targetFacilityId)) {
                if ($isNonAdmin) {
                    throw new PrivilegeEscalationException('Fuer diese Rolle muss die Mitarbeiter-Verknuepfung zur ausgewaehlten Einrichtung gehoeren.');
                }

                throw new \InvalidArgumentException('Fuer diese Rolle muss die Mitarbeiter-Verknuepfung zur ausgewaehlten Einrichtung gehoeren.');
            }

            return;
        }

        if ($targetRole === UserRole::Leitung) {
            $sameFacility = $targetFacilityId !== null && $homeInfo->facilityId->equals($targetFacilityId);
            $sameCarrier = $targetFacility?->carrierId !== null
                && $homeInfo->carrierId !== null
                && $homeInfo->carrierId->equals($targetFacility->carrierId);

            if (!$sameFacility && !$sameCarrier) {
                if ($isNonAdmin) {
                    throw new PrivilegeEscalationException('Fuer Einrichtungsleitungen ist eine einrichtungsuebergreifende Mitarbeiter-Verknuepfung nur innerhalb desselben Traegers zulaessig.');
                }

                throw new \InvalidArgumentException('Fuer Einrichtungsleitungen ist eine einrichtungsuebergreifende Mitarbeiter-Verknuepfung nur innerhalb desselben Traegers zulaessig.');
            }

            return;
        }

        if ($targetRole === UserRole::RegionalLead || $targetRole === UserRole::Carrier) {
            $sameCarrier = $targetCarrierId !== null
                && $homeInfo->carrierId !== null
                && $homeInfo->carrierId->equals($targetCarrierId);

            if (!$sameCarrier) {
                if ($isNonAdmin) {
                    throw new PrivilegeEscalationException('Die Mitarbeiter-Verknuepfung ist nur fuer Einrichtungen desselben Traegers zulaessig.');
                }

                throw new \InvalidArgumentException('Die Mitarbeiter-Verknuepfung ist nur fuer Einrichtungen desselben Traegers zulaessig.');
            }
        }
    }
}
