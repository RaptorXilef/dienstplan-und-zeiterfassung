<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\RetroactiveEdit;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\RetroactiveEditInput;
use App\TimeTracking\Domain\RetroactiveEditValidationException;
use App\TimeTracking\Domain\RetroactiveEditValidator;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;

final readonly class RetroactivelyEditTimeRecordHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private TimeRecordRevisionRepositoryInterface $revisionRepository,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private RetroactiveEditValidator $validator = new RetroactiveEditValidator(),
        private TrackedWorkTimeCalculator $calculator = new TrackedWorkTimeCalculator(),
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
    ) {
    }

    public function handle(RetroactivelyEditTimeRecordCommand $command): TimeRecordEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $command->staffId) ?? false;
        $canApproveAsLeadApprover = $requiresLeadApproval
            && $this->leadApprovalPolicy->canActorApproveFacilityLeadRequest($command->actor, $facility->id);

        if ($requiresLeadApproval && !$canApproveAsLeadApprover) {
            throw new TimeTrackingAccessDeniedException('Bei aktiver Freigabepflicht duerfen Stempelzeiten der Einrichtungsleitung nicht direkt bearbeitet werden. Bitte reichen Sie stattdessen einen Arbeitszeitkorrektur-Antrag ein.');
        }

        if (!$canApproveAsLeadApprover && !$this->accessPolicy->canEditAnyRetroactive($command->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Keine Berechtigung fuer nachtraegliche Korrekturen von Stempelzeiten.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw new TimeTrackingDisabledException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $workDate = $this->parseWorkDate($command->workDateIso);
        $staff = $this->findStaffMember(
            $command->facilityId,
            $command->staffId,
            (int) $workDate->format('Y'),
            $facility->planningYear,
        );

        if ($staff === null) {
            throw new TimeTrackingNotFoundException('Mitarbeiterdatensatz wurde in dieser Einrichtung nicht gefunden.');
        }

        if (!$canApproveAsLeadApprover && !$this->accessPolicy->canEditRetroactiveForStaff($command->actor, $facility, $staff->areaId)) {
            throw new TimeTrackingAccessDeniedException('Keine Berechtigung zur Korrektur von Stempelzeiten ausserhalb Ihrer zugewiesenen Bereiche.');
        }

        $now = $this->clock->now();
        $timezone = $now->getTimezone();

        $existingRecord = $this->timeRecordRepository->findByFacilityStaffAndDate(
            $command->facilityId,
            $command->staffId,
            $workDate,
        );

        $previousSegments = $existingRecord?->getSegments();
        $previousBreaks = $existingRecord?->getBreaks();
        $previousStampedBreakMinutes = $existingRecord?->getStampedBreakMinutes();
        $previousSnapshot = $existingRecord?->toRevisionSnapshot();

        $block1Location = $command->block1WorkLocation
            ?? ($previousSegments[0]->workLocation ?? WorkLocation::OnSite);
        $block2Location = $command->block2WorkLocation
            ?? ($previousSegments[1]->workLocation ?? WorkLocation::OnSite);

        $newSegments = $this->buildSegments(
            $command->workDateIso,
            $command->block1Start,
            $command->block1End,
            $command->block2Start,
            $command->block2End,
            $timezone,
            $block1Location,
            $block2Location,
            $command->additionalBlocks,
            $previousSegments ?? [],
            $command->block1EndsNextDay,
            $command->block2EndsNextDay,
        );

        $newBreaks = $this->resolvePreservedBreaks(
            $previousBreaks ?? [],
            $newSegments,
            $command->stampedBreakMinutes,
        );

        $this->validator->validate(
            input: new RetroactiveEditInput(
                workDate: $command->workDateIso,
                newSegments: $newSegments,
                newBreaks: $newBreaks,
                newStampedBreakMinutes: $command->stampedBreakMinutes,
                reason: $command->reason,
            ),
            previousSegments: $previousSegments,
            previousBreaks: $previousBreaks,
            previousStampedBreakMinutes: $previousStampedBreakMinutes,
        );

        $breakMode = $this->resolveBreakMode($facility->breakCalculationSetting);
        $isMinorOnDate = $this->employmentResolver->isMinorOnDate($staff, $workDate);
        $calculation = $this->calculator->calculate(
            segments: $newSegments,
            breaks: $newBreaks,
            isMinor: $isMinorOnDate,
            breakMode: $breakMode,
            overrideStampedBreakMinutes: $command->stampedBreakMinutes,
            breakGracePeriodMinutes: $facility->breakGracePeriodMinutes,
        );

        $record = $existingRecord ?? new TimeRecordEntity(
            id: $this->idGenerator->generateUuidV7(),
            facilityId: $command->facilityId,
            staffId: $command->staffId,
            workDate: $workDate,
            now: $now,
        );

        $record->applyRetroactiveEdit(
            newSegments: $newSegments,
            newBreaks: $newBreaks,
            calculation: $calculation,
            now: $now,
        );

        $revision = new TimeRecordRevisionEntity(
            id: $this->idGenerator->generateUuidV7(),
            timeRecordId: $record->getId(),
            facilityId: $command->facilityId,
            staffId: $command->staffId,
            workDate: $workDate,
            editedByUserId: $command->actor->getActorUserId(),
            editedByDisplayName: $command->actor->getDisplayName(),
            editedAt: $now,
            reason: trim($command->reason),
            previousSnapshotJson: $previousSnapshot,
            newSnapshotJson: $record->toRevisionSnapshot(),
        );

        $this->timeRecordRepository->save($record);
        $this->revisionRepository->save($revision);

        $this->signatureChangeNotifier?->notifyMonthDataChanged(
            facilityId: $command->facilityId,
            staffId: $command->staffId,
            year: (int) $workDate->format('Y'),
            month: (int) $workDate->format('n'),
            source: 'time_tracking.retroactive_edit',
            actor: $command->actor,
            metadata: [
                'work_date' => $command->workDateIso,
                'time_record_id' => $record->getId(),
            ],
        );

        $this->notifyEmployeeOfRetroactiveEdit(
            facilityId: $command->facilityId,
            staffId: $command->staffId,
            workDate: $workDate,
            editorDisplayName: $command->actor->getDisplayName(),
            editorUserId: $command->actor->getActorUserId(),
            reason: trim($command->reason),
        );

        return $record;
    }

    private function notifyEmployeeOfRetroactiveEdit(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
        string $editorDisplayName,
        UserId $editorUserId,
        string $reason,
    ): void {
        if ($this->recipientLookup === null || $this->notificationDispatcher === null) {
            return;
        }

        $recipientUserId = $this->recipientLookup->findUserIdForLinkedStaff($facilityId, $staffId);
        if ($recipientUserId === null || $recipientUserId->equals($editorUserId)) {
            return;
        }

        $formattedDate = $workDate->format('d.m.Y');
        $body = sprintf(
            '%s hat Ihre gestempelte Arbeitszeit am %s nachtraeglich korrigiert (Begruendung: %s). Bitte pruefen und bestaetigen Sie den Eintrag im Vier-Augen-Prinzip.',
            $editorDisplayName,
            $formattedDate,
            $reason,
        );

        $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $recipientUserId,
            facilityId: $facilityId,
            type: NotificationType::TimeRecordEditConfirmationRequired,
            title: sprintf('Zeitkorrektur fuer %s bestaetigen', $formattedDate),
            body: $body,
            actionUrl: sprintf('/facilities/%s/time-tracking', $facilityId->toString()),
        ));
    }

    private function parseWorkDate(string $workDateIso): \DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDateIso) !== 1) {
            throw new RetroactiveEditValidationException('Ungueltiges Datum (Format JJJJ-MM-TT erwartet).');
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $workDateIso);
        if ($parsed === false || $parsed->format('Y-m-d') !== $workDateIso) {
            throw new RetroactiveEditValidationException('Das angegebene Datum ist ungueltig.');
        }

        return $parsed;
    }

    /**
     * @param list<array{start: string, end: string, workLocation?: ?WorkLocation, endsNextDay?: bool}> $additionalBlocks
     * @param list<TimeInterval>                                                                        $previousSegments
     *
     * @return list<TimeInterval>
     */
    private function buildSegments(
        string $workDateIso,
        string $block1Start,
        string $block1End,
        ?string $block2Start,
        ?string $block2End,
        \DateTimeZone $timezone,
        WorkLocation $block1Location = WorkLocation::OnSite,
        WorkLocation $block2Location = WorkLocation::OnSite,
        array $additionalBlocks = [],
        array $previousSegments = [],
        bool $block1EndsNextDay = false,
        bool $block2EndsNextDay = false,
    ): array {
        $segments = [
            $this->parseTimeInterval(
                $workDateIso,
                $block1Start,
                $block1End,
                $timezone,
                'Block 1',
                $block1Location,
                $block1EndsNextDay,
            ),
        ];

        $trimmedB2Start = $block2Start !== null ? trim($block2Start) : '';
        $trimmedB2End = $block2End !== null ? trim($block2End) : '';

        if ($trimmedB2Start !== '' || $trimmedB2End !== '') {
            if ($trimmedB2Start === '' || $trimmedB2End === '') {
                throw new RetroactiveEditValidationException('Fuer Block 2 muessen sowohl Start- als auch Endzeit angegeben werden.');
            }

            $segments[] = $this->parseTimeInterval(
                $workDateIso,
                $trimmedB2Start,
                $trimmedB2End,
                $timezone,
                'Block 2',
                $block2Location,
                $block2EndsNextDay,
            );
        }

        foreach ($additionalBlocks as $idx => $extraBlock) {
            $extraStart = trim($extraBlock['start']);
            $extraEnd = trim($extraBlock['end']);
            if ($extraStart === '' && $extraEnd === '') {
                continue;
            }
            $blockNumber = $idx + 3;
            if ($extraStart === '' || $extraEnd === '') {
                throw new RetroactiveEditValidationException(sprintf('Fuer Block %d muessen sowohl Start- als auch Endzeit angegeben werden.', $blockNumber));
            }
            $previousExtra = $previousSegments[$idx + 2] ?? null;
            $location = $extraBlock['workLocation'] ?? ($previousExtra !== null ? $previousExtra->workLocation : WorkLocation::OnSite);
            $extraEndsNextDay = (bool) ($extraBlock['endsNextDay'] ?? false);
            $segments[] = $this->parseTimeInterval(
                $workDateIso,
                $extraStart,
                $extraEnd,
                $timezone,
                sprintf('Block %d', $blockNumber),
                $location,
                $extraEndsNextDay,
            );
        }

        return $segments;
    }

    private function parseTimeInterval(
        string $workDateIso,
        string $rawStart,
        string $rawEnd,
        \DateTimeZone $timezone,
        string $label,
        WorkLocation $workLocation = WorkLocation::OnSite,
        bool $endsNextDay = false,
    ): TimeInterval {
        $start = $this->parseDateTime($workDateIso, $rawStart, $timezone, $label.' Beginn');
        $endDateIso = $endsNextDay
            ? $start->setTime(0, 0, 0)->modify('+1 day')->format('Y-m-d')
            : $workDateIso;
        $end = $this->parseDateTime($endDateIso, $rawEnd, $timezone, $label.' Ende');

        if ($end <= $start) {
            throw new RetroactiveEditValidationException(sprintf('%s: Die Endzeit muss nach der Startzeit liegen.', $label));
        }

        if ($endsNextDay && ($end->getTimestamp() - $start->getTimestamp()) > 86400) {
            throw new RetroactiveEditValidationException(sprintf('%s: Eine nachtuebergreifende Schicht darf hoechstens 24 Stunden dauern.', $label));
        }

        return new TimeInterval($start, $end, $workLocation);
    }

    private function parseDateTime(
        string $workDateIso,
        string $rawTime,
        \DateTimeZone $timezone,
        string $fieldLabel,
    ): \DateTimeImmutable {
        $trimmed = trim($rawTime);
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $trimmed, $matches) !== 1) {
            throw new RetroactiveEditValidationException(sprintf('Ungueltige Uhrzeit fuer %s (Format HH:MM erwartet).', $fieldLabel));
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            throw new RetroactiveEditValidationException(sprintf('Ungueltige Uhrzeit fuer %s.', $fieldLabel));
        }

        return new \DateTimeImmutable(
            sprintf('%s %02d:%02d:00', $workDateIso, $hour, $minute),
            $timezone,
        );
    }

    /**
     * Preserves all valid, non-overlapping prior break intervals that still fit inside the new segments
     * without silently wiping break history when additional blocks are edited or added.
     *
     * @param list<TimeInterval> $previousBreaks
     * @param list<TimeInterval> $newSegments
     *
     * @return list<TimeInterval>
     */
    private function resolvePreservedBreaks(
        array $previousBreaks,
        array $newSegments,
        int $requestedStampedBreakMinutes,
    ): array {
        if ($previousBreaks === [] || $requestedStampedBreakMinutes <= 0) {
            return [];
        }

        /** @var list<TimeInterval> $fittingBreaks */
        $fittingBreaks = [];
        $fittingSeconds = 0;
        foreach ($previousBreaks as $breakInterval) {
            if ($breakInterval->endAt === null || $breakInterval->endAt <= $breakInterval->startAt) {
                continue;
            }

            $insideAnySegment = false;
            foreach ($newSegments as $segment) {
                if ($segment->endAt !== null && $breakInterval->startAt >= $segment->startAt && $breakInterval->endAt <= $segment->endAt) {
                    $insideAnySegment = true;
                    break;
                }
            }

            if (!$insideAnySegment) {
                continue;
            }

            $fittingBreaks[] = $breakInterval;
            $fittingSeconds += $breakInterval->durationSeconds();
        }

        if ($fittingBreaks === []) {
            return [];
        }

        return intdiv($fittingSeconds, 60) <= $requestedStampedBreakMinutes ? $fittingBreaks : [];
    }

    private function findStaffMember(
        FacilityId $facilityId,
        StaffId $staffId,
        int $workYear,
        int $fallbackYear,
    ): ?StaffMemberRecord {
        $snapshot = $this->workspaceRepository->load($facilityId, $workYear);
        if ($snapshot === null && $fallbackYear !== $workYear) {
            $snapshot = $this->workspaceRepository->load($facilityId, $fallbackYear);
        }

        if ($snapshot === null) {
            return null;
        }

        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    private function resolveBreakMode(BreakCalculationSetting $setting): BreakCalculationMode
    {
        return match ($setting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };
    }
}
