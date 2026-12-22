<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\SubmitAbsenceRequest;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;

final readonly class SubmitAbsenceRequestHandler
{
    public const string AUTO_APPROVE_DISPLAY_NAME = 'Automatisch (Einrichtungsregel)';

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceQuotaRuleRepositoryInterface $quotaRuleRepository,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private AbsenceQuotaEvaluator $quotaEvaluator = new AbsenceQuotaEvaluator(),
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
    ) {
    }

    public function handle(SubmitAbsenceRequestCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canSubmitOwn($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Stellen eigener Abwesenheitsantraege.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new AbsenceRequestsAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        if ($command->type === AbsenceRequestType::Azv && !$facility->effectiveAzvEnabled) {
            throw new AbsenceRequestsValidationException('AZV ist fuer diese Einrichtung aktuell deaktiviert und kann nicht neu beantragt werden.');
        }
        if ($command->type === AbsenceRequestType::Regenerationstag && !$facility->effectiveRtEnabled) {
            throw new AbsenceRequestsValidationException('Regenerationstage (RT) sind fuer diese Einrichtung aktuell deaktiviert und koennen nicht neu beantragt werden.');
        }
        if ($command->type === AbsenceRequestType::Bildungsurlaub && !$facility->effectiveBuEnabled) {
            throw new AbsenceRequestsValidationException('Bildungsurlaub (BU) ist fuer diese Einrichtung aktuell deaktiviert und kann nicht neu beantragt werden.');
        }

        try {
            $startDate = WorkdayRangeExpander::parseIsoDate($command->startDateIso, 'Startdatum');
            $endDate = WorkdayRangeExpander::parseIsoDate($command->endDateIso, 'Enddatum');
            $isoYears = $this->rangeExpander->resolveIsoYears($command->startDateIso, $command->endDateIso);
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $startHour = null;
        $startMinute = null;
        $endHour = null;
        $endMinute = null;
        $hourlyRange = null;

        if ($command->type === AbsenceRequestType::OvertimeReductionHourly) {
            $hourlyRange = $this->parseHourlyRange($command->startTime, $command->endTime);
            $startHour = $hourlyRange->start->hour;
            $startMinute = $hourlyRange->start->minute;
            $endHour = $hourlyRange->end->hour;
            $endMinute = $hourlyRange->end->minute;
        }

        $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($command->facilityId, $isoYears);
        $noticesByYearWeek = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);

        $resolvedCustomCode = null;
        $resolvedCustomCodeLabel = null;
        if ($command->type === AbsenceRequestType::CustomCode) {
            $rawCustomCode = $command->customCode !== null ? trim($command->customCode) : '';
            if ($rawCustomCode === '') {
                throw new AbsenceRequestsValidationException('Bitte waehlen Sie eine gueltige Code-Vorlage aus.');
            }
            $primarySnapshot = $snapshotsByYear[$facility->planningYear] ?? reset($snapshotsByYear) ?: null;
            $effectiveCatalog = $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates ?? []);
            $customDef = $effectiveCatalog->findRequestableCustomDefinition($rawCustomCode);
            if ($customDef === null) {
                throw new AbsenceRequestsValidationException('Die gewaehlte Code-Vorlage ist fuer diese Einrichtung nicht als Antrag freigegeben.');
            }
            $resolvedCustomCode = $customDef->code;
            $resolvedCustomCodeLabel = $customDef->fullName;
        }

        try {
            $workdays = $this->rangeExpander->expand($command->startDateIso, $command->endDateIso, $noticesByYearWeek);
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        if ($workdays === []) {
            throw new AbsenceRequestsValidationException('Der gewaehlte Zeitraum enthaelt keine zu planenden Werktage (Mo-Fr ausserhalb von Feiertagen).');
        }

        $staff = $this->workspaceSupport->findStaffMember($snapshotsByYear, $linkedStaffId);
        if ($staff === null) {
            $fallbackSnapshots = $this->workspaceSupport->loadSnapshotsForYears($command->facilityId, [$facility->planningYear]);
            $staff = $this->workspaceSupport->findStaffMember($fallbackSnapshots, $linkedStaffId);
        }

        $areaName = null;
        if ($staff?->areaId !== null) {
            foreach ($this->facilityDirectory->findAreasByFacilityId($command->facilityId) as $area) {
                if ($area->id->equals($staff->areaId)) {
                    $areaName = $area->name;
                    break;
                }
            }
        }

        $occupied = $this->workspaceSupport->collectOccupiedAbsences(
            facilityId: $command->facilityId,
            fromDateIso: $command->startDateIso,
            toDateIso: $command->endDateIso,
            snapshotsByYear: $snapshotsByYear,
            facilityDayNoticesByYearWeek: $noticesByYearWeek,
        );

        $ruleDefinitions = array_map(
            static fn (AbsenceQuotaRuleEntity $rule): QuotaRuleDefinition => $rule->toDefinition(),
            $this->quotaRuleRepository->findByFacility($command->facilityId),
        );

        $quotaResult = $this->quotaEvaluator->evaluate(
            requestedWorkdays: $workdays,
            requesterStaffId: $linkedStaffId,
            requesterAreaId: $staff?->areaId,
            requesterAreaName: $areaName,
            existingAbsences: $occupied,
            rules: $ruleDefinitions,
        );

        $now = $this->clock->now();

        try {
            $entity = new AbsenceRequestEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $command->facilityId,
                staffId: $linkedStaffId,
                requestedByUserId: $command->actor->getActorUserId(),
                type: $command->type,
                startDate: $startDate,
                endDate: $endDate,
                startHour: $startHour,
                startMinute: $startMinute,
                endHour: $endHour,
                endMinute: $endMinute,
                employeeNote: $command->employeeNote,
                quotaExceededAtSubmission: $quotaResult->hasQuotaConflict,
                quotaWarningSummary: $quotaResult->warningSummary,
                createdAt: $now,
                customCode: $resolvedCustomCode,
                customCodeLabel: $resolvedCustomCodeLabel,
            );
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        // Optional facility auto-approval for hourly overtime reduction when no quota conflict exists
        if (
            $command->type === AbsenceRequestType::OvertimeReductionHourly
            && $facility->autoApproveHourlyOvertimeReduction
            && !$quotaResult->hasQuotaConflict
        ) {
            $entity->approve(
                decidedByUserId: null,
                decidedByDisplayName: self::AUTO_APPROVE_DISPLAY_NAME,
                decidedAt: $now,
            );

            $this->workspaceSupport->applyWorkdaysToSnapshots(
                snapshotsByYear: $snapshotsByYear,
                staffId: $linkedStaffId,
                workdays: $workdays,
                type: $command->type,
                hourlyWindow: $hourlyRange,
            );
        }

        $this->absenceRequestRepository->save($entity);

        return $entity;
    }

    private function parseHourlyRange(?string $rawStart, ?string $rawEnd): TimeRange
    {
        $trimmedStart = $rawStart !== null ? trim($rawStart) : '';
        $trimmedEnd = $rawEnd !== null ? trim($rawEnd) : '';

        if ($trimmedStart === '' || $trimmedEnd === '') {
            throw new AbsenceRequestsValidationException('Bitte geben Sie fuer stundenweisen Mehrzeitabbau sowohl Start- als auch Enduhrzeit (HH:MM) an.');
        }

        try {
            $range = new TimeRange(
                start: TimeOfDay::fromString($trimmedStart),
                end: TimeOfDay::fromString($trimmedEnd),
            );
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException('Ungueltige Uhrzeitangabe fuer den stundenweisen Mehrzeitabbau (Format HH:MM erwartet).', previous: $exception);
        }

        if (!$range->isValid()) {
            throw new AbsenceRequestsValidationException('Die Enduhrzeit muss nach der Startuhrzeit liegen.');
        }

        return $range;
    }
}
