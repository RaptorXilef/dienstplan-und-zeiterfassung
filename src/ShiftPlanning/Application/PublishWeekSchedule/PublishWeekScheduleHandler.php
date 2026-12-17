<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishWeekSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\ReportingNotificationDispatcherInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;

final readonly class PublishWeekScheduleHandler
{
    private const int MAX_NOTE_LENGTH = 300;

    /** @var array<int, string> */
    private const array DAY_LABELS = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private FacilityNotificationRecipientLookupInterface $recipientLookup,
        private ReportingNotificationDispatcherInterface $notificationDispatcher,
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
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

            $ownRow = $rowsByStaffId[$staff->id->toString()] ?? null;
            $emailTextBody = $this->buildPersonalScheduleText(
                employeeName: $staff->displayName,
                facilityName: $facility->name,
                isoWeek: $isoWeek,
                ownRow: $ownRow,
                facilityDayNotices: $weekRecord->facilityDayNotices,
                publishNote: $publishNote,
                publisherName: $command->actor->getDisplayName(),
            );
            $emailHtmlBody = $this->buildPersonalScheduleHtml(
                employeeName: $staff->displayName,
                facilityName: $facility->name,
                isoWeek: $isoWeek,
                ownRow: $ownRow,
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
                emailHtmlBody: $emailHtmlBody,
                emailTextBody: $emailTextBody,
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

    /**
     * @param array<int, string> $facilityDayNotices
     */
    private function buildPersonalScheduleText(
        string $employeeName,
        string $facilityName,
        IsoWeek $isoWeek,
        ?EmployeeWeekRecord $ownRow,
        array $facilityDayNotices,
        ?string $publishNote,
        string $publisherName,
    ): string {
        $lines = [
            sprintf('Hallo %s,', $employeeName),
            '',
            sprintf('der Dienstplan fuer KW %d/%d (%s) wurde von %s veroeffentlicht.', $isoWeek->week, $isoWeek->year, $facilityName, $publisherName),
        ];

        if ($publishNote !== null) {
            $lines[] = '';
            $lines[] = 'Nachricht der Planung:';
            $lines[] = $publishNote;
        }

        $lines[] = '';
        $lines[] = 'Ihre persoenlichen Dienstzeiten:';
        $lines[] = '----------------------------------------';

        for ($day = 1; $day <= 7; ++$day) {
            $dayEntry = $ownRow?->days[$day] ?? null;
            $notice = $facilityDayNotices[$day] ?? null;
            if ($day >= 6 && $dayEntry === null && ($notice === null || trim($notice) === '')) {
                continue;
            }
            $dateLabel = $isoWeek->weekday($day)->format('d.m.Y');
            $shiftSummary = $this->formatDaySummary($dayEntry);

            $line = sprintf('%s (%s): %s', self::DAY_LABELS[$day], $dateLabel, $shiftSummary);
            if ($notice !== null && trim($notice) !== '') {
                $line .= sprintf(' [Einrichtung: %s]', trim($notice));
            }
            $lines[] = $line;
        }

        $lines[] = '----------------------------------------';
        $lines[] = 'Diese E-Mail enthaelt ausschliesslich Ihre eigenen Dienstzeiten und Termine.';
        $lines[] = 'Sie koennen den E-Mail-Versand fuer fertige Dienstplaene jederzeit unter Mein Konto > Sicherheit wieder deaktivieren.';

        return implode("\n", $lines);
    }

    /**
     * @param array<int, string> $facilityDayNotices
     */
    private function buildPersonalScheduleHtml(
        string $employeeName,
        string $facilityName,
        IsoWeek $isoWeek,
        ?EmployeeWeekRecord $ownRow,
        array $facilityDayNotices,
        ?string $publishNote,
        string $publisherName,
    ): string {
        $escapedEmployee = $this->escapeHtml($employeeName);
        $escapedFacility = $this->escapeHtml($facilityName);
        $escapedPublisher = $this->escapeHtml($publisherName);

        $html = sprintf(
            '<h2>Dienstplan KW %d/%d - %s</h2><p>Hallo %s,</p><p>der Dienstplan fuer KW %d/%d wurde von %s fertiggestellt und veroeffentlicht.</p>',
            $isoWeek->week,
            $isoWeek->year,
            $escapedFacility,
            $escapedEmployee,
            $isoWeek->week,
            $isoWeek->year,
            $escapedPublisher,
        );

        if ($publishNote !== null) {
            $html .= sprintf('<p><strong>Nachricht der Planung:</strong> %s</p>', nl2br($this->escapeHtml($publishNote), false));
        }

        $html .= '<table><thead><tr><th>Tag</th><th>Datum</th><th>Ihre Dienstzeiten / Hinweise</th></tr></thead><tbody>';

        for ($day = 1; $day <= 7; ++$day) {
            $dayEntry = $ownRow?->days[$day] ?? null;
            $notice = $facilityDayNotices[$day] ?? null;
            if ($day >= 6 && $dayEntry === null && ($notice === null || trim($notice) === '')) {
                continue;
            }
            $dateLabel = $isoWeek->weekday($day)->format('d.m.Y');
            $shiftSummary = $this->formatDaySummary($dayEntry);

            $cellContent = $this->escapeHtml($shiftSummary);
            if ($notice !== null && trim($notice) !== '') {
                $cellContent .= sprintf('<br><em>Einrichtung: %s</em>', $this->escapeHtml(trim($notice)));
            }

            $html .= sprintf(
                '<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
                $this->escapeHtml(self::DAY_LABELS[$day]),
                $this->escapeHtml($dateLabel),
                $cellContent,
            );
        }

        $html .= '</tbody></table>';
        $html .= '<p>Diese E-Mail enthaelt ausschliesslich Ihre eigenen Dienstzeiten und Termine. Ihre E-Mail-Einstellungen koennen Sie jederzeit unter Mein Konto &gt; Sicherheit anpassen.</p>';

        return $html;
    }

    private function formatDaySummary(?DayEntryRecord $entry): string
    {
        if ($entry === null) {
            return 'Frei';
        }

        $parts = [];

        $blocks = [];
        foreach ($entry->allPlannedBlocks() as $block) {
            $blocks[] = $this->formatBlock($block);
        }
        if ($blocks !== []) {
            $parts[] = implode(', ', $blocks);
        }

        if ($entry->dayNote !== null && trim($entry->dayNote) !== '') {
            $parts[] = trim($entry->dayNote);
        }

        $eventParts = [];
        foreach ($entry->dayEvents as $event) {
            $eventParts[] = $this->formatNonSensitiveEvent($event);
        }
        if ($eventParts !== []) {
            $parts[] = implode(', ', $eventParts);
        }

        if ($parts === []) {
            return 'Frei';
        }

        return implode(' | ', $parts);
    }

    private function formatBlock(ShiftBlockRecord $block): string
    {
        return sprintf(
            '%02d:%02d-%02d:%02d',
            $block->startHour,
            $block->startMinute,
            $block->endHour,
            $block->endMinute,
        );
    }

    private function formatNonSensitiveEvent(DayEventRecord $event): string
    {
        $publicEvent = $event->withoutPrivateNote();
        $label = $publicEvent->title;
        $timeRange = $publicEvent->timeRangeFormatted();
        if ($timeRange !== null) {
            $label .= sprintf(' (%s)', $timeRange);
        }
        if ($publicEvent->note !== null) {
            $label .= sprintf(': %s', $publicEvent->note);
        }

        return $label;
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
