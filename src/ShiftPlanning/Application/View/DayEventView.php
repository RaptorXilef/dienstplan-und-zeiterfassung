<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

use App\Contracts\Workspace\DayEventRecord;

final readonly class DayEventView
{
    public function __construct(
        public string $id,
        public ?string $templateId,
        public string $code,
        public string $title,
        public ?string $start,
        public ?string $end,
        public ?string $timeRangeFormatted,
        public bool $countsInGroupCoverage,
        public ?string $targetAreaId,
        public ?string $targetAreaName,
        public ?string $note,
        public ?string $privateNote,
        public bool $enteredByEmployee,
        public ?string $createdByDisplayName,
        public string $pillLabel,
    ) {
    }

    /**
     * @param array<string, string> $areaNamesById
     */
    public static function fromRecord(
        DayEventRecord $event,
        array $areaNamesById,
        bool $canViewPrivateNote,
    ): self {
        $targetAreaId = $event->targetAreaId?->toString();
        $targetAreaName = $targetAreaId !== null ? ($areaNamesById[$targetAreaId] ?? null) : null;
        $timeRange = $event->timeRangeFormatted();

        if ($targetAreaName !== null) {
            $baseLabel = sprintf('Springen -> %s', $targetAreaName);
        } else {
            $baseLabel = $event->title;
        }

        $pillLabel = $timeRange !== null
            ? sprintf('%s %s', $baseLabel, $timeRange)
            : $baseLabel;

        return new self(
            id: $event->id,
            templateId: $event->templateId,
            code: $event->code,
            title: $event->title,
            start: $event->startFormatted(),
            end: $event->endFormatted(),
            timeRangeFormatted: $timeRange,
            countsInGroupCoverage: $event->countsInGroupCoverage,
            targetAreaId: $targetAreaId,
            targetAreaName: $targetAreaName,
            note: $event->note,
            privateNote: $canViewPrivateNote ? $event->privateNote : null,
            enteredByEmployee: $event->enteredByEmployee,
            createdByDisplayName: $event->createdByDisplayName,
            pillLabel: $pillLabel,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     templateId: ?string,
     *     code: string,
     *     title: string,
     *     start: ?string,
     *     end: ?string,
     *     timeRangeFormatted: ?string,
     *     countsInGroupCoverage: bool,
     *     targetAreaId: ?string,
     *     targetAreaName: ?string,
     *     note: ?string,
     *     privateNote: ?string,
     *     enteredByEmployee: bool,
     *     createdByDisplayName: ?string,
     *     pillLabel: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'templateId' => $this->templateId,
            'code' => $this->code,
            'title' => $this->title,
            'start' => $this->start,
            'end' => $this->end,
            'timeRangeFormatted' => $this->timeRangeFormatted,
            'countsInGroupCoverage' => $this->countsInGroupCoverage,
            'targetAreaId' => $this->targetAreaId,
            'targetAreaName' => $this->targetAreaName,
            'note' => $this->note,
            'privateNote' => $this->privateNote,
            'enteredByEmployee' => $this->enteredByEmployee,
            'createdByDisplayName' => $this->createdByDisplayName,
            'pillLabel' => $this->pillLabel,
        ];
    }
}
