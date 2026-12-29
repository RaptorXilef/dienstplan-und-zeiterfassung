<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\FacilityAutomationConfigEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\OvertimeCreditEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class DatabaseWorkspaceAdapter implements PlanningWorkspaceRepositoryInterface, MultiYearWorkspaceCatalogInterface, ScopedWorkspaceWriterInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FacilityDirectoryInterface $facilityDirectory,
        private IdGeneratorInterface $idGenerator,
        private WorkspaceSnapshotSerializer $serializer,
    ) {
    }

    public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return null;
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facilityId);
        $facilityIdString = $facilityId->toString();

        /** @var list<StaffMemberEntity> $staffEntities */
        $staffEntities = $this->entityManager->getRepository(StaffMemberEntity::class)->findBy(
            ['facilityId' => $facilityIdString, 'planningYear' => $planningYear],
            ['sortOrder' => 'ASC', 'displayName' => 'ASC'],
        );

        /** @var list<WeekScheduleEntity> $weekEntities */
        $weekEntities = $this->entityManager->getRepository(WeekScheduleEntity::class)->findBy(
            ['facilityId' => $facilityIdString, 'planningYear' => $planningYear],
            ['weekNumber' => 'ASC'],
        );

        /** @var list<EmployeeWeekEntryEntity> $entryEntities */
        $entryEntities = $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->findBy(
            ['facilityId' => $facilityIdString, 'planningYear' => $planningYear],
            ['weekNumber' => 'ASC', 'staffId' => 'ASC'],
        );

        $staffMembers = array_map(
            static fn (StaffMemberEntity $entity): StaffMemberRecord => $entity->toRecord(),
            $staffEntities,
        );

        /** @var array<int, list<EmployeeWeekRecord>> $entriesByWeek */
        $entriesByWeek = [];
        foreach ($entryEntities as $entryEntity) {
            $weekNumber = $entryEntity->getWeekNumber();
            $entriesByWeek[$weekNumber][] = new EmployeeWeekRecord(
                staffId: $entryEntity->getStaffId(),
                days: $this->serializer->daysFromArray($entryEntity->getDaysData()),
                weeklyWorkDaysOverride: $entryEntity->getWeeklyWorkDaysOverride(),
                extraRowVisible: $entryEntity->isExtraRowVisible(),
            );
        }

        /** @var array<int, WeekScheduleEntity> $weekByNumber */
        $weekByNumber = [];
        foreach ($weekEntities as $weekEntity) {
            $weekByNumber[$weekEntity->getWeekNumber()] = $weekEntity;
        }

        $allWeekNumbers = array_values(array_unique(array_merge(
            array_keys($weekByNumber),
            array_keys($entriesByWeek),
        )));
        sort($allWeekNumbers);

        $weeks = [];
        foreach ($allWeekNumbers as $weekNumber) {
            $weekEntity = $weekByNumber[$weekNumber] ?? null;
            $notices = $weekEntity !== null
                ? $weekEntity->getFacilityDayNotices()
                : [];
            $rows = $entriesByWeek[$weekNumber] ?? [];
            $publishedSnapshotJson = $weekEntity?->getPublishedSnapshotJson();
            $publishedSnapshot = $publishedSnapshotJson !== null
                ? $this->serializer->publishedSnapshotFromArray($publishedSnapshotJson)
                : null;

            $weeks[] = new WeekScheduleRecord(
                weekNumber: $weekNumber,
                facilityDayNotices: $notices,
                employeeRows: $rows,
                publishedAt: $weekEntity?->getPublishedAt(),
                publishedByUserId: $weekEntity?->getPublishedByUserId(),
                publishedSnapshot: $publishedSnapshot,
            );
        }

        /** @var ?FacilityAutomationConfigEntity $automationEntity */
        $automationEntity = $this->entityManager->getRepository(FacilityAutomationConfigEntity::class)->findOneBy([
            'facilityId' => $facilityIdString,
            'planningYear' => $planningYear,
        ]);

        $automationConfig = $automationEntity !== null
            ? $this->serializer->automationConfigFromArray($automationEntity->toSerializedArray())
            : null;

        $overtimeCredits = $this->loadOvertimeCreditsForYear($facilityIdString, $planningYear);

        return new WorkspaceSnapshot(
            facilityId: $facility->id,
            planningYear: $planningYear,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: $staffMembers,
            weeks: $weeks,
            schemaVersion: WorkspaceSnapshot::CURRENT_SCHEMA_VERSION,
            automationConfig: $automationConfig,
            customQualifications: $facility->customQualifications,
            customKitaRoles: $facility->customKitaRoles,
            overtimeCredits: $overtimeCredits,
            scheduleCodeTemplates: $facility->facilityScheduleCodes,
        );
    }

    public function save(WorkspaceSnapshot $snapshot): void
    {
        $this->entityManager->wrapInTransaction(function () use ($snapshot): void {
            $facilityId = $snapshot->facilityId;
            $facilityIdString = $facilityId->toString();
            $planningYear = $snapshot->planningYear;

            $this->lockFacilityRowForUpdate($facilityIdString);
            $this->syncStaffMembersList($facilityId, $facilityIdString, $planningYear, $snapshot->staffMembers);
            $this->syncWeeks($facilityId, $facilityIdString, $planningYear, $snapshot);
            $this->syncAutomationConfigRecord($facilityId, $facilityIdString, $planningYear, $snapshot->automationConfig);
            $this->syncOvertimeCredits($facilityIdString, $snapshot);
            $this->entityManager->flush();
        });
    }

    public function saveWeek(FacilityId $facilityId, int $planningYear, WeekScheduleRecord $week): void
    {
        $this->saveWeeks($facilityId, $planningYear, [$week]);
    }

    public function saveWeeks(FacilityId $facilityId, int $planningYear, array $weeks): void
    {
        if ($weeks === []) {
            return;
        }

        /** @var array<int, WeekScheduleRecord> $weeksByNumber */
        $weeksByNumber = [];
        foreach ($weeks as $week) {
            $weeksByNumber[$week->weekNumber] = $week;
        }
        ksort($weeksByNumber);

        $this->entityManager->wrapInTransaction(function () use ($facilityId, $planningYear, $weeksByNumber): void {
            $facilityIdString = $facilityId->toString();
            $useRowLock = !$this->isSqlitePlatform();
            $facilityLocked = false;

            if ($useRowLock) {
                foreach ($weeksByNumber as $weekNumber => $_week) {
                    $existingWeekId = $this->entityManager->getConnection()->fetchOne(
                        'SELECT id FROM week_schedules WHERE facility_id = :facilityId AND planning_year = :planningYear AND week_number = :weekNumber',
                        [
                            'facilityId' => $facilityIdString,
                            'planningYear' => $planningYear,
                            'weekNumber' => $weekNumber,
                        ],
                    );

                    if ($existingWeekId === false) {
                        $this->lockFacilityRowForUpdate($facilityIdString);
                        $facilityLocked = true;
                        break;
                    }
                }
            }

            foreach ($weeksByNumber as $week) {
                $this->upsertWeekInternal($facilityId, $planningYear, $week, $facilityLocked);
            }

            $this->entityManager->flush();
        });
    }

    public function deleteWeek(FacilityId $facilityId, int $planningYear, int $weekNumber): void
    {
        $this->entityManager->wrapInTransaction(function () use ($facilityId, $planningYear, $weekNumber): void {
            $this->deleteWeekInternal($facilityId, $planningYear, $weekNumber);
            $this->entityManager->flush();
        });
    }

    public function initializeYearIfEmpty(
        FacilityId $facilityId,
        int $planningYear,
        array $staffMembers,
        ?AutomationConfigRecord $automationConfig = null,
    ): bool {
        /** @var bool $initialized */
        $initialized = $this->entityManager->wrapInTransaction(function () use (
            $facilityId,
            $planningYear,
            $staffMembers,
            $automationConfig,
        ): bool {
            $created = $this->initializeYearIfEmptyInternal(
                facilityId: $facilityId,
                planningYear: $planningYear,
                staffMembers: $staffMembers,
                automationConfig: $automationConfig,
            );
            $this->entityManager->flush();

            return $created;
        });

        return $initialized;
    }

    public function saveWeekWithRosterFallback(
        FacilityId $facilityId,
        int $planningYear,
        WeekScheduleRecord $week,
        bool $shouldPersistWeek,
        array $fallbackStaffMembers,
        ?AutomationConfigRecord $fallbackAutomationConfig = null,
    ): void {
        $this->entityManager->wrapInTransaction(function () use (
            $facilityId,
            $planningYear,
            $week,
            $shouldPersistWeek,
            $fallbackStaffMembers,
            $fallbackAutomationConfig,
        ): void {
            $this->initializeYearIfEmptyInternal(
                facilityId: $facilityId,
                planningYear: $planningYear,
                staffMembers: $fallbackStaffMembers,
                automationConfig: $fallbackAutomationConfig,
            );

            if ($shouldPersistWeek) {
                $this->upsertWeekInternal($facilityId, $planningYear, $week, facilityAlreadyLocked: true);
            } else {
                $this->deleteWeekInternal($facilityId, $planningYear, $week->weekNumber);
            }

            $this->entityManager->flush();
        });
    }

    public function saveStaffMembers(FacilityId $facilityId, int $planningYear, array $staffMembers): void
    {
        $this->entityManager->wrapInTransaction(function () use ($facilityId, $planningYear, $staffMembers): void {
            $facilityIdString = $facilityId->toString();
            $this->lockFacilityRowForUpdate($facilityIdString);
            $this->syncStaffMembersList($facilityId, $facilityIdString, $planningYear, $staffMembers);
            $this->entityManager->flush();
        });
    }

    public function deleteStaffMemberFromYear(FacilityId $facilityId, int $planningYear, StaffId $staffId): void
    {
        $this->entityManager->wrapInTransaction(function () use ($facilityId, $planningYear, $staffId): void {
            $facilityIdString = $facilityId->toString();
            $staffIdString = $staffId->toString();
            $useRowLock = !$this->isSqlitePlatform();

            $this->lockFacilityRowForUpdate($facilityIdString);

            $staffQuery = $this->entityManager->createQueryBuilder()
                ->select('s')
                ->from(StaffMemberEntity::class, 's')
                ->where('s.facilityId = :facilityId')
                ->andWhere('s.planningYear = :planningYear')
                ->andWhere('s.staffId = :staffId')
                ->setParameter('facilityId', $facilityIdString)
                ->setParameter('planningYear', $planningYear)
                ->setParameter('staffId', $staffIdString)
                ->getQuery();
            if ($useRowLock) {
                $staffQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
            }

            /** @var list<StaffMemberEntity> $staffEntities */
            $staffEntities = $staffQuery->getResult();
            foreach ($staffEntities as $staffEntity) {
                $this->entityManager->remove($staffEntity);
            }

            $entryQuery = $this->entityManager->createQueryBuilder()
                ->select('e')
                ->from(EmployeeWeekEntryEntity::class, 'e')
                ->where('e.facilityId = :facilityId')
                ->andWhere('e.planningYear = :planningYear')
                ->andWhere('e.staffId = :staffId')
                ->setParameter('facilityId', $facilityIdString)
                ->setParameter('planningYear', $planningYear)
                ->setParameter('staffId', $staffIdString)
                ->getQuery();
            if ($useRowLock) {
                $entryQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
            }

            /** @var list<EmployeeWeekEntryEntity> $entryEntities */
            $entryEntities = $entryQuery->getResult();
            foreach ($entryEntities as $entryEntity) {
                $this->entityManager->remove($entryEntity);
            }

            $weekQuery = $this->entityManager->createQueryBuilder()
                ->select('w')
                ->from(WeekScheduleEntity::class, 'w')
                ->where('w.facilityId = :facilityId')
                ->andWhere('w.planningYear = :planningYear')
                ->andWhere('w.publishedSnapshotJson IS NOT NULL')
                ->setParameter('facilityId', $facilityIdString)
                ->setParameter('planningYear', $planningYear)
                ->getQuery();
            if ($useRowLock) {
                $weekQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
            }

            /** @var list<WeekScheduleEntity> $publishedWeeks */
            $publishedWeeks = $weekQuery->getResult();
            foreach ($publishedWeeks as $weekEntity) {
                $publishedSnapshotJson = $weekEntity->getPublishedSnapshotJson();
                if ($publishedSnapshotJson === null) {
                    continue;
                }

                $publishedSnapshot = $this->serializer->publishedSnapshotFromArray($publishedSnapshotJson);
                $remainingRows = array_values(array_filter(
                    $publishedSnapshot->employeeRows,
                    static fn (EmployeeWeekRecord $row): bool => !$row->staffId->equals($staffId),
                ));

                if (count($remainingRows) === count($publishedSnapshot->employeeRows)) {
                    continue;
                }

                $updatedPublished = new PublishedWeekSnapshot(
                    facilityDayNotices: $publishedSnapshot->facilityDayNotices,
                    employeeRows: $remainingRows,
                );
                $weekEntity->setPublicationState(
                    publishedAt: $weekEntity->getPublishedAt(),
                    publishedByUserId: $weekEntity->getPublishedByUserId(),
                    publishedSnapshotJson: $this->serializer->publishedSnapshotToArray($updatedPublished),
                );
            }

            $this->entityManager->flush();
        });
    }

    public function saveAutomationConfig(
        FacilityId $facilityId,
        int $planningYear,
        ?AutomationConfigRecord $automationConfig,
    ): void {
        $this->entityManager->wrapInTransaction(function () use ($facilityId, $planningYear, $automationConfig): void {
            $facilityIdString = $facilityId->toString();
            $this->lockFacilityRowForUpdate($facilityIdString);
            $this->syncAutomationConfigRecord($facilityId, $facilityIdString, $planningYear, $automationConfig);
            $this->entityManager->flush();
        });
    }

    public function delete(FacilityId $facilityId, int $planningYear): void
    {
        $this->entityManager->wrapInTransaction(function () use ($facilityId, $planningYear): void {
            $criteria = [
                'facilityId' => $facilityId->toString(),
                'planningYear' => $planningYear,
            ];

            /** @var list<EmployeeWeekEntryEntity> $entries */
            $entries = $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->findBy($criteria);
            foreach ($entries as $entry) {
                $this->entityManager->remove($entry);
            }

            /** @var list<WeekScheduleEntity> $weeks */
            $weeks = $this->entityManager->getRepository(WeekScheduleEntity::class)->findBy($criteria);
            foreach ($weeks as $week) {
                $this->entityManager->remove($week);
            }

            /** @var list<StaffMemberEntity> $staff */
            $staff = $this->entityManager->getRepository(StaffMemberEntity::class)->findBy($criteria);
            foreach ($staff as $member) {
                $this->entityManager->remove($member);
            }

            /** @var list<FacilityAutomationConfigEntity> $automationConfigs */
            $automationConfigs = $this->entityManager->getRepository(FacilityAutomationConfigEntity::class)->findBy($criteria);
            foreach ($automationConfigs as $configEntity) {
                $this->entityManager->remove($configEntity);
            }

            foreach ($this->findOvertimeCreditEntitiesForYear($facilityId->toString(), $planningYear) as $creditEntity) {
                $this->entityManager->remove($creditEntity);
            }

            $this->entityManager->flush();
        });
    }

    public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
    {
        return $this->facilityDirectory->findSummaryById($facilityId) !== null;
    }

    public function isDirty(FacilityId $facilityId, int $planningYear): bool
    {
        return false;
    }

    public function listAvailableYears(FacilityId $facilityId): array
    {
        $facilityIdString = $facilityId->toString();
        $years = [];

        foreach ([
            StaffMemberEntity::class,
            WeekScheduleEntity::class,
            EmployeeWeekEntryEntity::class,
            FacilityAutomationConfigEntity::class,
        ] as $entityClass) {
            /** @var list<array{planningYear: int|string}> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('DISTINCT e.planningYear AS planningYear')
                ->from($entityClass, 'e')
                ->where('e.facilityId = :facilityId')
                ->setParameter('facilityId', $facilityIdString)
                ->getQuery()
                ->getArrayResult();

            foreach ($rows as $row) {
                $year = (int) $row['planningYear'];
                if ($year >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                    $years[$year] = $year;
                }
            }
        }

        /** @var list<OvertimeCreditEntity> $creditEntities */
        $creditEntities = $this->entityManager->getRepository(OvertimeCreditEntity::class)->findBy([
            'facilityId' => $facilityIdString,
        ]);
        foreach ($creditEntities as $creditEntity) {
            $year = (int) $creditEntity->getCreditDate()->format('Y');
            if ($year >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                $years[$year] = $year;
            }
        }

        ksort($years);

        return array_values($years);
    }

    private function isSqlitePlatform(): bool
    {
        return $this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform;
    }

    private function lockFacilityRowForUpdate(string $facilityIdString): void
    {
        if ($this->isSqlitePlatform()) {
            return;
        }

        $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM facility WHERE id = :id FOR UPDATE',
            ['id' => $facilityIdString],
        );
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function initializeYearIfEmptyInternal(
        FacilityId $facilityId,
        int $planningYear,
        array $staffMembers,
        ?AutomationConfigRecord $automationConfig,
    ): bool {
        $facilityIdString = $facilityId->toString();
        $this->lockFacilityRowForUpdate($facilityIdString);

        $existingStaffCount = (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(id) FROM staff_members WHERE facility_id = :facilityId AND planning_year = :planningYear',
            [
                'facilityId' => $facilityIdString,
                'planningYear' => $planningYear,
            ],
        );

        if ($existingStaffCount > 0) {
            return false;
        }

        foreach ($staffMembers as $record) {
            $this->entityManager->persist(new StaffMemberEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $facilityId,
                planningYear: $planningYear,
                record: $record,
            ));
        }

        if ($automationConfig !== null) {
            $existingConfigId = $this->entityManager->getConnection()->fetchOne(
                'SELECT id FROM facility_automation_configs WHERE facility_id = :facilityId AND planning_year = :planningYear',
                [
                    'facilityId' => $facilityIdString,
                    'planningYear' => $planningYear,
                ],
            );

            if ($existingConfigId === false) {
                $this->syncAutomationConfigRecord($facilityId, $facilityIdString, $planningYear, $automationConfig);
            }
        }

        return true;
    }

    private function upsertWeekInternal(
        FacilityId $facilityId,
        int $planningYear,
        WeekScheduleRecord $week,
        bool $facilityAlreadyLocked,
    ): void {
        $facilityIdString = $facilityId->toString();
        $weekNumber = $week->weekNumber;
        $useRowLock = !$this->isSqlitePlatform();

        if ($useRowLock && !$facilityAlreadyLocked) {
            $existingWeekId = $this->entityManager->getConnection()->fetchOne(
                'SELECT id FROM week_schedules WHERE facility_id = :facilityId AND planning_year = :planningYear AND week_number = :weekNumber',
                [
                    'facilityId' => $facilityIdString,
                    'planningYear' => $planningYear,
                    'weekNumber' => $weekNumber,
                ],
            );

            if ($existingWeekId === false) {
                $this->lockFacilityRowForUpdate($facilityIdString);
            }
        }

        $weekQuery = $this->entityManager->createQueryBuilder()
            ->select('w')
            ->from(WeekScheduleEntity::class, 'w')
            ->where('w.facilityId = :facilityId')
            ->andWhere('w.planningYear = :planningYear')
            ->andWhere('w.weekNumber = :weekNumber')
            ->setParameter('facilityId', $facilityIdString)
            ->setParameter('planningYear', $planningYear)
            ->setParameter('weekNumber', $weekNumber)
            ->getQuery();
        $weekQuery->setHint(Query::HINT_REFRESH, true);
        if ($useRowLock) {
            $weekQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var WeekScheduleEntity|null $existingWeek */
        $existingWeek = $weekQuery->getOneOrNullResult();
        $publishedSnapshotJson = $week->publishedSnapshot !== null
            ? $this->serializer->publishedSnapshotToArray($week->publishedSnapshot)
            : null;

        if ($existingWeek !== null) {
            $existingWeek->setFacilityDayNotices($week->facilityDayNotices);
            $existingWeek->setPublicationState(
                publishedAt: $week->publishedAt,
                publishedByUserId: $week->publishedByUserId,
                publishedSnapshotJson: $publishedSnapshotJson,
            );
        } else {
            $this->entityManager->persist(new WeekScheduleEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $facilityId,
                planningYear: $planningYear,
                weekNumber: $weekNumber,
                facilityDayNotices: $week->facilityDayNotices,
                publishedAt: $week->publishedAt,
                publishedByUserId: $week->publishedByUserId,
                publishedSnapshotJson: $publishedSnapshotJson,
            ));
        }

        $entryQuery = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(EmployeeWeekEntryEntity::class, 'e')
            ->where('e.facilityId = :facilityId')
            ->andWhere('e.planningYear = :planningYear')
            ->andWhere('e.weekNumber = :weekNumber')
            ->setParameter('facilityId', $facilityIdString)
            ->setParameter('planningYear', $planningYear)
            ->setParameter('weekNumber', $weekNumber)
            ->getQuery();
        $entryQuery->setHint(Query::HINT_REFRESH, true);
        if ($useRowLock) {
            $entryQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var list<EmployeeWeekEntryEntity> $existingEntries */
        $existingEntries = $entryQuery->getResult();
        /** @var array<string, EmployeeWeekEntryEntity> $existingByStaffId */
        $existingByStaffId = [];
        foreach ($existingEntries as $entryEntity) {
            $existingByStaffId[$entryEntity->getStaffIdString()] = $entryEntity;
        }

        /** @var array<string, true> $keptStaffIds */
        $keptStaffIds = [];
        foreach ($week->employeeRows as $row) {
            $staffKey = $row->staffId->toString();
            $keptStaffIds[$staffKey] = true;
            $daysData = $this->serializer->daysToArray($row->days);

            if (isset($existingByStaffId[$staffKey])) {
                $existingByStaffId[$staffKey]->update(
                    weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
                    extraRowVisible: $row->extraRowVisible,
                    daysData: $daysData,
                );
            } else {
                $this->entityManager->persist(new EmployeeWeekEntryEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $facilityId,
                    planningYear: $planningYear,
                    weekNumber: $weekNumber,
                    staffId: $row->staffId,
                    weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
                    extraRowVisible: $row->extraRowVisible,
                    daysData: $daysData,
                ));
            }
        }

        foreach ($existingByStaffId as $staffKey => $entryEntity) {
            if (!isset($keptStaffIds[$staffKey])) {
                $this->entityManager->remove($entryEntity);
            }
        }
    }

    private function deleteWeekInternal(FacilityId $facilityId, int $planningYear, int $weekNumber): void
    {
        $facilityIdString = $facilityId->toString();
        $useRowLock = !$this->isSqlitePlatform();

        $existingEntryId = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM employee_week_entries WHERE facility_id = :facilityId AND planning_year = :planningYear AND week_number = :weekNumber',
            [
                'facilityId' => $facilityIdString,
                'planningYear' => $planningYear,
                'weekNumber' => $weekNumber,
            ],
        );

        if ($existingEntryId !== false) {
            $entryQuery = $this->entityManager->createQueryBuilder()
                ->select('e')
                ->from(EmployeeWeekEntryEntity::class, 'e')
                ->where('e.facilityId = :facilityId')
                ->andWhere('e.planningYear = :planningYear')
                ->andWhere('e.weekNumber = :weekNumber')
                ->setParameter('facilityId', $facilityIdString)
                ->setParameter('planningYear', $planningYear)
                ->setParameter('weekNumber', $weekNumber)
                ->getQuery();
            if ($useRowLock) {
                $entryQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
            }

            /** @var list<EmployeeWeekEntryEntity> $entries */
            $entries = $entryQuery->getResult();
            foreach ($entries as $entry) {
                $this->entityManager->remove($entry);
            }
        }

        $existingWeekId = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM week_schedules WHERE facility_id = :facilityId AND planning_year = :planningYear AND week_number = :weekNumber',
            [
                'facilityId' => $facilityIdString,
                'planningYear' => $planningYear,
                'weekNumber' => $weekNumber,
            ],
        );

        if ($existingWeekId !== false) {
            $weekQuery = $this->entityManager->createQueryBuilder()
                ->select('w')
                ->from(WeekScheduleEntity::class, 'w')
                ->where('w.facilityId = :facilityId')
                ->andWhere('w.planningYear = :planningYear')
                ->andWhere('w.weekNumber = :weekNumber')
                ->setParameter('facilityId', $facilityIdString)
                ->setParameter('planningYear', $planningYear)
                ->setParameter('weekNumber', $weekNumber)
                ->getQuery();
            if ($useRowLock) {
                $weekQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
            }

            /** @var list<WeekScheduleEntity> $weeks */
            $weeks = $weekQuery->getResult();
            foreach ($weeks as $weekEntity) {
                $this->entityManager->remove($weekEntity);
            }
        }
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function syncStaffMembersList(
        FacilityId $facilityId,
        string $facilityIdString,
        int $planningYear,
        array $staffMembers,
    ): void {
        /** @var list<StaffMemberEntity> $existingList */
        $existingList = $this->entityManager->getRepository(StaffMemberEntity::class)->findBy([
            'facilityId' => $facilityIdString,
            'planningYear' => $planningYear,
        ]);

        /** @var array<string, StaffMemberEntity> $existingById */
        $existingById = [];
        foreach ($existingList as $entity) {
            $existingById[$entity->getStaffIdString()] = $entity;
        }

        /** @var array<string, true> $keptIds */
        $keptIds = [];
        foreach ($staffMembers as $record) {
            $idString = $record->id->toString();
            $keptIds[$idString] = true;

            if (isset($existingById[$idString])) {
                $existingById[$idString]->updateFromRecord($record);
            } else {
                $this->entityManager->persist(new StaffMemberEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $facilityId,
                    planningYear: $planningYear,
                    record: $record,
                ));
            }
        }

        foreach ($existingById as $idString => $entity) {
            if (!isset($keptIds[$idString])) {
                $this->entityManager->remove($entity);
            }
        }
    }

    private function syncWeeks(
        FacilityId $facilityId,
        string $facilityIdString,
        int $planningYear,
        WorkspaceSnapshot $snapshot,
    ): void {
        /** @var list<WeekScheduleEntity> $existingWeeks */
        $existingWeeks = $this->entityManager->getRepository(WeekScheduleEntity::class)->findBy([
            'facilityId' => $facilityIdString,
            'planningYear' => $planningYear,
        ]);

        /** @var array<int, WeekScheduleEntity> $existingWeeksByNumber */
        $existingWeeksByNumber = [];
        foreach ($existingWeeks as $weekEntity) {
            $existingWeeksByNumber[$weekEntity->getWeekNumber()] = $weekEntity;
        }

        /** @var list<EmployeeWeekEntryEntity> $existingEntries */
        $existingEntries = $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->findBy([
            'facilityId' => $facilityIdString,
            'planningYear' => $planningYear,
        ]);

        /** @var array<string, EmployeeWeekEntryEntity> $existingEntriesByKey */
        $existingEntriesByKey = [];
        foreach ($existingEntries as $entryEntity) {
            $key = $entryEntity->getWeekNumber().':'.$entryEntity->getStaffIdString();
            $existingEntriesByKey[$key] = $entryEntity;
        }

        /** @var array<int, true> $keptWeekNumbers */
        $keptWeekNumbers = [];
        /** @var array<string, true> $keptEntryKeys */
        $keptEntryKeys = [];

        foreach ($snapshot->weeks as $weekRecord) {
            $weekNumber = $weekRecord->weekNumber;
            $keptWeekNumbers[$weekNumber] = true;
            $publishedSnapshotJson = $weekRecord->publishedSnapshot !== null
                ? $this->serializer->publishedSnapshotToArray($weekRecord->publishedSnapshot)
                : null;

            if (isset($existingWeeksByNumber[$weekNumber])) {
                $existingWeeksByNumber[$weekNumber]->setFacilityDayNotices($weekRecord->facilityDayNotices);
                $existingWeeksByNumber[$weekNumber]->setPublicationState(
                    publishedAt: $weekRecord->publishedAt,
                    publishedByUserId: $weekRecord->publishedByUserId,
                    publishedSnapshotJson: $publishedSnapshotJson,
                );
            } else {
                $this->entityManager->persist(new WeekScheduleEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $facilityId,
                    planningYear: $planningYear,
                    weekNumber: $weekNumber,
                    facilityDayNotices: $weekRecord->facilityDayNotices,
                    publishedAt: $weekRecord->publishedAt,
                    publishedByUserId: $weekRecord->publishedByUserId,
                    publishedSnapshotJson: $publishedSnapshotJson,
                ));
            }

            foreach ($weekRecord->employeeRows as $row) {
                $entryKey = $weekNumber.':'.$row->staffId->toString();
                $keptEntryKeys[$entryKey] = true;
                $daysData = $this->serializer->daysToArray($row->days);

                if (isset($existingEntriesByKey[$entryKey])) {
                    $existingEntriesByKey[$entryKey]->update(
                        weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
                        extraRowVisible: $row->extraRowVisible,
                        daysData: $daysData,
                    );
                } else {
                    $this->entityManager->persist(new EmployeeWeekEntryEntity(
                        id: $this->idGenerator->generateUuidV7(),
                        facilityId: $facilityId,
                        planningYear: $planningYear,
                        weekNumber: $weekNumber,
                        staffId: $row->staffId,
                        weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
                        extraRowVisible: $row->extraRowVisible,
                        daysData: $daysData,
                    ));
                }
            }
        }

        foreach ($existingWeeksByNumber as $weekNumber => $weekEntity) {
            if (!isset($keptWeekNumbers[$weekNumber])) {
                $this->entityManager->remove($weekEntity);
            }
        }

        foreach ($existingEntriesByKey as $entryKey => $entryEntity) {
            if (!isset($keptEntryKeys[$entryKey])) {
                $this->entityManager->remove($entryEntity);
            }
        }
    }

    private function syncAutomationConfigRecord(
        FacilityId $facilityId,
        string $facilityIdString,
        int $planningYear,
        ?AutomationConfigRecord $automationConfig,
    ): void {
        /** @var ?FacilityAutomationConfigEntity $existing */
        $existing = $this->entityManager->getRepository(FacilityAutomationConfigEntity::class)->findOneBy([
            'facilityId' => $facilityIdString,
            'planningYear' => $planningYear,
        ]);

        if ($automationConfig === null) {
            if ($existing !== null) {
                $this->entityManager->remove($existing);
            }

            return;
        }

        $serialized = $this->serializer->automationConfigToArray($automationConfig);
        $defaultPlanningMode = $serialized['default_planning_mode'];
        $autoSchedulerJson = ($serialized['employee_profiles'] !== [] || $serialized['fairness_policy'] !== null || $serialized['day_event_templates'] !== [] || $defaultPlanningMode !== 'rules')
            ? [
                'employee_profiles' => $serialized['employee_profiles'],
                'fairness_policy' => $serialized['fairness_policy'],
                'day_event_templates' => $serialized['day_event_templates'],
                'default_planning_mode' => $defaultPlanningMode,
            ]
            : null;

        if ($existing !== null) {
            $existing->updatePayload(
                shiftTypesJson: $serialized['shift_types'],
                staffingRulesJson: $serialized['staffing_rules'],
                weekTemplatesJson: $serialized['week_templates'],
                recurringPatternsJson: $serialized['recurring_patterns'],
                rollingRotationsJson: $serialized['rolling_rotations'],
                autoSchedulerJson: $autoSchedulerJson,
            );

            return;
        }

        $this->entityManager->persist(new FacilityAutomationConfigEntity(
            id: $this->idGenerator->generateUuidV7(),
            facilityId: $facilityId,
            planningYear: $planningYear,
            shiftTypesJson: $serialized['shift_types'],
            staffingRulesJson: $serialized['staffing_rules'],
            weekTemplatesJson: $serialized['week_templates'],
            recurringPatternsJson: $serialized['recurring_patterns'],
            rollingRotationsJson: $serialized['rolling_rotations'],
            autoSchedulerJson: $autoSchedulerJson,
        ));
    }

    /**
     * @return list<OvertimeCreditEntity>
     */
    private function findOvertimeCreditEntitiesForYear(string $facilityIdString, int $planningYear): array
    {
        $utc = new \DateTimeZone('UTC');
        $yearStart = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $planningYear), $utc);
        $yearEnd = new \DateTimeImmutable(sprintf('%04d-12-31 00:00:00', $planningYear), $utc);

        /** @var list<OvertimeCreditEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(OvertimeCreditEntity::class, 'c')
            ->where('c.facilityId = :facilityId')
            ->andWhere('c.creditDate >= :yearStart')
            ->andWhere('c.creditDate <= :yearEnd')
            ->setParameter('facilityId', $facilityIdString)
            ->setParameter('yearStart', $yearStart)
            ->setParameter('yearEnd', $yearEnd)
            ->orderBy('c.creditDate', \SortDirection::Descending)
            ->addOrderBy('c.grantedAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    /**
     * @return list<OvertimeCreditRecord>
     */
    private function loadOvertimeCreditsForYear(string $facilityIdString, int $planningYear): array
    {
        return array_map(
            static fn (OvertimeCreditEntity $entity): OvertimeCreditRecord => $entity->toRecord(),
            $this->findOvertimeCreditEntitiesForYear($facilityIdString, $planningYear),
        );
    }

    /**
     * Audit-safe upsert of overtime credits carried by a WorkspaceSnapshot.
     * Never silently hard-deletes existing overtime credit rows.
     */
    private function syncOvertimeCredits(string $facilityIdString, WorkspaceSnapshot $snapshot): void
    {
        if ($snapshot->overtimeCredits === []) {
            return;
        }

        $repo = $this->entityManager->getRepository(OvertimeCreditEntity::class);
        foreach ($snapshot->overtimeCredits as $credit) {
            $normalizedCredit = $credit->facilityId === $facilityIdString
                ? $credit
                : $credit->withFacilityId($facilityIdString);

            /** @var ?OvertimeCreditEntity $existing */
            $existing = $repo->findOneBy([
                'id' => $normalizedCredit->id,
                'facilityId' => $facilityIdString,
            ]);

            if ($existing !== null) {
                $existing->applyRevocationFromRecord($normalizedCredit);
            } else {
                $this->entityManager->persist(new OvertimeCreditEntity($normalizedCredit));
            }
        }
    }
}
