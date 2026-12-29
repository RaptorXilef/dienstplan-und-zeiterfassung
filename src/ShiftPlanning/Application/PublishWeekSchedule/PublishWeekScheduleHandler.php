<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishWeekSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\ReportingNotificationDispatcherInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Domain\PublishedScheduleEmailContentBuilder;
use App\ShiftPlanning\Domain\WeekDraftDiffEvaluator;
use App\ShiftPlanning\Domain\WeekPublicationStatus;

final readonly class PublishWeekScheduleHandler
{
    private const int MAX_NOTE_LENGTH = 300;

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private FacilityNotificationRecipientLookupInterface $recipientLookup,
        private ReportingNotificationDispatcherInterface $notificationDispatcher,
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
        private PublishedScheduleEmailContentBuilder $emailContentBuilder = new PublishedScheduleEmailContentBuilder(),
        private WeekDraftDiffEvaluator $diffEvaluator = new WeekDraftDiffEvaluator(),
        private ?ClockInterface $clock = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(PublishWeekScheduleCommand $command): PublishWeekScheduleResult
    {
        $isoWeek = new IsoWeek($command->year, $command->weekNumber);

        if (!$this->policy->canEditAny($command->actor)) {
            throw new ScheduleAccessDeniedException('Keine Berechtigung zum Freigeben des Wochenplans.');
        }

        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($command->facilityId);
        }

        $publishNote = $command->publishNote !== null ? trim($command->publishNote) : null;
        if ($publishNote === '') {
            $publishNote = null;
        }
        if ($publishNote !== null && mb_strlen($publishNote) > self::MAX_NOTE_LENGTH) {
            throw new ScheduleInputValidationException(sprintf('Die Nachricht darf maximal %d Zeichen lang sein.', self::MAX_NOTE_LENGTH));
        }

        $snapshot = $this->workspaceRepository->load($command->facilityId, $command->year);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($command->facilityId, $command->year);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($command->facilityId);
        $effectiveEmailScope = $facility->effectiveSchedulePublishEmailScope;

        $existingWeek = null;
        $otherWeeks = [];
        foreach ($snapshot->weeks as $candidateWeek) {
            if ($candidateWeek->weekNumber === $command->weekNumber) {
                $existingWeek = $candidateWeek;
            } else {
                $otherWeeks[] = $candidateWeek;
            }
        }
        $weekRecord = $existingWeek ?? new WeekScheduleRecord($command->weekNumber);

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshot->staffMembers as $member) {
            $staffById[$member->id->toString()] = $member;
        }

        $wasPreviouslyPublished = $weekRecord->isPublished();
        $previousPublishedSnapshot = $weekRecord->publishedSnapshot;
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        ['publishedWeek' => $publishedWeek, 'hasChanges' => $hasScopedChanges] = $this->publishForActor(
            weekRecord: $weekRecord,
            staffById: $staffById,
            actor: $command->actor,
            now: $now,
        );

        // No-Op Guard: already published (within actor's scope) with zero unpublished changes (unless explicit resend requested)
        if (!$hasScopedChanges && !$command->forceResend) {
            return new PublishWeekScheduleResult(
                weekNumber: $command->weekNumber,
                year: $command->year,
                notificationsCreated: 0,
                emailsDelivered: 0,
                alreadyPublishedNoChanges: true,
            );
        }

        if ($publishedWeek === null) {
            return new PublishWeekScheduleResult(
                weekNumber: $command->weekNumber,
                year: $command->year,
                notificationsCreated: 0,
                emailsDelivered: 0,
                alreadyPublishedNoChanges: true,
            );
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveWeek($command->facilityId, $command->year, $publishedWeek);
        } else {
            $updatedWeeks = $otherWeeks;
            $updatedWeeks[] = $publishedWeek;
            $this->workspaceRepository->save($snapshot->withWeeks($updatedWeeks));
        }

        $effectivePublishedWeek = $publishedWeek->publishedAsWeekRecord() ?? $publishedWeek;

        if ($hasScopedChanges && $this->signatureChangeNotifier !== null) {
            $this->notifyChangedMonthsAfterPublish(
                facilityId: $facility->id,
                isoWeek: $isoWeek,
                previousPublishedSnapshot: $previousPublishedSnapshot,
                publishedWeek: $effectivePublishedWeek,
                staffMembers: $snapshot->staffMembers,
                actor: $command->actor,
            );
        }

        $isDiffRepublish = $wasPreviouslyPublished && $previousPublishedSnapshot !== null && !$command->forceResend;

        /** @var array<string, string> $changeSummariesByStaffId */
        $changeSummariesByStaffId = $isDiffRepublish
            ? $this->diffEvaluator->detectPerEmployeeChangeSummaries($previousPublishedSnapshot, $effectivePublishedWeek)
            : [];

        /** @var array<int, true> $changedNoticeDays */
        $changedNoticeDays = [];
        if ($isDiffRepublish) {
            $prevNotices = $previousPublishedSnapshot->facilityDayNotices;
            $nextNotices = $effectivePublishedWeek->facilityDayNotices;
            for ($day = 1; $day <= 7; ++$day) {
                if (($prevNotices[$day] ?? null) !== ($nextNotices[$day] ?? null)) {
                    $changedNoticeDays[$day] = true;
                }
            }
        }

        /** @var array<string, true> $changedAreaIds */
        $changedAreaIds = [];
        if ($isDiffRepublish) {
            foreach ($snapshot->staffMembers as $member) {
                if (isset($changeSummariesByStaffId[$member->id->toString()]) && $member->areaId !== null) {
                    $changedAreaIds[$member->areaId->toString()] = true;
                }
            }
        }

        /** @var array<string, EmployeeWeekRecord> $rowsByStaffId */
        $rowsByStaffId = [];
        foreach ($effectivePublishedWeek->employeeRows as $row) {
            $rowsByStaffId[$row->staffId->toString()] = $row;
        }

        $actionUrl = sprintf(
            '/facilities/%s/schedule/%d/%d',
            $command->facilityId->toString(),
            $command->year,
            $command->weekNumber,
        );

        /** @var list<StaffMemberRecord> $eligibleStaff */
        $eligibleStaff = [];
        /** @var list<StaffId> $eligibleStaffIds */
        $eligibleStaffIds = [];

        foreach ($snapshot->staffMembers as $staff) {
            if (!$staff->isActive) {
                continue;
            }

            if (!$this->policy->canEditStaffRow($command->actor, $staff)) {
                continue;
            }

            $staffIdString = $staff->id->toString();
            $ownChangeSummary = $changeSummariesByStaffId[$staffIdString] ?? null;

            if ($isDiffRepublish && $ownChangeSummary === null) {
                $shouldNotifyUntouchedColleague = $changedNoticeDays !== []
                    || ($effectiveEmailScope === SchedulePublishEmailScope::EntireFacility && $changeSummariesByStaffId !== [])
                    || (
                        $effectiveEmailScope === SchedulePublishEmailScope::OwnArea
                        && $staff->areaId !== null
                        && isset($changedAreaIds[$staff->areaId->toString()])
                    );

                if (!$shouldNotifyUntouchedColleague) {
                    continue;
                }
            }

            $eligibleStaff[] = $staff;
            $eligibleStaffIds[] = $staff->id;
        }

        $recipientUserIdsByStaffId = $this->recipientLookup->findUserIdsForLinkedStaffIds(
            $command->facilityId,
            $eligibleStaffIds,
        );

        /** @var array<string, true> $dispatchedUserIds */
        $dispatchedUserIds = [];
        /** @var list<NotificationDispatchItem> $dispatchItems */
        $dispatchItems = [];

        foreach ($eligibleStaff as $staff) {
            $staffIdString = $staff->id->toString();
            $ownChangeSummary = $changeSummariesByStaffId[$staffIdString] ?? null;

            $recipientUserId = $recipientUserIdsByStaffId[$staffIdString] ?? null;
            if ($recipientUserId === null) {
                continue;
            }

            $recipientKey = $recipientUserId->toString();
            if (isset($dispatchedUserIds[$recipientKey])) {
                continue;
            }
            $dispatchedUserIds[$recipientKey] = true;

            $emailContent = $this->emailContentBuilder->build(
                scope: $effectiveEmailScope,
                facilityName: $facility->name,
                isoWeek: $isoWeek,
                recipient: $staff,
                allStaffMembers: $snapshot->staffMembers,
                areas: $areas,
                rowsByStaffId: $rowsByStaffId,
                facilityDayNotices: $effectivePublishedWeek->facilityDayNotices,
                publishNote: $publishNote,
                publisherName: $command->actor->getDisplayName(),
                changeSummary: $ownChangeSummary,
                customCatalog: $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates),
            );

            if ($isDiffRepublish && $ownChangeSummary !== null) {
                $bellBody = sprintf(
                    '%s hat Ihren Dienstplan in KW %d/%d angepasst und freigegeben: %s',
                    $command->actor->getDisplayName(),
                    $command->weekNumber,
                    $command->year,
                    $ownChangeSummary,
                );
                if ($publishNote !== null) {
                    $bellBody .= ' Hinweis: '.$publishNote;
                }

                $dispatchItems[] = new NotificationDispatchItem(
                    recipientUserId: $recipientUserId,
                    facilityId: $command->facilityId,
                    type: NotificationType::OwnScheduleChanged,
                    title: sprintf('Dienstplan KW %d/%d geaendert', $command->weekNumber, $command->year),
                    body: $bellBody,
                    actionUrl: $actionUrl,
                    emailHtmlBody: $emailContent->htmlBody,
                    emailTextBody: $emailContent->textBody,
                );
            } else {
                $bellBody = $isDiffRepublish
                    ? sprintf(
                        '%s hat aktualisierte Aenderungen fuer den Dienstplan KW %d/%d (%s) freigegeben.',
                        $command->actor->getDisplayName(),
                        $command->weekNumber,
                        $command->year,
                        $facility->name,
                    )
                    : sprintf(
                        '%s hat den Dienstplan fuer KW %d/%d (%s) freigegeben.',
                        $command->actor->getDisplayName(),
                        $command->weekNumber,
                        $command->year,
                        $facility->name,
                    );
                if ($publishNote !== null) {
                    $bellBody .= ' Hinweis: '.$publishNote;
                }

                $dispatchItems[] = new NotificationDispatchItem(
                    recipientUserId: $recipientUserId,
                    facilityId: $command->facilityId,
                    type: NotificationType::SchedulePublished,
                    title: sprintf('Dienstplan KW %d/%d freigegeben', $command->weekNumber, $command->year),
                    body: $bellBody,
                    actionUrl: $actionUrl,
                    emailHtmlBody: $emailContent->htmlBody,
                    emailTextBody: $emailContent->textBody,
                );
            }
        }

        if ($dispatchItems === []) {
            return new PublishWeekScheduleResult(
                weekNumber: $command->weekNumber,
                year: $command->year,
                notificationsCreated: 0,
                emailsDelivered: 0,
                wasRepublish: $isDiffRepublish,
            );
        }

        $report = $this->notificationDispatcher->dispatchWithReport(...$dispatchItems);

        return new PublishWeekScheduleResult(
            weekNumber: $command->weekNumber,
            year: $command->year,
            notificationsCreated: $report->notificationsCreated,
            emailsDelivered: $report->emailsDelivered,
            wasRepublish: $isDiffRepublish,
        );
    }

    /**
     * Freezes only the actor's authorized scope into publishedSnapshot:
     * - Unrestricted roles (Leitung/Admin/unrestricted Planer) publish the entire week as before.
     * - Area-restricted ROLE_PLANER merges ONLY their allowedAreaIds rows into publishedSnapshot,
     *   preserving out-of-scope rows' prior published state and draft autoGenerated flags untouched.
     *
     * @param array<string, StaffMemberRecord> $staffById
     *
     * @return array{publishedWeek: ?WeekScheduleRecord, hasChanges: bool}
     */
    private function publishForActor(
        WeekScheduleRecord $weekRecord,
        array $staffById,
        AuthenticatedActorInterface $actor,
        \DateTimeImmutable $now,
    ): array {
        $isAreaRestrictedPlaner = $actor->highestRole() === UserRole::Planer && $actor->getAllowedAreaIds() !== [];
        if (!$isAreaRestrictedPlaner) {
            $diff = $this->diffEvaluator->evaluate($weekRecord);
            $hasChanges = $diff->status !== WeekPublicationStatus::Published;
            $publishedWeek = $weekRecord->markPublished(
                publishedAt: $now,
                publishedByUserId: $actor->getActorUserId()->toString(),
            );

            return ['publishedWeek' => $publishedWeek, 'hasChanges' => $hasChanges];
        }

        $prevPub = $weekRecord->publishedSnapshot;
        $canEditNotices = $this->policy->canEditFacilityNotices($actor);
        $publishedNotices = $canEditNotices ? $weekRecord->facilityDayNotices : ($prevPub->facilityDayNotices ?? []);

        /** @var array<string, EmployeeWeekRecord> $draftRowsByStaff */
        $draftRowsByStaff = [];
        foreach ($weekRecord->employeeRows as $row) {
            $draftRowsByStaff[$row->staffId->toString()] = $row;
        }

        /** @var array<string, EmployeeWeekRecord> $prevPubRowsByStaff */
        $prevPubRowsByStaff = [];
        if ($prevPub !== null) {
            foreach ($prevPub->employeeRows as $row) {
                $prevPubRowsByStaff[$row->staffId->toString()] = $row;
            }
        }

        $allStaffIds = array_values(array_unique(array_merge(
            array_keys($draftRowsByStaff),
            array_keys($prevPubRowsByStaff),
        )));

        /** @var array<string, EmployeeWeekRecord> $nextDraftRows */
        $nextDraftRows = [];
        /** @var array<string, EmployeeWeekRecord> $nextPublishedRows */
        $nextPublishedRows = [];

        foreach ($allStaffIds as $staffIdKey) {
            $staff = $staffById[$staffIdKey] ?? null;
            if ($staff !== null && $this->policy->canEditStaffRow($actor, $staff)) {
                if (isset($draftRowsByStaff[$staffIdKey])) {
                    $finalizedRow = $this->finalizeRow($draftRowsByStaff[$staffIdKey]);
                    $nextDraftRows[$staffIdKey] = $finalizedRow;
                    $nextPublishedRows[$staffIdKey] = $finalizedRow;
                }
            } else {
                if (isset($draftRowsByStaff[$staffIdKey])) {
                    $nextDraftRows[$staffIdKey] = $draftRowsByStaff[$staffIdKey];
                }
                if (isset($prevPubRowsByStaff[$staffIdKey])) {
                    $nextPublishedRows[$staffIdKey] = $prevPubRowsByStaff[$staffIdKey];
                }
            }
        }

        $nextPublishedSnapshot = new PublishedWeekSnapshot(
            facilityDayNotices: $publishedNotices,
            employeeRows: array_values($nextPublishedRows),
        );

        $scopedDiff = $this->diffEvaluator->evaluate(
            draftWeek: $nextPublishedSnapshot->toWeekScheduleRecord($weekRecord->weekNumber),
            publishedSnapshotOverride: $prevPub,
            usePublishedOverride: true,
        );
        $hasChanges = $scopedDiff->status->hasUnpublishedChanges();

        if ($prevPub === null && !$hasChanges) {
            return ['publishedWeek' => null, 'hasChanges' => false];
        }

        $utcPublishedAt = $now->setTimezone(new \DateTimeZone('UTC'));

        return [
            'publishedWeek' => new WeekScheduleRecord(
                weekNumber: $weekRecord->weekNumber,
                facilityDayNotices: $weekRecord->facilityDayNotices,
                employeeRows: array_values($nextDraftRows),
                publishedAt: $utcPublishedAt,
                publishedByUserId: $actor->getActorUserId()->toString(),
                publishedSnapshot: $nextPublishedSnapshot,
            ),
            'hasChanges' => $hasChanges,
        ];
    }

    private function finalizeRow(EmployeeWeekRecord $row): EmployeeWeekRecord
    {
        $updatedDays = [];
        foreach ($row->days as $dayOfWeek => $dayEntry) {
            $updatedDays[$dayOfWeek] = $dayEntry->withAutoGenerated(false);
        }

        return new EmployeeWeekRecord(
            staffId: $row->staffId,
            days: $updatedDays,
            weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
            extraRowVisible: $row->extraRowVisible,
        );
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function notifyChangedMonthsAfterPublish(
        FacilityId $facilityId,
        IsoWeek $isoWeek,
        ?PublishedWeekSnapshot $previousPublishedSnapshot,
        WeekScheduleRecord $publishedWeek,
        array $staffMembers,
        AuthenticatedActorInterface $actor,
    ): void {
        if ($this->signatureChangeNotifier === null) {
            return;
        }

        $allDays = $isoWeek->allDays();
        /** @var array<string, EmployeeWeekRecord> $previousRowsByStaffId */
        $previousRowsByStaffId = [];
        if ($previousPublishedSnapshot !== null) {
            foreach ($previousPublishedSnapshot->employeeRows as $row) {
                $previousRowsByStaffId[$row->staffId->toString()] = $row;
            }
        }

        /** @var array<string, EmployeeWeekRecord> $publishedRowsByStaffId */
        $publishedRowsByStaffId = [];
        foreach ($publishedWeek->employeeRows as $row) {
            $publishedRowsByStaffId[$row->staffId->toString()] = $row;
        }

        /** @var array<string, true> $notifiedPairs */
        $notifiedPairs = [];
        $allStaffIds = array_unique(array_merge(
            array_keys($previousRowsByStaffId),
            array_keys($publishedRowsByStaffId),
        ));

        foreach ($allStaffIds as $staffIdString) {
            $oldRow = $previousRowsByStaffId[$staffIdString] ?? null;
            $newRow = $publishedRowsByStaffId[$staffIdString] ?? null;
            if (serialize($oldRow) === serialize($newRow)) {
                continue;
            }

            $overrideChanged = $oldRow?->weeklyWorkDaysOverride !== $newRow?->weeklyWorkDaysOverride;
            /** @var array<string, array{0: int, 1: int}> $affectedMonths */
            $affectedMonths = [];
            foreach ($allDays as $dayDate) {
                $dayOfWeek = (int) $dayDate->format('N');
                $oldDay = $oldRow?->days[$dayOfWeek] ?? null;
                $newDay = $newRow?->days[$dayOfWeek] ?? null;
                if ($overrideChanged || serialize($oldDay) !== serialize($newDay)) {
                    $y = (int) $dayDate->format('Y');
                    $m = (int) $dayDate->format('n');
                    $affectedMonths[sprintf('%04d-%02d', $y, $m)] = [$y, $m];
                }
            }

            if ($affectedMonths === []) {
                continue;
            }

            $staffId = StaffId::fromString($staffIdString);
            foreach ($affectedMonths as $ymKey => [$year, $month]) {
                $pairKey = $staffIdString.':'.$ymKey;
                if (isset($notifiedPairs[$pairKey])) {
                    continue;
                }
                $notifiedPairs[$pairKey] = true;

                $this->signatureChangeNotifier->notifyMonthDataChanged(
                    facilityId: $facilityId,
                    staffId: $staffId,
                    year: $year,
                    month: $month,
                    source: 'shift_planning.publish_week_schedule',
                    actor: $actor,
                    metadata: [
                        'iso_year' => $isoWeek->year,
                        'iso_week' => $isoWeek->week,
                    ],
                );
            }
        }

        $previousNotices = $previousPublishedSnapshot->facilityDayNotices ?? [];
        $publishedNotices = $publishedWeek->facilityDayNotices;
        if ($previousNotices !== $publishedNotices) {
            /** @var array<string, array{0: int, 1: int}> $noticeChangedMonths */
            $noticeChangedMonths = [];
            foreach ($allDays as $dayDate) {
                $dayOfWeek = (int) $dayDate->format('N');
                if (($previousNotices[$dayOfWeek] ?? null) !== ($publishedNotices[$dayOfWeek] ?? null)) {
                    $y = (int) $dayDate->format('Y');
                    $m = (int) $dayDate->format('n');
                    $noticeChangedMonths[sprintf('%04d-%02d', $y, $m)] = [$y, $m];
                }
            }

            if ($noticeChangedMonths !== []) {
                /** @var array<string, StaffId> $staffToNotify */
                $staffToNotify = [];
                foreach ($staffMembers as $member) {
                    if ($member->isActive) {
                        $staffToNotify[$member->id->toString()] = $member->id;
                    }
                }
                foreach ($allStaffIds as $staffIdString) {
                    $staffToNotify[$staffIdString] ??= StaffId::fromString($staffIdString);
                }

                foreach ($staffToNotify as $staffIdString => $staffId) {
                    foreach ($noticeChangedMonths as $ymKey => [$year, $month]) {
                        $pairKey = $staffIdString.':'.$ymKey;
                        if (isset($notifiedPairs[$pairKey])) {
                            continue;
                        }
                        $notifiedPairs[$pairKey] = true;

                        $this->signatureChangeNotifier->notifyMonthDataChanged(
                            facilityId: $facilityId,
                            staffId: $staffId,
                            year: $year,
                            month: $month,
                            source: 'shift_planning.publish_week_schedule',
                            actor: $actor,
                            metadata: [
                                'iso_year' => $isoWeek->year,
                                'iso_week' => $isoWeek->week,
                                'facility_day_notice_changed' => true,
                            ],
                        );
                    }
                }
            }
        }
    }
}
