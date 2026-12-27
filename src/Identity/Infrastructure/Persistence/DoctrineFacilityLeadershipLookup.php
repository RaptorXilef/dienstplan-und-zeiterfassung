<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Identity\FacilityLeadContactSummary;
use App\Contracts\Identity\FacilityLeadershipLookupInterface;
use App\Contracts\Identity\RegionalLeadSummary;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineFacilityLeadershipLookup implements FacilityLeadershipLookupInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RegionalLeadScopeLookupInterface $regionalLeadScopeLookup,
    ) {
    }

    public function findFacilityLeadsByFacilityIds(array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $facilityIds,
        )));

        /** @var list<UserEntity> $users */
        $users = $this->entityManager->createQueryBuilder()
            ->select('u', 'pg')
            ->from(UserEntity::class, 'u')
            ->leftJoin('u.permissionGroup', 'pg')
            ->where('u.facilityId IN (:facilityIds)')
            ->setParameter('facilityIds', $idStrings)
            ->getQuery()
            ->getResult();

        /** @var array<string, list<FacilityLeadContactSummary>> $grouped */
        $grouped = [];
        foreach ($idStrings as $facilityIdString) {
            $grouped[$facilityIdString] = [];
        }

        foreach ($users as $user) {
            if ($user->highestRole() !== UserRole::Leitung) {
                continue;
            }
            $userFacilityId = $user->getFacilityId()?->toString();
            if ($userFacilityId === null || !isset($grouped[$userFacilityId])) {
                continue;
            }

            $grouped[$userFacilityId][] = new FacilityLeadContactSummary(
                displayName: $user->getDisplayName(),
                isActive: $user->isActive(),
            );
        }

        foreach ($grouped as $facilityKey => $leads) {
            usort(
                $leads,
                static function (FacilityLeadContactSummary $a, FacilityLeadContactSummary $b): int {
                    if ($a->isActive !== $b->isActive) {
                        return $a->isActive ? -1 : 1;
                    }

                    return self::compareLabels($a->displayName, $b->displayName);
                },
            );
            $grouped[$facilityKey] = $leads;
        }

        return $grouped;
    }

    public function findRegionalLeadsByCarrierId(CarrierId $carrierId): array
    {
        /** @var list<UserEntity> $users */
        $users = $this->entityManager->createQueryBuilder()
            ->select('u', 'pg')
            ->from(UserEntity::class, 'u')
            ->leftJoin('u.permissionGroup', 'pg')
            ->where('u.carrierId = :carrierId')
            ->setParameter('carrierId', $carrierId->toString())
            ->getQuery()
            ->getResult();

        /** @var list<UserEntity> $regionalLeads */
        $regionalLeads = [];
        /** @var list<UserId> $regionalLeadUserIds */
        $regionalLeadUserIds = [];

        foreach ($users as $user) {
            if ($user->highestRole() !== UserRole::RegionalLead) {
                continue;
            }
            $regionalLeads[] = $user;
            $regionalLeadUserIds[] = $user->getActorUserId();
        }

        if ($regionalLeads === []) {
            return [];
        }

        $assignedByUser = $this->regionalLeadScopeLookup->findAssignedFacilityIdsByUserIds($regionalLeadUserIds);

        $result = [];
        foreach ($regionalLeads as $lead) {
            $userIdString = $lead->getActorUserId()->toString();
            $assignedIds = array_map(
                static fn (FacilityId $facilityId): string => $facilityId->toString(),
                $assignedByUser[$userIdString] ?? [],
            );

            $result[] = new RegionalLeadSummary(
                displayName: $lead->getDisplayName(),
                isActive: $lead->isActive(),
                assignedFacilityIds: $assignedIds,
            );
        }

        usort(
            $result,
            static function (RegionalLeadSummary $a, RegionalLeadSummary $b): int {
                if ($a->isActive !== $b->isActive) {
                    return $a->isActive ? -1 : 1;
                }

                return self::compareLabels($a->displayName, $b->displayName);
            },
        );

        return $result;
    }

    private static function compareLabels(string $left, string $right): int
    {
        $normalize = static fn (string $value): string => strtr(
            mb_strtolower(trim($value), 'UTF-8'),
            ['ae' => 'ae', 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'],
        );

        $cmp = strcmp($normalize($left), $normalize($right));

        return $cmp !== 0 ? $cmp : strcmp($left, $right);
    }
}
