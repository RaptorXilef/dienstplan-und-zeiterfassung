<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Infrastructure\Security\PersonalHomeFacilityGuard;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, FacilityAccessSubject>
 */
final class FacilityAccessVoter extends Voter
{
    public function __construct(
        private readonly ?FacilityDirectoryInterface $facilityDirectory = null,
        private readonly ?ClockInterface $clock = null,
        private readonly ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
        private readonly ?StaffHomeFacilityLookupInterface $staffHomeFacilityLookup = null,
    ) {
    }

    public function supportsAttribute(string $attribute): bool
    {
        $permission = Permission::tryFrom($attribute);

        return $permission !== null && $permission->isFacilityScopedPermission();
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

        if ($actor instanceof UserEntity) {
            $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if (!$actor->isEffectivelyActive($now)) {
                return false;
            }
        }

        $permission = Permission::tryFrom($attribute);
        if ($permission === null || !$permission->isFacilityScopedPermission()) {
            return false;
        }

        if (!$this->isWithinTenantScope($actor, $subject)) {
            return $this->voteOnPersonalHomeFacility($actor, $permission, $subject);
        }

        if ($permission === Permission::EmployeeViewOwnRecords) {
            return $this->canViewEmployeeRecords($actor, $subject);
        }

        if ($permission === Permission::ScheduleEdit) {
            return $this->canEditSchedule($actor, $subject->areaId);
        }

        if ($permission === Permission::TimeTrackingClockOwn) {
            return $this->canClockOwn($actor, $subject);
        }

        if ($permission === Permission::TimeTrackingEditRetroactive) {
            return $this->canEditTimeTrackingRetroactive($actor, $subject->areaId);
        }

        if ($permission === Permission::AbsenceRequestSubmitOwn) {
            return $this->canSubmitOwnAbsenceRequest($actor, $subject);
        }

        if ($permission === Permission::DayEventSubmitOwn) {
            return $this->canSubmitOwnDayEvent($actor, $subject);
        }

        if ($permission === Permission::FacilityExportData) {
            return $this->canExportFacilityData($actor);
        }

        return $actor->hasEffectivePermission($permission);
    }

    private function canExportFacilityData(AuthenticatedActorInterface $actor): bool
    {
        if (!$actor->hasEffectivePermission(Permission::FacilityExportData)) {
            return false;
        }

        if ($actor->highestRole() === UserRole::Planer && $actor->getAllowedAreaIds() !== []) {
            return false;
        }

        return true;
    }

    private function isWithinTenantScope(AuthenticatedActorInterface $actor, FacilityAccessSubject $subject): bool
    {
        if ($actor->isSystemAdmin()) {
            return true;
        }

        if ($actor->highestRole() === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId === null) {
                return false;
            }

            $facilityCarrierId = $subject->carrierId
                ?? $this->facilityDirectory?->findSummaryById($subject->facilityId)?->carrierId;

            return $facilityCarrierId !== null && $actorCarrierId->equals($facilityCarrierId);
        }

        if ($actor->highestRole() === UserRole::RegionalLead) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId === null || $this->regionalLeadScopeLookup === null) {
                return false;
            }

            $facilityCarrierId = $subject->carrierId
                ?? $this->facilityDirectory?->findSummaryById($subject->facilityId)?->carrierId;
            if ($facilityCarrierId === null || !$actorCarrierId->equals($facilityCarrierId)) {
                return false;
            }

            return $this->regionalLeadScopeLookup->isFacilityAssigned($actor->getActorUserId(), $subject->facilityId);
        }

        $actorFacilityId = $actor->getFacilityId();

        return $actorFacilityId !== null && $actorFacilityId->equals($subject->facilityId);
    }

    private function voteOnPersonalHomeFacility(
        AuthenticatedActorInterface $actor,
        Permission $permission,
        FacilityAccessSubject $subject,
    ): bool {
        // Facility-wide ScheduleViewPublic (team schedule) is NEVER granted via personal-home fallback;
        // strictly-own ?view=personal access is explicitly enforced in ScheduleController / ReportingAccessPolicy.
        if ($permission === Permission::ScheduleViewPublic) {
            return false;
        }

        $guard = new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory);

        return $guard->canPerformOwnSelfService(
            actor: $actor,
            facilityId: $subject->facilityId,
            permission: $permission,
            facilityCarrierId: $subject->carrierId,
            targetStaffId: $subject->staffId,
        );
    }

    private function canEditSchedule(AuthenticatedActorInterface $actor, ?AreaId $targetAreaId): bool
    {
        if (!$actor->hasEffectivePermission(Permission::ScheduleEdit)) {
            return false;
        }

        if ($actor->highestRole() !== UserRole::Planer) {
            return true;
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

        if ($actor->hasEffectivePermission(Permission::ScheduleViewSensitive)) {
            return true;
        }

        if (!$actor->hasEffectivePermission(Permission::EmployeeViewOwnRecords)) {
            return false;
        }

        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($subject->staffId);
    }

    private function canClockOwn(AuthenticatedActorInterface $actor, FacilityAccessSubject $subject): bool
    {
        if (!$actor->hasEffectivePermission(Permission::TimeTrackingClockOwn)) {
            return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
                ->canPerformOwnSelfService(
                    actor: $actor,
                    facilityId: $subject->facilityId,
                    permission: Permission::TimeTrackingClockOwn,
                    facilityCarrierId: $subject->carrierId,
                    targetStaffId: $subject->staffId,
                );
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            return false;
        }

        if ($subject->staffId !== null) {
            return $linkedStaffId->equals($subject->staffId);
        }

        return true;
    }

    private function canEditTimeTrackingRetroactive(AuthenticatedActorInterface $actor, ?AreaId $targetAreaId): bool
    {
        if (!$actor->hasEffectivePermission(Permission::TimeTrackingEditRetroactive)) {
            return false;
        }

        if ($actor->highestRole() !== UserRole::Planer) {
            return true;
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

    private function canSubmitOwnAbsenceRequest(AuthenticatedActorInterface $actor, FacilityAccessSubject $subject): bool
    {
        if (!$actor->hasEffectivePermission(Permission::AbsenceRequestSubmitOwn)) {
            return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
                ->canPerformOwnSelfService(
                    actor: $actor,
                    facilityId: $subject->facilityId,
                    permission: Permission::AbsenceRequestSubmitOwn,
                    facilityCarrierId: $subject->carrierId,
                    targetStaffId: $subject->staffId,
                );
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            return false;
        }

        if ($subject->staffId !== null) {
            return $linkedStaffId->equals($subject->staffId);
        }

        return true;
    }

    private function canSubmitOwnDayEvent(AuthenticatedActorInterface $actor, FacilityAccessSubject $subject): bool
    {
        if (!$actor->hasEffectivePermission(Permission::DayEventSubmitOwn)) {
            return (new PersonalHomeFacilityGuard($this->staffHomeFacilityLookup, $this->facilityDirectory))
                ->canPerformOwnSelfService(
                    actor: $actor,
                    facilityId: $subject->facilityId,
                    permission: Permission::DayEventSubmitOwn,
                    facilityCarrierId: $subject->carrierId,
                    targetStaffId: $subject->staffId,
                );
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            return false;
        }

        if ($subject->staffId !== null) {
            return $linkedStaffId->equals($subject->staffId);
        }

        return true;
    }
}
