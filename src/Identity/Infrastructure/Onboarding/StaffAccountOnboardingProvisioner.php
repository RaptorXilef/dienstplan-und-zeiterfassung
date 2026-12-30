<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Onboarding;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\AccountOnboardingForbiddenException;
use App\Contracts\Identity\StaffAccountOnboardingContext;
use App\Contracts\Identity\StaffAccountOnboardingDraft;
use App\Contracts\Identity\StaffAccountOnboardingProvisionerInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

final readonly class StaffAccountOnboardingProvisioner implements StaffAccountOnboardingProvisionerInterface
{
    private const array ALLOWED_ONBOARDING_ROLES = [
        UserRole::Mitarbeiter,
        UserRole::Planer,
    ];

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private CreateUserHandler $createUserHandler,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
    ) {
    }

    public function getContextForFacility(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
    ): StaffAccountOnboardingContext {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || !$this->canOnboardAccountsForFacility($actor, $facility)) {
            return StaffAccountOnboardingContext::disallowed();
        }

        $carrierSummary = $facility->carrierId !== null
            ? $this->carrierDirectory->findById($facility->carrierId)
            : null;

        $allowedRoles = [];
        foreach (self::ALLOWED_ONBOARDING_ROLES as $role) {
            if ($this->userManagementPolicy->canManageTargetRole($actor, $role)) {
                $allowedRoles[] = [
                    'value' => $role->value,
                    'label' => $role->label(),
                ];
            }
        }

        if ($allowedRoles === []) {
            return StaffAccountOnboardingContext::disallowed();
        }

        return new StaffAccountOnboardingContext(
            canCreateAccount: true,
            allowedRoles: $allowedRoles,
            carrierShortCode: $carrierSummary?->shortCode,
            carrierDomainSuffix: $carrierSummary->loginDomainSuffix ?? 'de',
            fallbackLocalDomain: 'einrichtung.local',
        );
    }

    public function validateOnboardingAccount(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffAccountOnboardingDraft $draft,
    ): void {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException('Die Einrichtung wurde nicht gefunden.');
        }

        if (!$this->canOnboardAccountsForFacility($actor, $facility)) {
            throw new AccountOnboardingForbiddenException('Keine Berechtigung zum Anlegen von Benutzerkonten fuer diese Einrichtung.');
        }

        $role = $this->resolveAllowedRole($draft->roleValue);

        try {
            $this->userManagementPolicy->assertCanCreateUser(
                actor: $actor,
                targetRole: $role,
                targetCarrierId: null,
                targetFacility: $facility,
            );
        } catch (PrivilegeEscalationException $exception) {
            throw new AccountOnboardingForbiddenException($exception->getMessage(), 0, $exception);
        }

        $displayName = trim($draft->displayName);
        if ($displayName === '' || mb_strlen($displayName) > 160) {
            throw new \InvalidArgumentException('Bitte geben Sie einen Anzeigenamen fuer das Benutzerkonto ein (1 bis 160 Zeichen).');
        }

        try {
            $normalizedEmail = UserEntity::normalizeEmail($draft->email);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('Bitte geben Sie eine gueltige E-Mail- bzw. Login-Adresse fuer das Benutzerkonto ein.', previous: $e);
        }

        if ($this->userRepository->findByEmail($normalizedEmail) !== null) {
            throw new \InvalidArgumentException(sprintf('Die E-Mail- bzw. Login-Adresse "%s" wird bereits von einem anderen Benutzerkonto verwendet.', $normalizedEmail));
        }

        if (mb_strlen($draft->plainPassword) < CreateUserHandler::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Das Initialpasswort fuer das Benutzerkonto muss mindestens %d Zeichen lang sein.', CreateUserHandler::MIN_PASSWORD_LENGTH));
        }
    }

    public function createLinkedAccountForStaff(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        StaffId $staffId,
        StaffAccountOnboardingDraft $draft,
    ): UserId {
        $this->validateOnboardingAccount($actor, $facilityId, $draft);
        $role = $this->resolveAllowedRole($draft->roleValue);

        try {
            $user = $this->createUserHandler->handle(new CreateUserCommand(
                email: $draft->email,
                displayName: trim($draft->displayName),
                plainPassword: $draft->plainPassword,
                role: $role,
                facilityId: $facilityId,
                linkedStaffId: $staffId,
                actor: $actor,
                isFictionalEmail: $draft->isFictionalEmail,
                mustChangePassword: true,
                auditMetadata: [
                    'source' => 'staff_onboarding',
                    'linkedStaffId' => $staffId->toString(),
                ],
            ));
        } catch (PrivilegeEscalationException $exception) {
            throw new AccountOnboardingForbiddenException($exception->getMessage(), 0, $exception);
        }

        return $user->getId();
    }

    private function canOnboardAccountsForFacility(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
    ): bool {
        if (!$actor->isActive()) {
            return false;
        }

        if (!$this->userManagementPolicy->canManageTargetRole($actor, UserRole::Mitarbeiter)) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        if ($actor->highestRole() === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();

            return $actorCarrierId !== null
                && $facility->carrierId !== null
                && $actorCarrierId->equals($facility->carrierId);
        }

        if ($actor->highestRole() === UserRole::RegionalLead) {
            $actorCarrierId = $actor->carrierId();
            if (
                $actorCarrierId === null
                || $facility->carrierId === null
                || !$actorCarrierId->equals($facility->carrierId)
                || $this->regionalLeadScopeLookup === null
            ) {
                return false;
            }

            return $this->regionalLeadScopeLookup->isFacilityAssigned($actor->getActorUserId(), $facility->id);
        }

        if ($actor->highestRole() === UserRole::Leitung) {
            $actorFacilityId = $actor->getFacilityId();

            return $actorFacilityId !== null && $actorFacilityId->equals($facility->id);
        }

        return false;
    }

    private function resolveAllowedRole(string $rawRole): UserRole
    {
        $role = UserRole::tryFrom(trim($rawRole));
        if ($role === null || !in_array($role, self::ALLOWED_ONBOARDING_ROLES, true)) {
            throw new AccountOnboardingForbiddenException('Ueber das Mitarbeiter-Onboarding duerfen ausschliesslich Konten mit der Rolle "Mitarbeiter" oder "Dienstplaner" angelegt werden.');
        }

        return $role;
    }
}
