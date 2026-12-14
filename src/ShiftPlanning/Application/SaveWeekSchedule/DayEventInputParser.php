<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SaveWeekSchedule;

use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\TimeOfDay;
use App\ShiftPlanning\Application\ScheduleInputValidationException;

final readonly class DayEventInputParser
{
    /**
     * @param list<DayEventInput>                   $inputs
     * @param list<DayEventRecord>                  $existingEvents
     * @param array<string, DayEventTemplateRecord> $templatesById
     * @param array<string, true>                   $validAreaIdSet
     * @param callable(): string                    $idFactory
     *
     * @return list<DayEventRecord>
     */
    public function parseList(
        array $inputs,
        array $existingEvents,
        array $templatesById,
        array $validAreaIdSet,
        string $employeeName,
        int $dayOfWeek,
        bool $canViewPrivateNote,
        string $actorDisplayName,
        callable $idFactory,
    ): array {
        /** @var array<string, DayEventRecord> $existingById */
        $existingById = [];
        foreach ($existingEvents as $existing) {
            $existingById[$existing->id] = $existing;
        }

        $records = [];
        foreach ($inputs as $index => $input) {
            $eventLabel = sprintf('%s, Tag %d, Ereignis #%d', $employeeName, $dayOfWeek, $index + 1);

            $rawId = $input->id !== null ? trim($input->id) : '';
            $existing = $rawId !== '' ? ($existingById[$rawId] ?? null) : null;
            $eventId = $existing !== null ? $existing->id : ($rawId !== '' ? $rawId : $idFactory());

            $templateId = $input->templateId !== null && trim($input->templateId) !== ''
                ? trim($input->templateId)
                : null;
            $template = $templateId !== null ? ($templatesById[$templateId] ?? null) : null;

            $title = trim($input->title);
            if ($title === '' && $template !== null) {
                $title = $template->name;
            }
            if ($title === '') {
                throw new ScheduleInputValidationException(sprintf('%s: Titel darf nicht leer sein.', $eventLabel));
            }
            if (mb_strlen($title) > 120) {
                $title = mb_substr($title, 0, 120);
            }

            $code = strtolower(trim($input->code));
            if ($code === '') {
                $code = $template !== null ? $template->code : 'custom';
            }

            $startStr = $input->startTime !== null ? trim($input->startTime) : '';
            $endStr = $input->endTime !== null ? trim($input->endTime) : '';
            $startHour = null;
            $startMinute = null;
            $endHour = null;
            $endMinute = null;

            if ($startStr !== '' || $endStr !== '') {
                if ($startStr === '' || $endStr === '') {
                    throw new ScheduleInputValidationException(sprintf('%s: Start- und Endzeit muessen zusammen angegeben werden.', $eventLabel));
                }

                try {
                    $startObj = TimeOfDay::fromString($startStr);
                    $endObj = TimeOfDay::fromString($endStr);
                } catch (\InvalidArgumentException $exception) {
                    throw new ScheduleInputValidationException(sprintf('%s: Ungueltige Zeitangabe (%s).', $eventLabel, $exception->getMessage()), previous: $exception);
                }

                if ($startObj->toMinutesSinceMidnight() >= $endObj->toMinutesSinceMidnight()) {
                    throw new ScheduleInputValidationException(sprintf('%s: Startzeit muss vor Endzeit liegen.', $eventLabel));
                }

                $startHour = $startObj->hour;
                $startMinute = $startObj->minute;
                $endHour = $endObj->hour;
                $endMinute = $endObj->minute;
            }

            $targetAreaId = null;
            $rawTargetArea = $input->targetAreaId !== null ? trim($input->targetAreaId) : '';
            if ($rawTargetArea !== '') {
                try {
                    $parsedArea = AreaId::fromString($rawTargetArea);
                } catch (\InvalidArgumentException $exception) {
                    throw new ScheduleInputValidationException(sprintf('%s: Ungueltige Zielbereichs-ID.', $eventLabel), previous: $exception);
                }
                if ($validAreaIdSet !== [] && !isset($validAreaIdSet[$parsedArea->toString()])) {
                    throw new ScheduleInputValidationException(sprintf('%s: Zielbereich gehoert nicht zu dieser Einrichtung.', $eventLabel));
                }
                $targetAreaId = $parsedArea;
            }

            if ($template !== null && $template->requiresTargetArea && $targetAreaId === null) {
                throw new ScheduleInputValidationException(sprintf('%s: Fuer "%s" muss eine Zielgruppe ausgewaehlt werden.', $eventLabel, $template->name));
            }

            $countsInGroupCoverage = $input->countsInGroupCoverage;
            if ($template !== null && $template->code !== DayEventTemplateRecord::CODE_INDIVIDUELLE_NOTIZ) {
                $countsInGroupCoverage = $template->countsInGroupCoverage;
            }

            $rawNote = $input->note !== null ? trim($input->note) : '';
            $note = $rawNote !== '' ? mb_substr($rawNote, 0, 255) : null;

            $rawPrivateNote = $input->privateNote !== null ? trim($input->privateNote) : '';
            $incomingPrivateNote = $rawPrivateNote !== '' ? mb_substr($rawPrivateNote, 0, 255) : null;
            if ($canViewPrivateNote) {
                $privateNote = $incomingPrivateNote;
            } else {
                $privateNote = $existing !== null ? $existing->privateNote : $incomingPrivateNote;
            }

            $enteredByEmployee = $existing !== null ? $existing->enteredByEmployee : $input->enteredByEmployee;
            $createdByDisplayName = $existing !== null
                ? $existing->createdByDisplayName
                : (($input->createdByDisplayName !== null && trim($input->createdByDisplayName) !== '') ? trim($input->createdByDisplayName) : $actorDisplayName);

            try {
                $records[] = new DayEventRecord(
                    id: $eventId,
                    templateId: $templateId,
                    code: $code,
                    title: $title,
                    startHour: $startHour,
                    startMinute: $startMinute,
                    endHour: $endHour,
                    endMinute: $endMinute,
                    countsInGroupCoverage: $countsInGroupCoverage,
                    targetAreaId: $targetAreaId,
                    note: $note,
                    privateNote: $privateNote,
                    enteredByEmployee: $enteredByEmployee,
                    createdByDisplayName: $createdByDisplayName,
                );
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException(sprintf('%s: %s', $eventLabel, $exception->getMessage()), previous: $exception);
            }
        }

        return $records;
    }
}
