<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;

final readonly class StaffMobilityPolicy
{
    public function __construct(
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
    ) {
    }

    public function canActorManageMobilityForFacility(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
    ): bool {
        if (!$actor->isActive() || $facility->carrierId === null) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        $role = $actor->highestRole();

        if ($role === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();

            return $actorCarrierId !== null
                && $actorCarrierId->equals($facility->carrierId)
                && $actor->hasEffectivePermission(Permission::StaffEdit);
        }

        if ($role === UserRole::RegionalLead) {
            $actorCarrierId = $actor->carrierId();

            return $actorCarrierId !== null
                && $actorCarrierId->equals($facility->carrierId)
                && $actor->hasEffectivePermission(Permission::StaffEdit)
                && $this->regionalLeadScopeLookup !== null
                && $this->regionalLeadScopeLookup->isFacilityAssigned($actor->getActorUserId(), $facility->id);
        }

        return false;
    }

    public function canActorTransferOrSecondBetween(
        AuthenticatedActorInterface $actor,
        FacilitySummary $sourceFacility,
        FacilitySummary $targetFacility,
    ): bool {
        if ($sourceFacility->id->equals($targetFacility->id)) {
            return false;
        }

        if (
            $sourceFacility->carrierId === null
            || $targetFacility->carrierId === null
            || !$sourceFacility->carrierId->equals($targetFacility->carrierId)
        ) {
            return false;
        }

        return $this->canActorManageMobilityForFacility($actor, $sourceFacility)
            && $this->canActorManageMobilityForFacility($actor, $targetFacility);
    }

    public function assertCanManageFacility(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
    ): void {
        if (!$actor->isActive()) {
            throw new StaffMobilityAccessDeniedException('Keine Berechtigung fuer Personalmobilitaet.');
        }

        if ($facility->carrierId === null) {
            throw new StaffMobilityAccessDeniedException('Versetzungen und Abordnungen stehen nur fuer Einrichtungen innerhalb eines Traegers zur Verfuegung.');
        }

        if (!$this->canActorManageMobilityForFacility($actor, $facility)) {
            if ($actor->highestRole() === UserRole::Carrier && !$actor->hasEffectivePermission(Permission::StaffEdit)) {
                throw new StaffMobilityAccessDeniedException('Fuer Versetzungen und Abordnungen benoetigt das Traeger-Konto das Schreibrecht fuer Stammdaten.');
            }

            throw new StaffMobilityAccessDeniedException('Keine Berechtigung fuer Versetzungen oder Abordnungen in dieser Einrichtung.');
        }
    }

    public function assertCanManageBetween(
        AuthenticatedActorInterface $actor,
        FacilitySummary $sourceFacility,
        FacilitySummary $targetFacility,
    ): void {
        if (!$actor->isActive()) {
            throw new StaffMobilityAccessDeniedException('Keine Berechtigung fuer Personalmobilitaet.');
        }

        if ($sourceFacility->id->equals($targetFacility->id)) {
            throw new \InvalidArgumentException('Quell- und Ziel-Einrichtung duerfen nicht identisch sein.');
        }

        if (
            $sourceFacility->carrierId === null
            || $targetFacility->carrierId === null
            || !$sourceFacility->carrierId->equals($targetFacility->carrierId)
        ) {
            throw new StaffMobilityAccessDeniedException('Versetzungen und Abordnungen sind ausschliesslich zwischen Einrichtungen desselben Traegers erlaubt.');
        }

        if (!$this->canActorManageMobilityForFacility($actor, $sourceFacility)) {
            if ($actor->highestRole() === UserRole::Carrier && !$actor->hasEffectivePermission(Permission::StaffEdit)) {
                throw new StaffMobilityAccessDeniedException('Fuer Versetzungen und Abordnungen benoetigt das Traeger-Konto das Schreibrecht fuer Stammdaten.');
            }

            throw new StaffMobilityAccessDeniedException('Keine Berechtigung fuer Personalmobilitaet in der Quell-Einrichtung.');
        }

        if (!$this->canActorManageMobilityForFacility($actor, $targetFacility)) {
            throw new StaffMobilityAccessDeniedException('Keine Berechtigung fuer Personalmobilitaet in der gewaehlten Ziel-Einrichtung.');
        }
    }

    /**
     * @param list<FacilitySummary> $carrierFacilities
     *
     * @return list<FacilitySummary>
     */
    public function eligibleTargetFacilitiesFor(
        AuthenticatedActorInterface $actor,
        FacilitySummary $sourceFacility,
        array $carrierFacilities,
    ): array {
        $targets = [];
        foreach ($carrierFacilities as $candidate) {
            if ($this->canActorTransferOrSecondBetween($actor, $sourceFacility, $candidate)) {
                $targets[] = $candidate;
            }
        }

        return $targets;
    }
}
