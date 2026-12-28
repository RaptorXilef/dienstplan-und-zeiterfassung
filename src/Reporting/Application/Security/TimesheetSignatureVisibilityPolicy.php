<?php

declare(strict_types=1);

namespace App\Reporting\Application\Security;

use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\StaffId;

final readonly class TimesheetSignatureVisibilityPolicy
{
    public function __construct(
        private ReportingAccessPolicy $reportingAccessPolicy = new ReportingAccessPolicy(),
    ) {
    }

    /**
     * Checks whether the actor is fundamentally authorized to sign this staff member's timesheet
     * (ignoring whether the month is already completed).
     */
    public function isAuthorizedSigner(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        StaffId $staffId,
        bool $isKioskSession = false,
    ): bool {
        if (!$actor->isActive() || $isKioskSession) {
            return false;
        }

        if (
            !$this->reportingAccessPolicy->canAccessFacility($actor, $facility->id, $facility->carrierId)
            && !$this->reportingAccessPolicy->canAccessPersonalHomeFacility($actor, $facility->id, $facility->carrierId)
        ) {
            return false;
        }

        return $this->reportingAccessPolicy->isOwnStaff($actor, $staffId);
    }

    public function canSign(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        StaffId $staffId,
        bool $isCompletedMonth,
        bool $isKioskSession = false,
    ): bool {
        if (!$isCompletedMonth) {
            return false;
        }

        return $this->isAuthorizedSigner($actor, $facility, $staffId, $isKioskSession);
    }

    public function canViewSignature(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        ?CarrierSummary $carrier,
        StaffId $staffId,
        bool $isKioskSession = false,
    ): bool {
        if (!$actor->isActive() || $isKioskSession) {
            return false;
        }

        // The signing employee ALWAYS sees their own signature regardless of organization visibility toggles.
        if (
            $this->reportingAccessPolicy->isOwnStaff($actor, $staffId)
            && (
                $this->reportingAccessPolicy->canAccessFacility($actor, $facility->id, $facility->carrierId)
                || $this->reportingAccessPolicy->canAccessPersonalHomeFacility($actor, $facility->id, $facility->carrierId)
            )
        ) {
            return true;
        }

        if (!$this->reportingAccessPolicy->canAccessFacility($actor, $facility->id, $facility->carrierId)) {
            return false;
        }

        return $this->canViewFacilitySignatures($actor, $facility, $carrier, $isKioskSession);
    }

    /**
     * Checks whether the actor has facility-wide visibility of EES signatures
     * (excluding the personal own-sheet exception). Used to gate bulk summary counts.
     */
    public function canViewFacilitySignatures(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        ?CarrierSummary $carrier,
        bool $isKioskSession = false,
    ): bool {
        if (!$actor->isActive() || $isKioskSession) {
            return false;
        }

        if (!$this->reportingAccessPolicy->canAccessFacility($actor, $facility->id, $facility->carrierId)) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        return match ($actor->highestRole()) {
            UserRole::Carrier => $facility->carrierId !== null
                && $carrier !== null
                && $carrier->id->equals($facility->carrierId)
                && $carrier->eesVisibleToCarrier,
            UserRole::RegionalLead => $facility->carrierId !== null
                && $carrier !== null
                && $carrier->id->equals($facility->carrierId)
                && $carrier->eesVisibleToRegionalLead,
            UserRole::Leitung => $facility->carrierId === null
                ? $facility->eesVisibleToFacilityLead
                : (
                    $carrier !== null
                    && $carrier->id->equals($facility->carrierId)
                    && $carrier->eesVisibleToFacilityLead
                ),
            UserRole::Planer, UserRole::Mitarbeiter => false,
            default => false,
        };
    }
}
