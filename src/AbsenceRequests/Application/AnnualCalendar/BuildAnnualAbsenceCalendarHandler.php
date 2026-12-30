<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\AnnualCalendar;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AnnualCalendarAbsenceEntry;
use App\AbsenceRequests\Domain\AnnualCalendarDay;
use App\AbsenceRequests\Domain\AnnualCalendarProjection;
use App\AbsenceRequests\Domain\AnnualCalendarRequestInput;
use App\AbsenceRequests\Domain\AnnualCalendarSickInput;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCatalog;

final readonly class BuildAnnualAbsenceCalendarHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceQuotaRuleRepositoryInterface $quotaRuleRepository,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private SickLeaveRecordRepositoryInterface $sickLeaveRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ClockInterface $clock,
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private AbsenceQuotaEvaluator $quotaEvaluator = new AbsenceQuotaEvaluator(),
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
    ) {
    }

    /**
     * Builds the full 12-month management annual calendar in O(1) batched queries.
     *
     * @param ?array<int, WorkspaceSnapshot> $preloadedSnapshotsByYear
     * @param ?array<string, string>         $preloadedAreasById
     */
    public function handle(
        BuildAnnualAbsenceCalendarQuery $query,
        ?array $preloadedSnapshotsByYear = null,
        ?array $preloadedAreasById = null,
    ): AnnualCalendarProjection {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessAnnualCalendar($query->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung fuer den Team-Jahreskalender.');
        }

        $year = $this->clampYear($query->year, $facility->planningYear);

        $areasById = $preloadedAreasById;
        if ($areasById === null) {
            $areasById = [];
            foreach ($this->facilityDirectory->findAreasByFacilityId($query->facilityId) as $area) {
                $areasById[$area->id->toString()] = $area->name;
            }
        }

        $allowedAreaIds = $this->resolveEffectiveAllowedAreaIds($query->actor);
        $selectedAreaId = $this->resolveSelectedAreaId($query->requestedAreaId, $allowedAreaIds, $areasById);

        $yearStartIso = sprintf('%04d-01-01', $year);
        $yearEndIso = sprintf('%04d-12-31', $year);
        $yearStart = WorkdayRangeExpander::parseIsoDate($yearStartIso, 'Startdatum');
        $yearEnd = WorkdayRangeExpander::parseIsoDate($yearEndIso, 'Enddatum');

        $isoYears = array_values(array_unique(array_merge(
            [$year],
            $this->rangeExpander->resolveIsoYears($yearStartIso, $yearEndIso),
        )));

        $snapshotsByYear = $preloadedSnapshotsByYear ?? [];
        $missingYears = array_values(array_diff($isoYears, array_keys($snapshotsByYear)));
        if ($missingYears !== []) {
            foreach ($this->workspaceSupport->loadSnapshotsForYears($query->facilityId, $missingYears) as $yr => $snap) {
                $snapshotsByYear[$yr] = $snap;
            }
        }

        return $this->computeProjection(
            facility: $facility,
            actor: $query->actor,
            year: $year,
            selectedAreaId: $selectedAreaId,
            allowedAreaIds: $allowedAreaIds,
            snapshotsByYear: $snapshotsByYear,
            areasById: $areasById,
            fromDate: $yearStart,
            toDate: $yearEnd,
            fromDateIso: $yearStartIso,
            toDateIso: $yearEndIso,
        );
    }

    /**
     * Loads a single day's detail payload for the CSP-safe <dialog> JSON endpoint with identical
     * RBAC, area-scope, and Art. 9 DSGVO ScheduleViewSensitive enforcement.
     *
     * @return array<string, mixed>
     */
    public function loadDayPayload(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $dateIso,
        ?string $requestedAreaId,
    ): array {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessAnnualCalendar($actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung fuer den Team-Jahreskalender.');
        }

        try {
            $date = WorkdayRangeExpander::parseIsoDate($dateIso, 'Datum');
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $year = (int) $date->format('Y');
        if ($year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new AbsenceRequestsValidationException('Das gewaehlte Jahr liegt ausserhalb des gueltigen Planungszeitraums.');
        }

        /** @var array<string, string> $areasById */
        $areasById = [];
        foreach ($this->facilityDirectory->findAreasByFacilityId($facilityId) as $area) {
            $areasById[$area->id->toString()] = $area->name;
        }

        $allowedAreaIds = $this->resolveEffectiveAllowedAreaIds($actor);
        $selectedAreaId = $this->resolveSelectedAreaId($requestedAreaId, $allowedAreaIds, $areasById);

        $isoYears = array_values(array_unique(array_merge(
            [$year],
            $this->rangeExpander->resolveIsoYears($dateIso, $dateIso),
        )));
        $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($facilityId, $isoYears);

        $dayBundle = $this->computeProjectionWithContext(
            facility: $facility,
            actor: $actor,
            year: $year,
            selectedAreaId: $selectedAreaId,
            allowedAreaIds: $allowedAreaIds,
            snapshotsByYear: $snapshotsByYear,
            areasById: $areasById,
            fromDate: $date,
            toDate: $date,
            fromDateIso: $dateIso,
            toDateIso: $dateIso,
        );

        $projection = $dayBundle['projection'];
        $day = $projection->daysByDateIso[$dateIso] ?? null;
        if ($day === null) {
            throw new AbsenceRequestsNotFoundException('Tag wurde im Jahreskalender nicht gefunden.');
        }

        $pendingDecisionsByRequestId = $this->buildPendingDecisionMetadata(
            facility: $facility,
            actor: $actor,
            dateIso: $dateIso,
            day: $day,
            requestEntities: $dayBundle['requestEntities'],
            ruleDefinitions: $dayBundle['ruleDefinitions'],
            primarySnapshotsByYear: $snapshotsByYear,
            areasById: $areasById,
            effectiveScheduleCatalog: $dayBundle['effectiveScheduleCatalog'],
        );

        return $this->serializeDayPayload(
            facilityId: $facilityId,
            day: $day,
            canViewSensitive: $projection->canViewSensitive,
            pendingDecisionsByRequestId: $pendingDecisionsByRequestId,
        );
    }

    /**
     * @param list<AreaId>                  $allowedAreaIds
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     * @param array<string, string>         $areasById
     */
    private function computeProjection(
        FacilitySummary $facility,
        AuthenticatedActorInterface $actor,
        int $year,
        ?AreaId $selectedAreaId,
        array $allowedAreaIds,
        array $snapshotsByYear,
        array $areasById,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
        string $fromDateIso,
        string $toDateIso,
    ): AnnualCalendarProjection {
        return $this->computeProjectionWithContext(
            facility: $facility,
            actor: $actor,
            year: $year,
            selectedAreaId: $selectedAreaId,
            allowedAreaIds: $allowedAreaIds,
            snapshotsByYear: $snapshotsByYear,
            areasById: $areasById,
            fromDate: $fromDate,
            toDate: $toDate,
            fromDateIso: $fromDateIso,
            toDateIso: $toDateIso,
        )['projection'];
    }

    /**
     * @param list<AreaId>                  $allowedAreaIds
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     * @param array<string, string>         $areasById
     *
     * @return array{
     *     projection: AnnualCalendarProjection,
     *     requestEntities: list<AbsenceRequestEntity>,
     *     ruleDefinitions: list<QuotaRuleDefinition>,
     *     effectiveScheduleCatalog: ScheduleCodeCatalog,
     * }
     */
    private function computeProjectionWithContext(
        FacilitySummary $facility,
        AuthenticatedActorInterface $actor,
        int $year,
        ?AreaId $selectedAreaId,
        array $allowedAreaIds,
        array $snapshotsByYear,
        array $areasById,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
        string $fromDateIso,
        string $toDateIso,
    ): array {
        $canViewSensitive = $actor->hasEffectivePermission(Permission::ScheduleViewSensitive);
        $noticesByYearWeek = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);

        $requestEntities = $this->absenceRequestRepository->findOverlappingRangeByStatuses(
            facilityId: $facility->id,
            fromDate: $fromDate,
            toDate: $toDate,
            statuses: [
                AbsenceRequestStatus::Approved,
                AbsenceRequestStatus::CancellationRequested,
                AbsenceRequestStatus::Pending,
            ],
        );

        $requestInputs = array_map(
            static fn (AbsenceRequestEntity $req): AnnualCalendarRequestInput => new AnnualCalendarRequestInput(
                requestId: $req->getId(),
                staffId: $req->getStaffId(),
                type: $req->getType(),
                status: $req->getStatus(),
                startDateIso: $req->getStartDateIso(),
                endDateIso: $req->getEndDateIso(),
                effectiveLabel: $req->getEffectiveLabel(),
                customCode: $req->getCustomCode(),
                recordedByManagement: $req->isRecordedByManagement(),
                employeeConfirmationStatus: $req->getEmployeeConfirmationStatus(),
                hourlyWindow: $req->getHourlyWindowFormatted(),
            ),
            $requestEntities,
        );

        $sickEntities = $this->sickLeaveRepository->findOverlappingRange(
            facilityId: $facility->id,
            fromDate: $fromDate,
            toDate: $toDate,
        );

        $sickInputs = array_map(
            static fn (SickLeaveRecordEntity $sick): AnnualCalendarSickInput => new AnnualCalendarSickInput(
                staffId: $sick->getStaffId(),
                sickLeaveType: $sick->getSickLeaveType(),
                startDateIso: $sick->getStartDateIso(),
                endDateIso: $sick->getEndDateIso(),
            ),
            $sickEntities,
        );

        /** @var array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff */
        $outgoingSecondmentsByStaff = [];
        if ($this->secondmentLookup !== null) {
            foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($facility->id, $fromDateIso, $toDateIso) as $sec) {
                $outgoingSecondmentsByStaff[$sec->staffId][] = $sec;
            }
        }

        $ruleDefinitions = array_map(
            static fn (AbsenceQuotaRuleEntity $rule): QuotaRuleDefinition => $rule->toDefinition(),
            $this->quotaRuleRepository->findByFacility($facility->id),
        );

        $primarySnapshot = $snapshotsByYear[$year] ?? $snapshotsByYear[$facility->planningYear] ?? reset($snapshotsByYear) ?: null;
        $effectiveScheduleCatalog = $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates ?? []);

        $projection = $this->quotaEvaluator->buildManagementAnnualCalendar(
            year: $year,
            selectedAreaId: $selectedAreaId,
            allowedAreaIds: $allowedAreaIds,
            snapshotsByYear: $snapshotsByYear,
            absenceRequests: $requestInputs,
            sickLeaves: $sickInputs,
            outgoingSecondmentsByStaff: $outgoingSecondmentsByStaff,
            rules: $ruleDefinitions,
            areasById: $areasById,
            facilityDayNoticesByYearWeek: $noticesByYearWeek,
            canViewSensitive: $canViewSensitive,
            todayIso: $this->clock->today()->format('Y-m-d'),
            effectiveScheduleCodeCatalog: $effectiveScheduleCatalog,
        );

        return [
            'projection' => $projection,
            'requestEntities' => $requestEntities,
            'ruleDefinitions' => $ruleDefinitions,
            'effectiveScheduleCatalog' => $effectiveScheduleCatalog,
        ];
    }

    /**
     * Computes decision permissions, full date ranges, and live 3-tier quota checks across ALL
     * request workdays in O(1) batched DB queries for pending entries visible on the clicked day.
     *
     * @param list<AbsenceRequestEntity>    $requestEntities
     * @param list<QuotaRuleDefinition>     $ruleDefinitions
     * @param array<int, WorkspaceSnapshot> $primarySnapshotsByYear
     * @param array<string, string>         $areasById
     *
     * @return array<string, array{
     *     startDateIso: string,
     *     endDateIso: string,
     *     dateRangeLabel: string,
     *     canDecide: bool,
     *     decideUrl: ?string,
     *     quotaEvaluation: array{
     *         hasConflict: bool,
     *         conflictSummary: ?string,
     *         conflicts: list<array{
     *             dateIso: string,
     *             dateGerman: string,
     *             tier: string,
     *             ruleName: string,
     *             scopeLabel: string,
     *             currentCount: int,
     *             maxAllowed: int,
     *             message: string,
     *         }>,
     *     },
     * }>
     */
    private function buildPendingDecisionMetadata(
        FacilitySummary $facility,
        AuthenticatedActorInterface $actor,
        string $dateIso,
        AnnualCalendarDay $day,
        array $requestEntities,
        array $ruleDefinitions,
        array $primarySnapshotsByYear,
        array $areasById,
        ScheduleCodeCatalog $effectiveScheduleCatalog,
    ): array {
        /** @var array<string, AbsenceRequestEntity> $pendingEntitiesById */
        $pendingEntitiesById = [];
        foreach ($requestEntities as $req) {
            if ($req->getStatus() === AbsenceRequestStatus::Pending) {
                $pendingEntitiesById[$req->getId()] = $req;
            }
        }

        /** @var list<AbsenceRequestEntity> $visiblePendingEntities */
        $visiblePendingEntities = [];
        foreach ($day->entries as $entry) {
            if ($entry->isPending && $entry->requestId !== null && isset($pendingEntitiesById[$entry->requestId])) {
                $visiblePendingEntities[] = $pendingEntitiesById[$entry->requestId];
            }
        }

        if ($visiblePendingEntities === []) {
            return [];
        }

        $unionStartIso = $dateIso;
        $unionEndIso = $dateIso;
        $hasNonHourly = false;
        foreach ($visiblePendingEntities as $req) {
            $reqStart = $req->getStartDateIso();
            $reqEnd = $req->getEndDateIso();
            if ($reqStart < $unionStartIso) {
                $unionStartIso = $reqStart;
            }
            if ($reqEnd > $unionEndIso) {
                $unionEndIso = $reqEnd;
            }
            if (!$req->getType()->isHourly()) {
                $hasNonHourly = true;
            }
        }

        $unionSnapshotsByYear = $primarySnapshotsByYear;
        $unionIsoYears = $this->rangeExpander->resolveIsoYears($unionStartIso, $unionEndIso);
        $missingYears = array_values(array_diff($unionIsoYears, array_keys($unionSnapshotsByYear)));
        if ($missingYears !== []) {
            foreach ($this->workspaceSupport->loadSnapshotsForYears($facility->id, $missingYears) as $yr => $snap) {
                $unionSnapshotsByYear[$yr] = $snap;
            }
        }

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($unionSnapshotsByYear as $snapshot) {
            foreach ($snapshot->staffMembers as $member) {
                $memberKey = $member->id->toString();
                if (!isset($staffById[$memberKey])) {
                    $staffById[$memberKey] = $member;
                }
            }
        }

        $noticesByYearWeek = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($unionSnapshotsByYear);
        $occupiedAbsences = $hasNonHourly
            ? $this->workspaceSupport->collectOccupiedAbsences(
                facilityId: $facility->id,
                fromDateIso: $unionStartIso,
                toDateIso: $unionEndIso,
                snapshotsByYear: $unionSnapshotsByYear,
                facilityDayNoticesByYearWeek: $noticesByYearWeek,
                effectiveScheduleCodeCatalog: $effectiveScheduleCatalog,
            )
            : [];

        $metadata = [];
        foreach ($visiblePendingEntities as $req) {
            $staff = $staffById[$req->getStaffIdString()] ?? null;
            $areaId = $staff?->areaId;
            $areaName = $areaId !== null ? ($areasById[$areaId->toString()] ?? null) : null;
            $areaDisplay = ($areaName !== null && trim($areaName) !== '') ? trim($areaName) : 'Bereich';

            $canDecide = $this->accessPolicy->canDecideAbsenceRequestForStaff($actor, $facility, $req->getStaffId())
                && $this->accessPolicy->isWithinPlanerAreaScope($actor, $areaId);

            $startDateIso = $req->getStartDateIso();
            $endDateIso = $req->getEndDateIso();
            $startGerman = $req->getStartDate()->format('d.m.Y');
            $endGerman = $req->getEndDate()->format('d.m.Y');
            $dateRangeLabel = $startDateIso === $endDateIso
                ? $startGerman
                : sprintf('%s - %s', $startGerman, $endGerman);

            if ($req->getType()->isHourly()) {
                $quotaEvaluation = [
                    'hasConflict' => false,
                    'conflictSummary' => null,
                    'conflicts' => [],
                ];
            } else {
                $workdays = $this->rangeExpander->expand($startDateIso, $endDateIso, $noticesByYearWeek);
                $result = $this->quotaEvaluator->evaluate(
                    requestedWorkdays: $workdays,
                    requesterStaffId: $req->getStaffId(),
                    requesterAreaId: $areaId,
                    requesterAreaName: $areaName,
                    existingAbsences: $occupiedAbsences,
                    rules: $ruleDefinitions,
                );

                /** @var list<array{dateIso: string, dateGerman: string, tier: string, ruleName: string, scopeLabel: string, currentCount: int, maxAllowed: int, message: string}> $conflicts */
                $conflicts = [];
                foreach ($workdays as $index => $slot) {
                    $dayEval = $result->days[$index] ?? null;
                    if ($dayEval === null) {
                        continue;
                    }

                    $dateGerman = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum')->format('d.m.Y');

                    if ($dayEval->isAreaOverQuota && $dayEval->areaMaxAllowed !== null) {
                        $ruleName = $dayEval->areaRuleName ?? $dayEval->activeRuleName ?? 'Kontingent';
                        $scopeLabel = $dayEval->isAreaOverride
                            ? sprintf('Bereich %s (Bereichs-Ausnahme)', $areaDisplay)
                            : sprintf('Bereich %s', $areaDisplay);
                        $conflicts[] = [
                            'dateIso' => $slot->dateIso,
                            'dateGerman' => $dateGerman,
                            'tier' => $dayEval->isAreaOverride ? 'area_specific' : 'general_area',
                            'ruleName' => $ruleName,
                            'scopeLabel' => $scopeLabel,
                            'currentCount' => $dayEval->areaCurrentCount,
                            'maxAllowed' => $dayEval->areaMaxAllowed,
                            'message' => sprintf(
                                "Verletzt Regel '%s' am %s - %s (%d/%d belegt)",
                                $ruleName,
                                $dateGerman,
                                $scopeLabel,
                                $dayEval->areaCurrentCount,
                                $dayEval->areaMaxAllowed,
                            ),
                        ];
                    }

                    if ($dayEval->isFacilityOverQuota && $dayEval->facilityMaxAllowed !== null) {
                        $ruleName = $dayEval->facilityRuleName ?? $dayEval->activeRuleName ?? 'Haus-Limit';
                        $conflicts[] = [
                            'dateIso' => $slot->dateIso,
                            'dateGerman' => $dateGerman,
                            'tier' => 'global_facility',
                            'ruleName' => $ruleName,
                            'scopeLabel' => 'Haus gesamt',
                            'currentCount' => $dayEval->facilityCurrentCount,
                            'maxAllowed' => $dayEval->facilityMaxAllowed,
                            'message' => sprintf(
                                "Verletzt Regel '%s' am %s - Haus gesamt (%d/%d belegt)",
                                $ruleName,
                                $dateGerman,
                                $dayEval->facilityCurrentCount,
                                $dayEval->facilityMaxAllowed,
                            ),
                        ];
                    }
                }

                $conflictSummary = null;
                if ($conflicts !== []) {
                    $messages = array_column($conflicts, 'message');
                    if (count($messages) <= 2) {
                        $conflictSummary = implode(' | ', $messages);
                    } else {
                        $conflictSummary = sprintf(
                            '%s (+ %d weitere Verstoesse)',
                            implode(' | ', array_slice($messages, 0, 2)),
                            count($messages) - 2,
                        );
                    }
                }

                $quotaEvaluation = [
                    'hasConflict' => $conflicts !== [],
                    'conflictSummary' => $conflictSummary,
                    'conflicts' => $conflicts,
                ];
            }

            $metadata[$req->getId()] = [
                'startDateIso' => $startDateIso,
                'endDateIso' => $endDateIso,
                'dateRangeLabel' => $dateRangeLabel,
                'canDecide' => $canDecide,
                'decideUrl' => $canDecide
                    ? sprintf('/facilities/%s/requests/%s/decide', $facility->id->toString(), $req->getId())
                    : null,
                'quotaEvaluation' => $quotaEvaluation,
            ];
        }

        return $metadata;
    }

    /**
     * @return list<AreaId>
     */
    private function resolveEffectiveAllowedAreaIds(AuthenticatedActorInterface $actor): array
    {
        if ($actor->highestRole() !== UserRole::Planer) {
            return [];
        }

        return $actor->getAllowedAreaIds();
    }

    /**
     * @param list<AreaId>          $allowedAreaIds
     * @param array<string, string> $areasById
     */
    private function resolveSelectedAreaId(?string $rawAreaId, array $allowedAreaIds, array $areasById): ?AreaId
    {
        $trimmed = $rawAreaId !== null ? trim($rawAreaId) : '';
        if ($trimmed === '') {
            return null;
        }

        try {
            $areaId = AreaId::fromString($trimmed);
        } catch (\InvalidArgumentException $e) {
            throw new AbsenceRequestsValidationException('Ungueltige Bereichs-ID.', previous: $e);
        }

        if ($allowedAreaIds !== []) {
            $allowed = false;
            foreach ($allowedAreaIds as $allowedAreaId) {
                if ($allowedAreaId->equals($areaId)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                throw new AbsenceRequestsAccessDeniedException('Kein Zugriff auf diesen Bereich im Jahreskalender.');
            }
        }

        if (!isset($areasById[$areaId->toString()])) {
            return null;
        }

        return $areaId;
    }

    private function clampYear(int $requestedYear, int $fallbackYear): int
    {
        if ($requestedYear >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $requestedYear <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            return $requestedYear;
        }

        return $fallbackYear;
    }

    /**
     * @param array<string, array{
     *     startDateIso: string,
     *     endDateIso: string,
     *     dateRangeLabel: string,
     *     canDecide: bool,
     *     decideUrl: ?string,
     *     quotaEvaluation: array{
     *         hasConflict: bool,
     *         conflictSummary: ?string,
     *         conflicts: list<array{
     *             dateIso: string,
     *             dateGerman: string,
     *             tier: string,
     *             ruleName: string,
     *             scopeLabel: string,
     *             currentCount: int,
     *             maxAllowed: int,
     *             message: string,
     *         }>,
     *     },
     * }> $pendingDecisionsByRequestId
     *
     * @return array<string, mixed>
     */
    private function serializeDayPayload(
        FacilityId $facilityId,
        AnnualCalendarDay $day,
        bool $canViewSensitive,
        array $pendingDecisionsByRequestId = [],
    ): array {
        $ruleStatusPayload = null;
        if ($day->ruleStatus !== null) {
            $ruleStatusPayload = [
                'ruleName' => $day->ruleStatus->ruleName,
                'areaRuleName' => $day->ruleStatus->areaRuleName,
                'facilityRuleName' => $day->ruleStatus->facilityRuleName,
                'isAreaSpecificOverride' => $day->ruleStatus->isAreaSpecificOverride,
                'areaName' => $day->ruleStatus->areaName,
                'areaCurrentCount' => $day->ruleStatus->areaCurrentCount,
                'areaMaxAllowed' => $day->ruleStatus->areaMaxAllowed,
                'areaRemainingSlots' => $day->ruleStatus->areaRemainingSlots(),
                'isAreaReached' => $day->ruleStatus->isAreaReached,
                'isAreaTight' => $day->ruleStatus->isAreaTight,
                'facilityCurrentCount' => $day->ruleStatus->facilityCurrentCount,
                'facilityMaxAllowed' => $day->ruleStatus->facilityMaxAllowed,
                'facilityRemainingSlots' => $day->ruleStatus->facilityRemainingSlots(),
                'isFacilityReached' => $day->ruleStatus->isFacilityReached,
                'isFacilityTight' => $day->ruleStatus->isFacilityTight,
            ];
        }

        $entriesPayload = array_map(
            static function (AnnualCalendarAbsenceEntry $entry) use ($canViewSensitive, $pendingDecisionsByRequestId): array {
                $pendingMeta = ($entry->isPending && $entry->requestId !== null)
                    ? ($pendingDecisionsByRequestId[$entry->requestId] ?? null)
                    : null;

                return [
                    'staffDisplayName' => $entry->staffDisplayName,
                    'areaName' => $entry->areaName,
                    'category' => $entry->category,
                    'typeLabel' => $entry->typeLabel,
                    'shortCode' => $entry->shortCode,
                    'isPending' => $entry->isPending,
                    'isSick' => $canViewSensitive && $entry->isSick,
                    'recordedByManagement' => $entry->recordedByManagement,
                    'confirmationStatus' => $entry->confirmationStatus,
                    'confirmationLabel' => $entry->confirmationLabel,
                    'hourlyWindow' => $entry->hourlyWindow,
                    'requestId' => $entry->isPending ? $entry->requestId : null,
                    'startDateIso' => $pendingMeta['startDateIso'] ?? null,
                    'endDateIso' => $pendingMeta['endDateIso'] ?? null,
                    'dateRangeLabel' => $pendingMeta['dateRangeLabel'] ?? null,
                    'canDecide' => $pendingMeta['canDecide'] ?? false,
                    'decideUrl' => $pendingMeta['decideUrl'] ?? null,
                    'csrfToken' => null,
                    'quotaEvaluation' => $pendingMeta['quotaEvaluation'] ?? null,
                ];
            },
            $day->entries,
        );

        return [
            'dateIso' => $day->dateIso,
            'dateGerman' => $day->dateGerman,
            'weekdayShort' => $day->weekdayShort,
            'isWeekend' => $day->isWeekend,
            'isHoliday' => $day->isHoliday,
            'holidayLabel' => $day->holidayLabel,
            'status' => $day->status,
            'canViewSensitive' => $canViewSensitive,
            'approvedCount' => $day->approvedCount,
            'sickCount' => $canViewSensitive ? $day->sickCount : 0,
            'pendingCount' => $day->pendingCount,
            'ruleStatus' => $ruleStatusPayload,
            'entries' => $entriesPayload,
            'approvalsUrl' => sprintf('/facilities/%s/requests?tab=approvals', $facilityId->toString()),
        ];
    }
}
