<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, FacilityAccessSubject>
 */
final class FacilityAccessVoter extends Voter
{
    public function supportsAttribute(string $attribute): bool
    {
        return in_array($attribute, Permission::facilityScopedPermissions(), true);
    }

    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, FacilityAccessSubject::class, true);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof FacilityAccessSubject;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof AuthenticatedActorInterface || !$actor->isActive()) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            if ($attribute === Permission::EMPLOYEE_VIEW_OWN_RECORDS) {
                return $subject->staffId !== null;
            }

            return true;
        }

        $actorFacilityId = $actor->getFacilityId();
        if ($actorFacilityId === null || !$actorFacilityId->equals($subject->facilityId)) {
            return false;
        }

        return match ($attribute) {
            Permission::FACILITY_MANAGE_SETTINGS,
            Permission::FACILITY_SWITCH_STORAGE_MODE,
            Permission::USER_MANAGE,
            Permission::STAFF_MANAGE,
            Permission::SCHEDULE_VIEW_SENSITIVE => $actor->getPrimaryRole() === UserRole::Leitung,

            Permission::STAFF_VIEW_PLANNING_DATA => in_array(
                $actor->getPrimaryRole(),
                [UserRole::Leitung, UserRole::Planer],
                true,
            ),

            Permission::SCHEDULE_EDIT => $this->canEditSchedule($actor, $subject->areaId),

            Permission::SCHEDULE_VIEW_PUBLIC => in_array(
                $actor->getPrimaryRole(),
                [UserRole::Leitung, UserRole::Planer, UserRole::Mitarbeiter],
                true,
            ),

            Permission::EMPLOYEE_VIEW_OWN_RECORDS => $this->canViewEmployeeRecords($actor, $subject),

            default => false,
        };
    }

    private function canEditSchedule(AuthenticatedActorInterface $actor, ?AreaId $targetAreaId): bool
    {
        $role = $actor->getPrimaryRole();

        if ($role === UserRole::Leitung) {
            return true;
        }

        if ($role !== UserRole::Planer) {
            return false;
        }

        $allowedAreaIds = $actor->getAllowedAreaIds();
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($targetAreaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($targetAreaId)) {
                return true;
            }
        }

        return false;
    }

    private function canViewEmployeeRecords(AuthenticatedActorInterface $actor, FacilityAccessSubject $subject): bool
    {
        if ($subject->staffId === null) {
            return false;
        }

        $role = $actor->getPrimaryRole();
        if ($role === UserRole::Leitung) {
            return true;
        }

        if ($role !== UserRole::Mitarbeiter) {
            return false;
        }

        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($subject->staffId);
    }
}
