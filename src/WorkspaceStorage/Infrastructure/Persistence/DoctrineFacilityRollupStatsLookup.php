<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence;

use App\Contracts\Workspace\FacilityRollupStats;
use App\Contracts\Workspace\FacilityRollupStatsLookupInterface;
use App\SharedKernel\Domain\FacilityId;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineFacilityRollupStatsLookup implements FacilityRollupStatsLookupInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function summarizeForFacilities(
        array $facilityIds,
        int $planningYear,
        int $currentIsoWeek,
        int $nextIsoWeek,
        int $nextIsoWeekYear,
    ): array {
        if ($facilityIds === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $facilityIds,
        )));

        /** @var list<array{facilityId: string, staffCount: int|string}> $staffRows */
        $staffRows = $this->entityManager->createQueryBuilder()
            ->select('s.facilityId AS facilityId, COUNT(s.id) AS staffCount')
            ->from(StaffMemberEntity::class, 's')
            ->where('s.facilityId IN (:facilityIds)')
            ->andWhere('s.planningYear = :planningYear')
            ->andWhere('s.isActive = :isActive')
            ->groupBy('s.facilityId')
            ->setParameter('facilityIds', $idStrings)
            ->setParameter('planningYear', $planningYear)
            ->setParameter('isActive', true)
            ->getQuery()
            ->getArrayResult();

        /** @var array<string, int> $staffCountByFacility */
        $staffCountByFacility = [];
        foreach ($staffRows as $row) {
            $staffCountByFacility[$row['facilityId']] = (int) $row['staffCount'];
        }

        /** @var list<array{facilityId: string, planningYear: int|string, weekNumber: int|string, publishedAt: ?\DateTimeImmutable}> $weekRows */
        $weekRows = $this->entityManager->createQueryBuilder()
            ->select('w.facilityId AS facilityId, w.planningYear AS planningYear, w.weekNumber AS weekNumber, w.publishedAt AS publishedAt')
            ->from(WeekScheduleEntity::class, 'w')
            ->where('w.facilityId IN (:facilityIds)')
            ->andWhere('(w.planningYear = :currentYear AND w.weekNumber = :currentWeek) OR (w.planningYear = :nextYear AND w.weekNumber = :nextWeek)')
            ->setParameter('facilityIds', $idStrings)
            ->setParameter('currentYear', $planningYear)
            ->setParameter('currentWeek', $currentIsoWeek)
            ->setParameter('nextYear', $nextIsoWeekYear)
            ->setParameter('nextWeek', $nextIsoWeek)
            ->getQuery()
            ->getArrayResult();

        $currentKey = sprintf('%d-%d', $planningYear, $currentIsoWeek);
        $nextKey = sprintf('%d-%d', $nextIsoWeekYear, $nextIsoWeek);

        /** @var array<string, array<string, true>> $publishedWeeksByFacility */
        $publishedWeeksByFacility = [];
        foreach ($weekRows as $row) {
            if ($row['publishedAt'] === null) {
                continue;
            }
            $weekKey = sprintf('%d-%d', (int) $row['planningYear'], (int) $row['weekNumber']);
            $publishedWeeksByFacility[$row['facilityId']][$weekKey] = true;
        }

        $result = [];
        foreach ($idStrings as $facilityIdString) {
            $published = $publishedWeeksByFacility[$facilityIdString] ?? [];
            $unpublishedCount = 0;
            if (!isset($published[$currentKey])) {
                ++$unpublishedCount;
            }
            if ($nextKey !== $currentKey && !isset($published[$nextKey])) {
                ++$unpublishedCount;
            }

            $result[$facilityIdString] = new FacilityRollupStats(
                activeStaffCount: $staffCountByFacility[$facilityIdString] ?? 0,
                unpublishedCurrentAndNextWeekCount: $unpublishedCount,
            );
        }

        return $result;
    }
}
