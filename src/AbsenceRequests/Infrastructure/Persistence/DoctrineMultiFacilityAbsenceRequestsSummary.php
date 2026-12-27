<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence;

use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\AbsenceRequests\FacilityAbsenceRequestsRollup;
use App\Contracts\AbsenceRequests\MultiFacilityAbsenceRequestsSummaryInterface;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineMultiFacilityAbsenceRequestsSummary implements MultiFacilityAbsenceRequestsSummaryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function summarizeForFacilities(array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $facilityIds,
        )));

        $absenceCounts = $this->countByFacility(
            entityClass: AbsenceRequestEntity::class,
            facilityIds: $idStrings,
            condition: 'e.status IN (:statuses)',
            params: ['statuses' => [AbsenceRequestStatus::Pending, AbsenceRequestStatus::CancellationRequested]],
        );

        $timeCorrectionCounts = $this->countByFacility(
            entityClass: TimeCorrectionRequestEntity::class,
            facilityIds: $idStrings,
            condition: 'e.status = :status',
            params: ['status' => TimeCorrectionRequestStatus::Pending],
        );

        $remoteWorkCounts = $this->countByFacility(
            entityClass: RemoteWorkAuthorizationRequestEntity::class,
            facilityIds: $idStrings,
            condition: 'e.status = :status',
            params: ['status' => RemoteWorkRequestStatus::Pending],
        );

        $karenzCounts = $this->countByFacility(
            entityClass: SickLeaveRecordEntity::class,
            facilityIds: $idStrings,
            condition: 'e.sickLeaveType = :sickLeaveType',
            params: ['sickLeaveType' => SickLeaveType::Karenztag],
        );

        $result = [];
        foreach ($idStrings as $facilityIdString) {
            $result[$facilityIdString] = new FacilityAbsenceRequestsRollup(
                pendingAbsenceRequestsCount: $absenceCounts[$facilityIdString] ?? 0,
                pendingTimeCorrectionRequestsCount: $timeCorrectionCounts[$facilityIdString] ?? 0,
                pendingRemoteWorkRequestsCount: $remoteWorkCounts[$facilityIdString] ?? 0,
                openKarenzSickLeavesCount: $karenzCounts[$facilityIdString] ?? 0,
            );
        }

        return $result;
    }

    /**
     * @param class-string         $entityClass
     * @param list<string>         $facilityIds
     * @param array<string, mixed> $params
     *
     * @return array<string, int>
     */
    private function countByFacility(
        string $entityClass,
        array $facilityIds,
        string $condition,
        array $params,
    ): array {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e.facilityId AS facilityId, COUNT(e.id) AS totalCount')
            ->from($entityClass, 'e')
            ->where('e.facilityId IN (:facilityIds)')
            ->andWhere($condition)
            ->groupBy('e.facilityId')
            ->setParameter('facilityIds', $facilityIds);

        foreach ($params as $name => $value) {
            $qb->setParameter($name, $value);
        }

        /** @var list<array{facilityId: string, totalCount: int|string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['facilityId']] = (int) $row['totalCount'];
        }

        return $counts;
    }
}
