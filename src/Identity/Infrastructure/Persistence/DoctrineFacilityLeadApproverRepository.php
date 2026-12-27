<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\FacilityLeadApproverEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineFacilityLeadApproverRepository implements LeadApproverManagerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FacilityDirectoryInterface $facilityDirectory,
        private UserRepositoryInterface $userRepository,
        private RegionalLeadScopeLookupInterface $regionalLeadScopeLookup,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function findPersistedApproverUserIds(FacilityId $facilityId): array
    {
        /** @var list<FacilityLeadApproverEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(FacilityLeadApproverEntity::class, 'a')
            ->where('a.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('a.createdAt', \SortDirection::Ascending)
            ->addOrderBy('a.userId', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (FacilityLeadApproverEntity $row): UserId => $row->getUserId(),
            $rows,
        );
    }

    public function findEligibleApproverCandidates(FacilityId $facilityId): array
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || $facility->carrierId === null) {
            return [];
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $candidates = [];

        foreach ($this->userRepository->findByCarrierId($facility->carrierId) as $user) {
            if (!$user->isEffectivelyActive($now)) {
                continue;
            }

            $role = $user->highestRole();
            if ($role === UserRole::RegionalLead) {
                if (!$this->regionalLeadScopeLookup->isFacilityAssigned($user->getId(), $facilityId)) {
                    continue;
                }
            } elseif ($role !== UserRole::Carrier) {
                continue;
            }

            $candidates[] = [
                'id' => $user->getId()->toString(),
                'displayName' => $user->getDisplayName(),
                'email' => $user->getEmail(),
                'roleValue' => $role->value,
                'roleLabel' => $role->label(),
            ];
        }

        usort(
            $candidates,
            static fn (array $left, array $right): int => [
                $left['roleValue'] === UserRole::RegionalLead->value ? 0 : 1,
                mb_strtolower($left['displayName']),
                mb_strtolower($left['email']),
                $left['id'],
            ] <=> [
                $right['roleValue'] === UserRole::RegionalLead->value ? 0 : 1,
                mb_strtolower($right['displayName']),
                mb_strtolower($right['email']),
                $right['id'],
            ],
        );

        return $candidates;
    }

    public function findActiveApproverSummaries(FacilityId $facilityId): array
    {
        $persistedIds = $this->findPersistedApproverUserIds($facilityId);
        if ($persistedIds === []) {
            return [];
        }

        /** @var array<string, true> $persistedMap */
        $persistedMap = [];
        foreach ($persistedIds as $userId) {
            $persistedMap[$userId->toString()] = true;
        }

        $summaries = [];
        foreach ($this->findEligibleApproverCandidates($facilityId) as $candidate) {
            if (!isset($persistedMap[$candidate['id']])) {
                continue;
            }

            $summaries[] = [
                'id' => $candidate['id'],
                'displayName' => $candidate['displayName'],
                'roleValue' => $candidate['roleValue'],
                'roleLabel' => $candidate['roleLabel'],
            ];
        }

        return $summaries;
    }

    public function findActiveApproverFacilityIdsForUser(UserId $userId, array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $user = $this->userRepository->findById($userId);
        if ($user === null || !$user->isEffectivelyActive($now)) {
            return [];
        }

        $role = $user->highestRole();
        if ($role !== UserRole::Carrier && $role !== UserRole::RegionalLead) {
            return [];
        }

        $facilityIdStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $facilityIds,
        )));

        /** @var list<FacilityLeadApproverEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(FacilityLeadApproverEntity::class, 'a')
            ->where('a.userId = :userId')
            ->andWhere('a.facilityId IN (:facilityIds)')
            ->setParameter('userId', $userId->toString())
            ->setParameter('facilityIds', $facilityIdStrings)
            ->getQuery()
            ->getResult();

        if ($rows === []) {
            return [];
        }

        /** @var array<string, true>|null $regionalAssignedMap */
        $regionalAssignedMap = null;
        if ($role === UserRole::RegionalLead) {
            $regionalAssignedMap = [];
            foreach ($this->regionalLeadScopeLookup->findAssignedFacilityIds($userId) as $assignedFacilityId) {
                $regionalAssignedMap[$assignedFacilityId->toString()] = true;
            }
        }

        $eligibleFacilityIds = [];
        foreach ($rows as $row) {
            $fid = $row->getFacilityIdString();
            if ($regionalAssignedMap !== null && !isset($regionalAssignedMap[$fid])) {
                continue;
            }
            $eligibleFacilityIds[] = $fid;
        }

        return array_values(array_unique($eligibleFacilityIds));
    }

    public function replaceApprovers(FacilityId $facilityId, array $userIds): void
    {
        /** @var array<string, UserId> $desired */
        $desired = [];
        foreach ($userIds as $userId) {
            $desired[$userId->toString()] = $userId;
        }

        /** @var list<FacilityLeadApproverEntity> $existingRows */
        $existingRows = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(FacilityLeadApproverEntity::class, 'a')
            ->where('a.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->getQuery()
            ->getResult();

        /** @var array<string, true> $existingMap */
        $existingMap = [];
        $changed = false;

        foreach ($existingRows as $row) {
            $uid = $row->getUserIdString();
            if (!isset($desired[$uid])) {
                $this->entityManager->remove($row);
                $changed = true;
            } else {
                $existingMap[$uid] = true;
            }
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ($desired as $uid => $userId) {
            if (!isset($existingMap[$uid])) {
                $this->entityManager->persist(new FacilityLeadApproverEntity($facilityId, $userId, $now));
                $changed = true;
            }
        }

        if ($changed) {
            $this->entityManager->flush();
        }
    }

    public function clearForFacility(FacilityId $facilityId): int
    {
        /** @var list<FacilityLeadApproverEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(FacilityLeadApproverEntity::class, 'a')
            ->where('a.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->getQuery()
            ->getResult();

        if ($rows === []) {
            return 0;
        }

        foreach ($rows as $row) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();

        return count($rows);
    }

    public function clearForUser(UserId $userId): int
    {
        /** @var list<FacilityLeadApproverEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(FacilityLeadApproverEntity::class, 'a')
            ->where('a.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->getResult();

        if ($rows === []) {
            return 0;
        }

        foreach ($rows as $row) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();

        return count($rows);
    }

    public function clearForUserExceptFacilities(UserId $userId, array $retainedFacilityIds): int
    {
        if ($retainedFacilityIds === []) {
            return $this->clearForUser($userId);
        }

        /** @var array<string, true> $retainedMap */
        $retainedMap = [];
        foreach ($retainedFacilityIds as $facilityId) {
            $retainedMap[$facilityId->toString()] = true;
        }

        /** @var list<FacilityLeadApproverEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(FacilityLeadApproverEntity::class, 'a')
            ->where('a.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->getResult();

        $deleted = 0;
        foreach ($rows as $row) {
            if (!isset($retainedMap[$row->getFacilityIdString()])) {
                $this->entityManager->remove($row);
                ++$deleted;
            }
        }

        if ($deleted > 0) {
            $this->entityManager->flush();
        }

        return $deleted;
    }
}
