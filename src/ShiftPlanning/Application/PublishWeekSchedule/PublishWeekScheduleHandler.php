<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishWeekSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\ReportingNotificationDispatcherInterface;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Domain\PublishedScheduleEmailContentBuilder;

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
    ) {
    }

    public function handle(PublishWeekScheduleCommand $command): PublishWeekScheduleResult
    {
        $isoWeek = new IsoWeek($command->year, $command->weekNumber);

        if (!$this->policy->canEditAny($command->actor)) {
            throw new ScheduleAccessDeniedException('Keine Berechtigung zum Veroeffentlichen des Wochenplans.');
        }

        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($command->facilityId);
        }

        if ($facility->storageMode !== FacilityStorageMode::Database) {
            throw new ScheduleInputValidationException('Die Funktion "Fertigstellen & Senden" ist nur im Datenbank-Modus verfuegbar.');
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

        $weekRecord = null;
        foreach ($snapshot->weeks as $candidateWeek) {
            if ($candidateWeek->weekNumber === $command->weekNumber) {
                $weekRecord = $candidateWeek;
                break;
            }
        }
        $weekRecord ??= new WeekScheduleRecord($command->weekNumber);

        /** @var array<string, EmployeeWeekRecord> $rowsByStaffId */
        $rowsByStaffId = [];
        foreach ($weekRecord->employeeRows as $row) {
            $rowsByStaffId[$row->staffId->toString()] = $row;
        }

        $actionUrl = sprintf(
            '/facilities/%s/schedule/%d/%d',
            $command->facilityId->toString(),
            $command->year,
            $command->weekNumber,
        );

        /** @var array<string, true> $dispatchedUserIds */
        $dispatchedUserIds = [];
        /** @var list<NotificationDispatchItem> $dispatchItems */
        $dispatchItems = [];

        foreach ($snapshot->staffMembers as $staff) {
            if (!$staff->isActive) {
                continue;
            }

            if (!$this->policy->canEditStaffRow($command->actor, $staff)) {
                continue;
            }

            $recipientUserId = $this->recipientLookup->findUserIdForLinkedStaff($command->facilityId, $staff->id);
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
                facilityDayNotices: $weekRecord->facilityDayNotices,
                publishNote: $publishNote,
                publisherName: $command->actor->getDisplayName(),
            );

            $bellBody = sprintf(
                '%s hat den Dienstplan fuer KW %d/%d (%s) fertiggestellt und veroeffentlicht.',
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
                title: sprintf('Dienstplan KW %d/%d veroeffentlicht', $command->weekNumber, $command->year),
                body: $bellBody,
                actionUrl: $actionUrl,
                emailHtmlBody: $emailContent->htmlBody,
                emailTextBody: $emailContent->textBody,
            );
        }

        if ($dispatchItems === []) {
            return new PublishWeekScheduleResult(
                weekNumber: $command->weekNumber,
                year: $command->year,
                notificationsCreated: 0,
                emailsDelivered: 0,
                recipientCount: 0,
            );
        }

        $report = $this->notificationDispatcher->dispatchWithReport(...$dispatchItems);

        return new PublishWeekScheduleResult(
            weekNumber: $command->weekNumber,
            year: $command->year,
            notificationsCreated: $report->notificationsCreated,
            emailsDelivered: $report->emailsDelivered,
            recipientCount: count($dispatchItems),
        );
    }
}
