<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\StaffMemberRecord;

final readonly class ScheduleViewPolicy
{
    public const int MIN_DETAIL_LEVEL = 1;
    public const int MAX_DETAIL_LEVEL = 6;
    public const string MASKED_ABSENCE_LABEL = 'Abwesend';

    /** @var array<int, string> */
    private const array DETAIL_LEVEL_LABELS = [
        1 => 'Stufe 1: Dienstzeiten (Oeffentlich)',
        2 => 'Stufe 2: + Pausen',
        3 => 'Stufe 3: + Tages-/Wochenstunden & Soll',
        4 => 'Stufe 4: + Ueberstundensaldo',
        5 => 'Stufe 5: + Resturlaub, AZV & RT',
        6 => 'Stufe 6: Vollstaendig (+ BU, K, KK, KA, KO)',
    ];

    public function maxDetailLevelForActor(AuthenticatedActorInterface $actor): int
    {
        return match ($actor->getPrimaryRole()) {
            UserRole::Admin, UserRole::Leitung => 6,
            UserRole::Planer => 3,
            UserRole::Mitarbeiter => 1,
        };
    }

    public function resolveDetailLevel(
        AuthenticatedActorInterface $actor,
        ?int $requestedLevel,
        int $facilityDefault,
    ): int {
        $max = $this->maxDetailLevelForActor($actor);
        $target = $requestedLevel ?? $facilityDefault;

        return max(self::MIN_DETAIL_LEVEL, min($max, $target));
    }

    /**
     * @return array<int, string>
     */
    public function availableDetailLevels(AuthenticatedActorInterface $actor): array
    {
        $max = $this->maxDetailLevelForActor($actor);
        $available = [];

        for ($level = self::MIN_DETAIL_LEVEL; $level <= $max; ++$level) {
            $available[$level] = self::DETAIL_LEVEL_LABELS[$level];
        }

        return $available;
    }

    public function canViewSensitive(AuthenticatedActorInterface $actor): bool
    {
        return in_array($actor->getPrimaryRole(), [UserRole::Admin, UserRole::Leitung], true);
    }

    public function canViewPlanningMetrics(AuthenticatedActorInterface $actor, bool $isOwnRow): bool
    {
        if ($isOwnRow) {
            return true;
        }

        return in_array($actor->getPrimaryRole(), [UserRole::Admin, UserRole::Leitung, UserRole::Planer], true);
    }

    public function canViewBalances(AuthenticatedActorInterface $actor, bool $isOwnRow): bool
    {
        return $this->canViewSensitive($actor) || $isOwnRow;
    }

    public function canEditAny(AuthenticatedActorInterface $actor): bool
    {
        return in_array($actor->getPrimaryRole(), [UserRole::Admin, UserRole::Leitung, UserRole::Planer], true);
    }

    public function canEditFacilityNotices(AuthenticatedActorInterface $actor): bool
    {
        $role = $actor->getPrimaryRole();
        if (in_array($role, [UserRole::Admin, UserRole::Leitung], true)) {
            return true;
        }

        return $role === UserRole::Planer && $actor->getAllowedAreaIds() === [];
    }

    public function canEditOvertimeCorrections(AuthenticatedActorInterface $actor): bool
    {
        return in_array($actor->getPrimaryRole(), [UserRole::Admin, UserRole::Leitung], true);
    }

    public function canEditStaffRow(AuthenticatedActorInterface $actor, StaffMemberRecord $staff): bool
    {
        $role = $actor->getPrimaryRole();
        if (in_array($role, [UserRole::Admin, UserRole::Leitung], true)) {
            return true;
        }

        if ($role !== UserRole::Planer) {
            return false;
        }

        $allowedAreaIds = $actor->getAllowedAreaIds();
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($staff->areaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($staff->areaId)) {
                return true;
            }
        }

        return false;
    }

    public function shouldMaskSensitiveNote(
        AuthenticatedActorInterface $actor,
        StaffMemberRecord $staff,
        bool $isOwnRow,
    ): bool {
        if ($this->canViewSensitive($actor) || $isOwnRow) {
            return false;
        }

        if ($actor->getPrimaryRole() === UserRole::Mitarbeiter) {
            return true;
        }

        return !$this->canEditStaffRow($actor, $staff);
    }

    public function isOwnStaffRow(AuthenticatedActorInterface $actor, StaffMemberRecord $staff): bool
    {
        $linkedStaffId = $actor->getLinkedStaffId();

        return $linkedStaffId !== null && $linkedStaffId->equals($staff->id);
    }
}
