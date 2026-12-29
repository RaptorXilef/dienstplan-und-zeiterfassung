<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishMultipleWeeks;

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
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Domain\PublishedScheduleEmailContentBuilder;
use App\ShiftPlanning\Domain\PublishedWeekEmailSection;
use App\ShiftPlanning\Domain\WeekDraftDiffEvaluator;

final readonly class PublishMultipleWeeksHandler
{
    private const int MAX_NOTE_LENGTH = 300;
    private const int MAX_TITLE_WEEKS = 5;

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

    public function handle(PublishMultipleWeeksCommand $command): PublishMultipleWeeksResult
    {
        if (!$this->policy->canEditAny($command->actor)) {
            throw new ScheduleAccessDeniedException('Keine Berechtigung zum Freigeben von Wochenplaenen.');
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

        $requestedWeeks = $this->parseAndSortWeekKeys($command->weekKeys);

        /** @var array<int, list<IsoWeek>> $weeksByYear */
        $weeksByYear = [];
        foreach ($requestedWeeks as $isoWeek) {
            $weeksByYear[$isoWeek->year][] = $isoWeek;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        /** @var list<IsoWeek> $publishedWeeks */
        $publishedWeeks = [];
        /** @var list<IsoWeek> $skippedWeeks */
        $skippedWeeks = [];

        /**
         * @var list<array{
         *     isoWeek: IsoWeek,
         *     snapshot: WorkspaceSnapshot,
         *     previousPublishedSnapshot: ?PublishedWeekSnapshot,
         *     publishedWeek: WeekScheduleRecord,
         *     rowsByStaffId: array<string, EmployeeWeekRecord>,
         *     isDiffRepublish: bool,
         *     changeSummariesByStaffId: array<string, string>,
         *     changedNoticeDays: array<int, true>,
         *     changedAreaIds: array<string, true>,
         * }> $publishedPayloads
         */
        $publishedPayloads = [];

        foreach ($weeksByYear as $year => $yearWeeks) {
            $snapshot = $this->workspaceRepository->load($command->facilityId, $year);
            if ($snapshot === null) {
                throw WorkspaceNotLoadedException::forFacilityYear($command->facilityId, $year);
            }

            /** @var array<string, StaffMemberRecord> $staffById */
            $staffById = [];
            foreach ($snapshot->staffMembers as $member) {
                $staffById[$member->id->toString()] = $member;
            }

            /** @var array<int, WeekScheduleRecord> $weeksMap */
            $weeksMap = [];
            foreach ($snapshot->weeks as $existing) {
                $weeksMap[$existing->weekNumber] = $existing;
            }

            $yearModified = false;
            /** @var list<WeekScheduleRecord> $modifiedWeeksForYear */
            $modifiedWeeksForYear = [];

            foreach ($yearWeeks as $isoWeek) {
                $weekRecord = $weeksMap[$isoWeek->week] ?? new WeekScheduleRecord($isoWeek->week);

                $wasPreviouslyPublished = $weekRecord->isPublished();
                $previousPublishedSnapshot = $weekRecord->publishedSnapshot;

                ['publishedWeek' => $publishedWeek, 'hasChanges' => $hasScopedChanges] = $this->publishForActor(
                    weekRecord: $weekRecord,
                    staffById: $staffById,
                    actor: $command->actor,
                    now: $now,
                );

                if (!$hasScopedChanges || $publishedWeek === null) {
                    $skippedWeeks[] = $isoWeek;
                    continue;
                }

                $weeksMap[$isoWeek->week] = $publishedWeek;
                $modifiedWeeksForYear[] = $publishedWeek;
                $yearModified = true;
                $publishedWeeks[] = $isoWeek;

                $effectivePublishedWeek = $publishedWeek->publishedAsWeekRecord() ?? $publishedWeek;

                $isDiffRepublish = $wasPreviouslyPublished && $previousPublishedSnapshot !== null;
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

                $publishedPayloads[] = [
                    'isoWeek' => $isoWeek,
                    'snapshot' => $snapshot,
                    'previousPublishedSnapshot' => $previousPublishedSnapshot,
                    'publishedWeek' => $effectivePublishedWeek,
                    'rowsByStaffId' => $rowsByStaffId,
                    'isDiffRepublish' => $isDiffRepublish,
                    'changeSummariesByStaffId' => $changeSummariesByStaffId,
                    'changedNoticeDays' => $changedNoticeDays,
                    'changedAreaIds' => $changedAreaIds,
                ];
            }

            if ($yearModified) {
                $scopedWriter = $this->scopedWorkspaceWriter
                    ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
                if ($scopedWriter !== null) {
                    $scopedWriter->saveWeeks($command->facilityId, $year, $modifiedWeeksForYear);
                } else {
                    ksort($weeksMap);
                    $this->workspaceRepository->save($snapshot->withWeeks(array_values($weeksMap)));
                }
            }
        }

        if ($publishedWeeks === []) {
            return new PublishMultipleWeeksResult(
                publishedWeeks: [],
                skippedWeeks: $skippedWeeks,
                notificationsCreated: 0,
                emailsDelivered: 0,
            );
        }

        if ($this->signatureChangeNotifier !== null) {
            /** @var array<string, true> $notifiedPairs */
            $notifiedPairs = [];
            foreach ($publishedPayloads as $payload) {
                $this->notifyChangedMonthsAfterPublish(
                    facilityId: $facility->id,
                    isoWeek: $payload['isoWeek'],
                    previousPublishedSnapshot: $payload['previousPublishedSnapshot'],
                    publishedWeek: $payload['publishedWeek'],
                    staffMembers: $payload['snapshot']->staffMembers,
                    actor: $command->actor,
                    notifiedPairs: $notifiedPairs,
                );
            }
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($command->facilityId);
        $effectiveEmailScope = $facility->effectiveSchedulePublishEmailScope;

        // Pre-resolve linked user IDs across all published payloads in a single batch query
        /** @var array<string, StaffId> $candidateStaffIdsByKey */
        $candidateStaffIdsByKey = [];
        foreach ($publishedPayloads as $payload) {
            foreach ($payload['snapshot']->staffMembers as $staff) {
                if (!$staff->isActive || !$this->policy->canEditStaffRow($command->actor, $staff)) {
                    continue;
                }
                $candidateStaffIdsByKey[$staff->id->toString()] = $staff->id;
            }
        }
        $recipientUserIdsByStaffId = $this->recipientLookup->findUserIdsForLinkedStaffIds(
            $command->facilityId,
            array_values($candidateStaffIdsByKey),
        );

        // Collect ONE bundled payload per unique linked active user across all released weeks
        /**
         * @var array<string, array{
         *     userId: UserId,
         *     recipientStaff: StaffMemberRecord,
         *     allStaffMembers: list<StaffMemberRecord>,
         *     scheduleCodeTemplates: array<string, ScheduleCodeDefinition>,
         *     sections: list<PublishedWeekEmailSection>,
         * }> $recipientBundles
         */
        $recipientBundles = [];

        foreach ($publishedPayloads as $payload) {
            $snapshot = $payload['snapshot'];
            $publishedWeek = $payload['publishedWeek'];
            $isDiffRepublish = $payload['isDiffRepublish'];
            $changeSummariesByStaffId = $payload['changeSummariesByStaffId'];
            $changedNoticeDays = $payload['changedNoticeDays'];
            $changedAreaIds = $payload['changedAreaIds'];

            /** @var array<string, true> $seenUsersThisWeek */
            $seenUsersThisWeek = [];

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

                $recipientUserId = $recipientUserIdsByStaffId[$staffIdString] ?? null;
                if ($recipientUserId === null) {
                    continue;
                }

                $recipientKey = $recipientUserId->toString();
                if (isset($seenUsersThisWeek[$recipientKey])) {
                    continue;
                }
                $seenUsersThisWeek[$recipientKey] = true;

                $section = new PublishedWeekEmailSection(
                    isoWeek: $payload['isoWeek'],
                    rowsByStaffId: $payload['rowsByStaffId'],
                    facilityDayNotices: $publishedWeek->facilityDayNotices,
                    changeSummary: $ownChangeSummary,
                    wasRepublish: $isDiffRepublish,
                );

                if (!isset($recipientBundles[$recipientKey])) {
                    $templatesByCode = [];
                    foreach ($snapshot->scheduleCodeTemplates as $template) {
                        $templatesByCode[mb_strtolower($template->code)] = $template;
                    }
                    $recipientBundles[$recipientKey] = [
                        'userId' => $recipientUserId,
                        'recipientStaff' => $staff,
                        'allStaffMembers' => $snapshot->staffMembers,
                        'scheduleCodeTemplates' => $templatesByCode,
                        'sections' => [$section],
                    ];
                } else {
                    foreach ($snapshot->scheduleCodeTemplates as $template) {
                        $recipientBundles[$recipientKey]['scheduleCodeTemplates'][mb_strtolower($template->code)] = $template;
                    }
                    $recipientBundles[$recipientKey]['sections'][] = $section;
                }
            }
        }

        if ($recipientBundles === []) {
            return new PublishMultipleWeeksResult(
                publishedWeeks: $publishedWeeks,
                skippedWeeks: $skippedWeeks,
                notificationsCreated: 0,
                emailsDelivered: 0,
            );
        }

        /** @var list<NotificationDispatchItem> $dispatchItems */
        $dispatchItems = [];

        foreach ($recipientBundles as $bundle) {
            $sections = $bundle['sections'];
            $firstWeek = $sections[0]->isoWeek;
            $actionUrl = sprintf(
                '/facilities/%s/schedule/%d/%d',
                $command->facilityId->toString(),
                $firstWeek->year,
                $firstWeek->week,
            );

            $emailContent = $this->emailContentBuilder->buildBundled(
                scope: $effectiveEmailScope,
                facilityName: $facility->name,
                weekSections: $sections,
                recipient: $bundle['recipientStaff'],
                allStaffMembers: $bundle['allStaffMembers'],
                areas: $areas,
                publishNote: $publishNote,
                publisherName: $command->actor->getDisplayName(),
                customCatalog: $facility->effectiveScheduleCodeCatalog(array_values($bundle['scheduleCodeTemplates'])),
            );

            if (count($sections) === 1) {
                $only = $sections[0];
                if ($only->wasRepublish && $only->changeSummary !== null) {
                    $bellBody = sprintf(
                        '%s hat Ihren Dienstplan in KW %d/%d angepasst und freigegeben: %s',
                        $command->actor->getDisplayName(),
                        $only->isoWeek->week,
                        $only->isoWeek->year,
                        $only->changeSummary,
                    );
                    if ($publishNote !== null) {
                        $bellBody .= ' Hinweis: '.$publishNote;
                    }

                    $dispatchItems[] = new NotificationDispatchItem(
                        recipientUserId: $bundle['userId'],
                        facilityId: $command->facilityId,
                        type: NotificationType::OwnScheduleChanged,
                        title: sprintf('Dienstplan KW %d/%d geaendert', $only->isoWeek->week, $only->isoWeek->year),
                        body: $bellBody,
                        actionUrl: $actionUrl,
                        emailHtmlBody: $emailContent->htmlBody,
                        emailTextBody: $emailContent->textBody,
                    );
                } else {
                    $bellBody = $only->wasRepublish
                        ? sprintf(
                            '%s hat aktualisierte Aenderungen fuer den Dienstplan KW %d/%d (%s) freigegeben.',
                            $command->actor->getDisplayName(),
                            $only->isoWeek->week,
                            $only->isoWeek->year,
                            $facility->name,
                        )
                        : sprintf(
                            '%s hat den Dienstplan fuer KW %d/%d (%s) freigegeben.',
                            $command->actor->getDisplayName(),
                            $only->isoWeek->week,
                            $only->isoWeek->year,
                            $facility->name,
                        );
                    if ($publishNote !== null) {
                        $bellBody .= ' Hinweis: '.$publishNote;
                    }

                    $dispatchItems[] = new NotificationDispatchItem(
                        recipientUserId: $bundle['userId'],
                        facilityId: $command->facilityId,
                        type: NotificationType::SchedulePublished,
                        title: sprintf('Dienstplan KW %d/%d freigegeben', $only->isoWeek->week, $only->isoWeek->year),
                        body: $bellBody,
                        actionUrl: $actionUrl,
                        emailHtmlBody: $emailContent->htmlBody,
                        emailTextBody: $emailContent->textBody,
                    );
                }

                continue;
            }

            $weekLabels = array_map(
                static fn (PublishedWeekEmailSection $s): string => sprintf('KW %02d/%d', $s->isoWeek->week, $s->isoWeek->year),
                $sections,
            );
            $titleWeekList = count($weekLabels) <= self::MAX_TITLE_WEEKS
                ? implode(', ', $weekLabels)
                : sprintf(
                    '%s (+%d weitere)',
                    implode(', ', array_slice($weekLabels, 0, self::MAX_TITLE_WEEKS)),
                    count($weekLabels) - self::MAX_TITLE_WEEKS,
                );

            $bellBody = sprintf(
                '%s hat %d Dienstplaene (%s) fuer %s freigegeben.',
                $command->actor->getDisplayName(),
                count($sections),
                implode(', ', $weekLabels),
                $facility->name,
            );
            if ($publishNote !== null) {
                $bellBody .= ' Hinweis: '.$publishNote;
            }

            $dispatchItems[] = new NotificationDispatchItem(
                recipientUserId: $bundle['userId'],
                facilityId: $command->facilityId,
                type: NotificationType::SchedulePublished,
                title: sprintf('Dienstplaene freigegeben: %s', $titleWeekList),
                body: $bellBody,
                actionUrl: $actionUrl,
                emailHtmlBody: $emailContent->htmlBody,
                emailTextBody: $emailContent->textBody,
            );
        }

        $report = $this->notificationDispatcher->dispatchWithReport(...$dispatchItems);

        return new PublishMultipleWeeksResult(
            publishedWeeks: $publishedWeeks,
            skippedWeeks: $skippedWeeks,
            notificationsCreated: $report->notificationsCreated,
            emailsDelivered: $report->emailsDelivered,
        );
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     * @param array<string, true>     $notifiedPairs
     */
    private function notifyChangedMonthsAfterPublish(
        FacilityId $facilityId,
        IsoWeek $isoWeek,
        ?PublishedWeekSnapshot $previousPublishedSnapshot,
        WeekScheduleRecord $publishedWeek,
        array $staffMembers,
        AuthenticatedActorInterface $actor,
        array &$notifiedPairs,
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
                    source: 'shift_planning.publish_multiple_weeks',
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
                            source: 'shift_planning.publish_multiple_weeks',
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

    /**
     * @param list<string> $rawWeekKeys
     *
     * @return list<IsoWeek>
     */
    private function parseAndSortWeekKeys(array $rawWeekKeys): array
    {
        if ($rawWeekKeys === []) {
            throw new ScheduleInputValidationException('Bitte waehlen Sie mindestens eine Kalenderwoche zum Freigeben aus.');
        }

        /** @var array<string, IsoWeek> $parsed */
        $parsed = [];
        foreach ($rawWeekKeys as $rawKey) {
            $trimmed = trim($rawKey);
            if (preg_match('/^(\d{4})-W(\d{2})$/', $trimmed, $matches) !== 1) {
                throw new ScheduleInputValidationException(sprintf('Ungueltige Kalenderwoche "%s". Erwartetes Format: JJJJ-Www.', $trimmed));
            }

            $year = (int) $matches[1];
            $week = (int) $matches[2];

            try {
                $isoWeek = new IsoWeek($year, $week);
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException(sprintf('Ungueltige Kalenderwoche "%s".', $trimmed), previous: $exception);
            }

            $parsed[$isoWeek->format()] = $isoWeek;
        }

        $uniqueWeeks = array_values($parsed);
        usort(
            $uniqueWeeks,
            static fn (IsoWeek $left, IsoWeek $right): int => [$left->year, $left->week] <=> [$right->year, $right->week],
        );

        return $uniqueWeeks;
    }

    /**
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
            if (!$diff->status->hasUnpublishedChanges()) {
                return ['publishedWeek' => null, 'hasChanges' => false];
            }

            return [
                'publishedWeek' => $weekRecord->markPublished(
                    publishedAt: $now,
                    publishedByUserId: $actor->getActorUserId()->toString(),
                ),
                'hasChanges' => true,
            ];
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
        if (!$scopedDiff->status->hasUnpublishedChanges()) {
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
            'hasChanges' => true,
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
}
