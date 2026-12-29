<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SelfDayEvents;

use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Automation\StaffingCoverageEvaluatorInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\View\DayEventView;

final readonly class EmployeeDayEventsService
{
    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private ?StaffingCoverageEvaluatorInterface $coverageEvaluator = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function loadView(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        ?int $requestedYear = null,
        ?int $requestedWeek = null,
        bool $requestedWeekend = false,
    ): EmployeeDayEventsView {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($facilityId);
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new ScheduleAccessDeniedException('Ihr Benutzerkonto ist mit keinem Mitarbeitenden verknuepft.');
        }

        $year = $requestedYear ?? $facility->planningYear;
        $weeksInYear = IsoWeek::weeksInYear($year);
        $todayWeek = IsoWeek::fromDate(new \DateTimeImmutable('today'));
        $defaultWeek = $todayWeek->year === $year ? $todayWeek->week : 1;
        $weekNumber = $requestedWeek !== null ? max(1, min($weeksInYear, $requestedWeek)) : $defaultWeek;
        $isoWeek = new IsoWeek($year, $weekNumber);
        $previous = $isoWeek->previous();
        $next = $isoWeek->next();
        $weekRangeLabel = sprintf('Mo %s - Fr %s', $isoWeek->monday()->format('d.m.'), $isoWeek->friday()->format('d.m.Y'));

        $snapshot = $this->workspaceRepository->load($facility->id, $year);
        if ($snapshot === null) {
            return new EmployeeDayEventsView(
                facility: $facility,
                year: $year,
                weekNumber: $weekNumber,
                weeksInYear: $weeksInYear,
                previousYear: $previous->year,
                previousWeek: $previous->week,
                nextYear: $next->year,
                nextWeek: $next->week,
                weekRangeLabel: $weekRangeLabel,
                databaseModeRequired: false,
                workspaceLoaded: false,
                staffDisplayName: null,
                primaryAreaId: null,
                primaryAreaName: null,
                days: [],
                selfEntryTemplates: [],
                targetAreas: [],
            );
        }

        $staff = $this->findStaff($snapshot->staffMembers, $linkedStaffId);
        if ($staff === null) {
            throw new ScheduleAccessDeniedException('Der verknuepfte Mitarbeitende wurde in dieser Einrichtung nicht gefunden.');
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        $targetAreas = [];
        foreach ($areas as $area) {
            $areaIdStr = $area->id->toString();
            $areaNamesById[$areaIdStr] = $area->name;
            if ($staff->areaId === null || !$staff->areaId->equals($area->id)) {
                $targetAreas[] = ['id' => $areaIdStr, 'name' => $area->name];
            }
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
        $selfEntryTemplates = $config->selfEntryDayEventTemplates();

        $weekSchedule = null;
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber === $weekNumber) {
                $weekSchedule = $actor->highestRole() === UserRole::Mitarbeiter
                    ? $week->publishedAsWeekRecord()
                    : $week;
                break;
            }
        }

        $staffRow = null;
        if ($weekSchedule !== null) {
            foreach ($weekSchedule->employeeRows as $row) {
                if ($row->staffId->equals($staff->id)) {
                    $staffRow = $row;
                    break;
                }
            }
        }

        $hasWeekendEntries = $weekSchedule !== null && $this->weekHasWeekendContent($weekSchedule);
        $showWeekend = $hasWeekendEntries || $requestedWeekend;
        if ($showWeekend) {
            $weekRangeLabel = sprintf('Mo %s - So %s', $isoWeek->monday()->format('d.m.'), $isoWeek->sunday()->format('d.m.Y'));
        }

        $weekDates = $showWeekend ? $isoWeek->allDays() : $isoWeek->workdays();
        $maxDay = $showWeekend ? 7 : 5;
        $days = [];
        for ($dayNum = 1; $dayNum <= $maxDay; ++$dayNum) {
            $date = $weekDates[$dayNum - 1];
            $entry = $staffRow?->days[$dayNum] ?? null;

            $shiftParts = [];
            if ($entry?->block1 !== null) {
                $shiftParts[] = sprintf(
                    '%02d:%02d-%02d:%02d',
                    $entry->block1->startHour,
                    $entry->block1->startMinute,
                    $entry->block1->endHour,
                    $entry->block1->endMinute,
                );
            }
            if ($entry?->block2 !== null) {
                $shiftParts[] = sprintf(
                    '%02d:%02d-%02d:%02d',
                    $entry->block2->startHour,
                    $entry->block2->startMinute,
                    $entry->block2->endHour,
                    $entry->block2->endMinute,
                );
            }

            $eventViews = array_map(
                static fn (DayEventRecord $event): DayEventView => DayEventView::fromRecord(
                    event: $event,
                    areaNamesById: $areaNamesById,
                    canViewPrivateNote: true,
                ),
                $entry->dayEvents ?? [],
            );

            $days[] = [
                'dayOfWeek' => $dayNum,
                'shortLabel' => self::WEEKDAY_LABELS[$dayNum],
                'dateLabel' => $date->format('d.m.'),
                'dateIso' => $date->format('Y-m-d'),
                'shiftSummary' => $shiftParts !== [] ? implode(' / ', $shiftParts) : null,
                'dayNote' => $entry?->dayNote,
                'events' => $eventViews,
            ];
        }

        $primaryAreaIdStr = $staff->areaId?->toString();

        return new EmployeeDayEventsView(
            facility: $facility,
            year: $year,
            weekNumber: $weekNumber,
            weeksInYear: $weeksInYear,
            previousYear: $previous->year,
            previousWeek: $previous->week,
            nextYear: $next->year,
            nextWeek: $next->week,
            weekRangeLabel: $weekRangeLabel,
            databaseModeRequired: false,
            workspaceLoaded: true,
            staffDisplayName: $staff->displayName,
            primaryAreaId: $primaryAreaIdStr,
            primaryAreaName: $primaryAreaIdStr !== null ? ($areaNamesById[$primaryAreaIdStr] ?? null) : null,
            days: $days,
            selfEntryTemplates: $selfEntryTemplates,
            targetAreas: $targetAreas,
            showWeekend: $showWeekend,
            hasWeekendEntries: $hasWeekendEntries,
        );
    }

    /**
     * @return array{year: int, week: int, coverageWarnings: list<string>, isWeekend: bool}
     */
    public function addSelfEvent(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $dateIso,
        string $templateId,
        ?string $startTime,
        ?string $endTime,
        ?string $targetAreaIdRaw,
        ?string $note,
        ?string $privateNote,
        bool $allowWeekend = false,
    ): array {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($facilityId);
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new ScheduleAccessDeniedException('Ihr Benutzerkonto ist mit keinem Mitarbeitenden verknuepft.');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($dateIso));
        if ($date === false || $date->format('Y-m-d') !== trim($dateIso)) {
            throw new ScheduleInputValidationException('Bitte geben Sie ein gueltiges Datum (JJJJ-MM-TT) an.');
        }

        $dayOfWeek = (int) $date->format('N');
        $isoWeek = IsoWeek::fromDate($date);
        $snapshot = $this->workspaceRepository->load($facility->id, $isoWeek->year);
        if ($snapshot === null) {
            throw new ScheduleInputValidationException(sprintf('Fuer das Planungsjahr %d liegt kein Arbeitsbereich vor.', $isoWeek->year));
        }

        if ($dayOfWeek > 5) {
            $existingWeekForCheck = null;
            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber === $isoWeek->week) {
                    $existingWeekForCheck = $week;
                    break;
                }
            }
            $weekAllowsWeekend = $allowWeekend || ($existingWeekForCheck !== null && $this->weekHasWeekendContent($existingWeekForCheck));
            if (!$weekAllowsWeekend) {
                throw new ScheduleInputValidationException('Tagesereignisse koennen nur fuer Arbeitstage (Montag bis Freitag) oder aktive Wochenendtage eingetragen werden.');
            }
        }

        $staff = $this->findStaff($snapshot->staffMembers, $linkedStaffId);
        if ($staff === null) {
            throw new ScheduleAccessDeniedException('Der verknuepfte Mitarbeitende wurde in dieser Einrichtung nicht gefunden.');
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
        $template = $config->findDayEventTemplateById(trim($templateId));
        if ($template === null || !$template->isActive || !$template->allowEmployeeSelfEntry) {
            throw new ScheduleAccessDeniedException('Diese Tagesereignis-Vorlage ist nicht fuer die Selbst-Eintragung freigegeben.');
        }

        $startStr = $startTime !== null ? trim($startTime) : '';
        $endStr = $endTime !== null ? trim($endTime) : '';
        $startHour = null;
        $startMinute = null;
        $endHour = null;
        $endMinute = null;

        if ($startStr !== '' || $endStr !== '') {
            if ($startStr === '' || $endStr === '') {
                throw new ScheduleInputValidationException('Bitte geben Sie sowohl Start- als auch Endzeit an.');
            }
            try {
                $startObj = TimeOfDay::fromString($startStr);
                $endObj = TimeOfDay::fromString($endStr);
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException(sprintf('Ungueltige Zeitangabe (%s).', $exception->getMessage()), previous: $exception);
            }
            if ($startObj->toMinutesSinceMidnight() >= $endObj->toMinutesSinceMidnight()) {
                throw new ScheduleInputValidationException('Die Startzeit muss vor der Endzeit liegen.');
            }
            $startHour = $startObj->hour;
            $startMinute = $startObj->minute;
            $endHour = $endObj->hour;
            $endMinute = $endObj->minute;
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $targetAreaId = null;
        $trimmedTargetArea = $targetAreaIdRaw !== null ? trim($targetAreaIdRaw) : '';
        if ($template->requiresTargetArea) {
            if ($trimmedTargetArea === '') {
                throw new ScheduleInputValidationException(sprintf('Fuer "%s" muss eine Zielgruppe ausgewaehlt werden.', $template->name));
            }
            try {
                $parsedTarget = AreaId::fromString($trimmedTargetArea);
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException('Ungueltige Zielgruppen-ID.', previous: $exception);
            }
            if (!isset($areaNamesById[$parsedTarget->toString()])) {
                throw new ScheduleInputValidationException('Die ausgewaehlte Zielgruppe gehoert nicht zu dieser Einrichtung.');
            }
            if ($staff->areaId !== null && $staff->areaId->equals($parsedTarget)) {
                throw new ScheduleInputValidationException('Bitte waehlen Sie eine andere Zielgruppe als Ihre Stammgruppe.');
            }
            $targetAreaId = $parsedTarget;
        }

        $cleanNote = ($note !== null && trim($note) !== '') ? mb_substr(trim($note), 0, 255) : null;
        $cleanPrivateNote = ($template->supportsPrivateNote && $privateNote !== null && trim($privateNote) !== '')
            ? mb_substr(trim($privateNote), 0, 255)
            : null;

        $newEvent = new DayEventRecord(
            id: $this->idGenerator->generateUuidV7(),
            templateId: $template->id,
            code: $template->code,
            title: $template->name,
            startHour: $startHour,
            startMinute: $startMinute,
            endHour: $endHour,
            endMinute: $endMinute,
            countsInGroupCoverage: $template->countsInGroupCoverage,
            targetAreaId: $targetAreaId,
            note: $cleanNote,
            privateNote: $cleanPrivateNote,
            enteredByEmployee: true,
            createdByDisplayName: $actor->getDisplayName(),
        );

        $updatedWeek = $this->appendEventToWeek(
            snapshotWeeks: $snapshot->weeks,
            weekNumber: $isoWeek->week,
            staffId: $staff->id,
            dayOfWeek: $dayOfWeek,
            event: $newEvent,
        );

        $updatedWeeks = [];
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber !== $isoWeek->week) {
                $updatedWeeks[] = $week;
            }
        }
        $updatedWeeks[] = $updatedWeek;

        $updatedSnapshot = $snapshot->withWeeks($updatedWeeks);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveWeek($facility->id, $isoWeek->year, $updatedWeek);
        } else {
            $this->workspaceRepository->save($updatedSnapshot);
        }

        $coverageWarnings = [];
        if ($this->coverageEvaluator !== null && $config->staffingRules !== []) {
            $report = $this->coverageEvaluator->evaluate(
                weekSchedule: $updatedWeek,
                staffMembers: $updatedSnapshot->staffMembers,
                rules: $config->staffingRules,
                areaNamesById: $areaNamesById,
                planningYear: $isoWeek->year,
            );
            foreach ($report->findings as $finding) {
                if ($finding->dayOfWeek !== $dayOfWeek || $finding->status !== CoverageStatus::Violation) {
                    continue;
                }
                $firstIssue = $finding->issues !== []
                    ? $finding->issues[0]->formatSummary()
                    : 'Mindestbesetzung unterschritten';
                $coverageWarnings[] = sprintf(
                    'Besetzungshinweis (nicht blockierend): %s (%s, %s) - %s',
                    $finding->ruleName,
                    $finding->scopeLabel(),
                    $finding->timeRangeLabel(),
                    $firstIssue,
                );
            }
        }

        return [
            'year' => $isoWeek->year,
            'week' => $isoWeek->week,
            'coverageWarnings' => $coverageWarnings,
            'isWeekend' => $dayOfWeek > 5,
        ];
    }

    /**
     * @return array{year: int, week: int}
     */
    public function deleteSelfEvent(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        int $year,
        int $weekNumber,
        int $dayOfWeek,
        string $eventId,
    ): array {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($facilityId);
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new ScheduleAccessDeniedException('Ihr Benutzerkonto ist mit keinem Mitarbeitenden verknuepft.');
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $year);
        if ($snapshot === null) {
            throw new ScheduleInputValidationException(sprintf('Fuer das Planungsjahr %d liegt kein Arbeitsbereich vor.', $year));
        }

        $targetWeek = null;
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber === $weekNumber) {
                $targetWeek = $week;
                break;
            }
        }

        if ($targetWeek === null) {
            throw new ScheduleInputValidationException('Das ausgewaehlte Ereignis wurde nicht gefunden.');
        }

        $foundAndDeleted = false;
        $updatedRows = [];
        foreach ($targetWeek->employeeRows as $row) {
            if (!$row->staffId->equals($linkedStaffId)) {
                $updatedRows[] = $row;
                continue;
            }

            $days = $row->days;
            $existingDay = $days[$dayOfWeek] ?? null;
            if ($existingDay !== null) {
                $remainingEvents = [];
                foreach ($existingDay->dayEvents as $event) {
                    if ($event->id === $eventId) {
                        if (!$event->enteredByEmployee) {
                            throw new ScheduleAccessDeniedException('Von der Planung eingetragene Ereignisse koennen nicht selbst geloescht werden.');
                        }
                        $foundAndDeleted = true;
                        continue;
                    }
                    $remainingEvents[] = $event;
                }

                if ($foundAndDeleted) {
                    $updatedDay = $existingDay->withDayEvents($remainingEvents);
                    $isEmptyDay = $updatedDay->block1 === null
                        && $updatedDay->block2 === null
                        && $updatedDay->actualBlock1 === null
                        && $updatedDay->dayNote === null
                        && $updatedDay->manualBreakCorrectionMinutes === 0
                        && $updatedDay->manualOvertimeCorrectionDecimal === 0.0
                        && $updatedDay->manualOvertimeCorrectionMinutes === 0
                        && $updatedDay->weeklyHoursOverride === null
                        && $updatedDay->timesheetRemarkOverride === null
                        && $updatedDay->dayEvents === [];

                    if ($isEmptyDay) {
                        unset($days[$dayOfWeek]);
                    } else {
                        $days[$dayOfWeek] = $updatedDay;
                    }
                }
            }

            if ($days !== [] || $row->weeklyWorkDaysOverride !== null || $row->extraRowVisible) {
                $updatedRows[] = new EmployeeWeekRecord(
                    staffId: $row->staffId,
                    days: $days,
                    weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
                    extraRowVisible: $row->extraRowVisible,
                );
            }
        }

        if (!$foundAndDeleted) {
            throw new ScheduleInputValidationException('Das ausgewaehlte Ereignis wurde nicht gefunden.');
        }

        $updatedWeeks = [];
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber !== $weekNumber) {
                $updatedWeeks[] = $week;
            }
        }

        $updatedPublishedSnapshot = $targetWeek->publishedSnapshot;
        if ($targetWeek->isPublished() && $targetWeek->publishedSnapshot !== null) {
            $pubUpdatedRows = [];
            foreach ($targetWeek->publishedSnapshot->employeeRows as $pubRow) {
                if (!$pubRow->staffId->equals($linkedStaffId)) {
                    $pubUpdatedRows[] = $pubRow;
                    continue;
                }
                $pubDays = $pubRow->days;
                $pubExistingDay = $pubDays[$dayOfWeek] ?? null;
                if ($pubExistingDay !== null) {
                    $pubRemaining = array_values(array_filter(
                        $pubExistingDay->dayEvents,
                        static fn (DayEventRecord $e): bool => $e->id !== $eventId,
                    ));
                    $pubUpdatedDay = $pubExistingDay->withDayEvents($pubRemaining);
                    $isPubEmpty = $pubUpdatedDay->block1 === null
                        && $pubUpdatedDay->block2 === null
                        && $pubUpdatedDay->actualBlock1 === null
                        && $pubUpdatedDay->dayNote === null
                        && $pubUpdatedDay->manualBreakCorrectionMinutes === 0
                        && $pubUpdatedDay->manualOvertimeCorrectionDecimal === 0.0
                        && $pubUpdatedDay->manualOvertimeCorrectionMinutes === 0
                        && $pubUpdatedDay->weeklyHoursOverride === null
                        && $pubUpdatedDay->timesheetRemarkOverride === null
                        && $pubUpdatedDay->dayEvents === [];
                    if ($isPubEmpty) {
                        unset($pubDays[$dayOfWeek]);
                    } else {
                        $pubDays[$dayOfWeek] = $pubUpdatedDay;
                    }
                }
                if ($pubDays !== [] || $pubRow->weeklyWorkDaysOverride !== null || $pubRow->extraRowVisible) {
                    $pubUpdatedRows[] = new EmployeeWeekRecord(
                        staffId: $pubRow->staffId,
                        days: $pubDays,
                        weeklyWorkDaysOverride: $pubRow->weeklyWorkDaysOverride,
                        extraRowVisible: $pubRow->extraRowVisible,
                    );
                }
            }
            $updatedPublishedSnapshot = new PublishedWeekSnapshot(
                facilityDayNotices: $targetWeek->publishedSnapshot->facilityDayNotices,
                employeeRows: $pubUpdatedRows,
            );
        }

        $updatedWeekRecord = null;
        if ($targetWeek->facilityDayNotices !== [] || $updatedRows !== [] || $targetWeek->isPublished()) {
            $updatedWeekRecord = new WeekScheduleRecord(
                weekNumber: $weekNumber,
                facilityDayNotices: $targetWeek->facilityDayNotices,
                employeeRows: $updatedRows,
                publishedAt: $targetWeek->publishedAt,
                publishedByUserId: $targetWeek->publishedByUserId,
                publishedSnapshot: $updatedPublishedSnapshot,
            );
            $updatedWeeks[] = $updatedWeekRecord;
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            if ($updatedWeekRecord !== null) {
                $scopedWriter->saveWeek($facility->id, $year, $updatedWeekRecord);
            } else {
                $scopedWriter->deleteWeek($facility->id, $year, $weekNumber);
            }
        } else {
            $this->workspaceRepository->save($snapshot->withWeeks($updatedWeeks));
        }

        return ['year' => $year, 'week' => $weekNumber];
    }

    private function weekHasWeekendContent(WeekScheduleRecord $week): bool
    {
        if (isset($week->facilityDayNotices[6]) || isset($week->facilityDayNotices[7])) {
            return true;
        }

        foreach ($week->employeeRows as $row) {
            if (isset($row->days[6]) || isset($row->days[7])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function findStaff(array $staffMembers, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    /**
     * @param list<WeekScheduleRecord> $snapshotWeeks
     */
    private function appendEventToWeek(
        array $snapshotWeeks,
        int $weekNumber,
        StaffId $staffId,
        int $dayOfWeek,
        DayEventRecord $event,
    ): WeekScheduleRecord {
        $existingWeek = null;
        foreach ($snapshotWeeks as $week) {
            if ($week->weekNumber === $weekNumber) {
                $existingWeek = $week;
                break;
            }
        }

        /** @var array<string, EmployeeWeekRecord> $rowsByStaff */
        $rowsByStaff = [];
        if ($existingWeek !== null) {
            foreach ($existingWeek->employeeRows as $row) {
                $rowsByStaff[$row->staffId->toString()] = $row;
            }
        }

        $staffKey = $staffId->toString();
        $existingRow = $rowsByStaff[$staffKey] ?? null;
        $days = $existingRow !== null ? $existingRow->days : [];
        $existingDay = $days[$dayOfWeek] ?? null;

        if ($existingDay !== null) {
            $days[$dayOfWeek] = $existingDay->withDayEvents([...$existingDay->dayEvents, $event]);
        } else {
            $days[$dayOfWeek] = new DayEntryRecord(
                dayOfWeek: $dayOfWeek,
                dayEvents: [$event],
            );
        }

        $rowsByStaff[$staffKey] = new EmployeeWeekRecord(
            staffId: $staffId,
            days: $days,
            weeklyWorkDaysOverride: $existingRow?->weeklyWorkDaysOverride,
            extraRowVisible: $existingRow->extraRowVisible ?? false,
        );

        $updatedPublishedSnapshot = $existingWeek?->publishedSnapshot;
        if ($existingWeek !== null && $existingWeek->isPublished() && $existingWeek->publishedSnapshot !== null) {
            /** @var array<string, EmployeeWeekRecord> $pubRowsByStaff */
            $pubRowsByStaff = [];
            foreach ($existingWeek->publishedSnapshot->employeeRows as $pubRow) {
                $pubRowsByStaff[$pubRow->staffId->toString()] = $pubRow;
            }
            $existingPubRow = $pubRowsByStaff[$staffKey] ?? null;
            $pubDays = $existingPubRow !== null ? $existingPubRow->days : [];
            $existingPubDay = $pubDays[$dayOfWeek] ?? null;
            $pubDays[$dayOfWeek] = $existingPubDay !== null
                ? $existingPubDay->withDayEvents([...$existingPubDay->dayEvents, $event])
                : new DayEntryRecord(dayOfWeek: $dayOfWeek, dayEvents: [$event]);
            $pubRowsByStaff[$staffKey] = new EmployeeWeekRecord(
                staffId: $staffId,
                days: $pubDays,
                weeklyWorkDaysOverride: $existingPubRow?->weeklyWorkDaysOverride,
                extraRowVisible: $existingPubRow->extraRowVisible ?? false,
            );
            $updatedPublishedSnapshot = new PublishedWeekSnapshot(
                facilityDayNotices: $existingWeek->publishedSnapshot->facilityDayNotices,
                employeeRows: array_values($pubRowsByStaff),
            );
        }

        return new WeekScheduleRecord(
            weekNumber: $weekNumber,
            facilityDayNotices: $existingWeek->facilityDayNotices ?? [],
            employeeRows: array_values($rowsByStaff),
            publishedAt: $existingWeek?->publishedAt,
            publishedByUserId: $existingWeek?->publishedByUserId,
            publishedSnapshot: $updatedPublishedSnapshot,
        );
    }
}
