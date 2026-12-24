<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface StaffAccountOnboardingProvisionerInterface
{
    public function getContextForFacility(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
    ): StaffAccountOnboardingContext;

    /**
     * Validates RBAC permissions, strict role whitelist (ROLE_MITARBEITER / ROLE_PLANER),
     * display name, email format & uniqueness, and password policy BEFORE saving staff.
     *
     * @throws AccountOnboardingForbiddenException when the actor is not allowed to create accounts or tries to assign a higher role
     * @throws \InvalidArgumentException           when account input fields fail validation
     */
    public function validateOnboardingAccount(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffAccountOnboardingDraft $draft,
    ): void;

    /**
     * Persists the linked user account for the newly created staff record.
     *
     * @throws AccountOnboardingForbiddenException
     * @throws \InvalidArgumentException
     */
    public function createLinkedAccountForStaff(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffId $staffId,
        StaffAccountOnboardingDraft $draft,
    ): UserId;
}
