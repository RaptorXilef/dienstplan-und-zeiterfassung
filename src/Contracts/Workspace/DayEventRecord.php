<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\AreaId;

final readonly class DayEventRecord
{
    public string $id;
    public ?string $templateId;
    public string $code;
    public string $title;
    public ?string $note;
    public ?string $privateNote;
    public ?string $createdByDisplayName;

    public function __construct(
        string $id,
        ?string $templateId,
        string $code,
        string $title,
        public ?int $startHour = null,
        public ?int $startMinute = null,
        public ?int $endHour = null,
        public ?int $endMinute = null,
        public bool $countsInGroupCoverage = false,
        public ?AreaId $targetAreaId = null,
        ?string $note = null,
        ?string $privateNote = null,
        public bool $enteredByEmployee = false,
        ?string $createdByDisplayName = null,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Day event id must not be empty.');
        }

        $trimmedCode = strtolower(trim($code));
        if ($trimmedCode === '') {
            $trimmedCode = 'custom';
        }

        $trimmedTitle = trim($title);
        if ($trimmedTitle === '') {
            throw new \InvalidArgumentException('Day event title must not be empty.');
        }

        $hasAnyTime = $startHour !== null || $startMinute !== null || $endHour !== null || $endMinute !== null;
        if ($hasAnyTime) {
            if ($startHour === null || $startMinute === null || $endHour === null || $endMinute === null) {
                throw new \InvalidArgumentException('Timed day event requires startHour, startMinute, endHour and endMinute.');
            }

            if ($startHour < 0 || $startHour > 23 || $startMinute < 0 || $startMinute > 59) {
                throw new \InvalidArgumentException(sprintf('Invalid day event start time %02d:%02d.', $startHour, $startMinute));
            }

            $validEnd = ($endHour >= 0 && $endHour <= 23 && $endMinute >= 0 && $endMinute <= 59)
                || ($endHour === 24 && $endMinute === 0);
            if (!$validEnd) {
                throw new \InvalidArgumentException(sprintf('Invalid day event end time %02d:%02d.', $endHour, $endMinute));
            }

            $startTotal = ($startHour * 60) + $startMinute;
            $endTotal = ($endHour * 60) + $endMinute;
            if ($startTotal >= $endTotal) {
                throw new \InvalidArgumentException(sprintf('Day event start time %02d:%02d must be before end time %02d:%02d.', $startHour, $startMinute, $endHour, $endMinute));
            }
        }

        $trimmedTemplateId = $templateId !== null ? trim($templateId) : null;
        $trimmedNote = $note !== null ? trim($note) : null;
        $trimmedPrivateNote = $privateNote !== null ? trim($privateNote) : null;
        $trimmedCreatedBy = $createdByDisplayName !== null ? trim($createdByDisplayName) : null;

        $this->id = $trimmedId;
        $this->templateId = $trimmedTemplateId === '' ? null : $trimmedTemplateId;
        $this->code = $trimmedCode;
        $this->title = $trimmedTitle;
        $this->note = $trimmedNote === '' ? null : $trimmedNote;
        $this->privateNote = $trimmedPrivateNote === '' ? null : $trimmedPrivateNote;
        $this->createdByDisplayName = $trimmedCreatedBy === '' ? null : $trimmedCreatedBy;
    }

    public function isTimed(): bool
    {
        return $this->startHour !== null && $this->startMinute !== null && $this->endHour !== null && $this->endMinute !== null;
    }

    public function startTotalMinutes(): ?int
    {
        if (!$this->isTimed()) {
            return null;
        }

        return ($this->startHour * 60) + $this->startMinute;
    }

    public function endTotalMinutes(): ?int
    {
        if (!$this->isTimed()) {
            return null;
        }

        return ($this->endHour * 60) + $this->endMinute;
    }

    public function startFormatted(): ?string
    {
        if ($this->startHour === null || $this->startMinute === null) {
            return null;
        }

        return sprintf('%02d:%02d', $this->startHour, $this->startMinute);
    }

    public function endFormatted(): ?string
    {
        if ($this->endHour === null || $this->endMinute === null) {
            return null;
        }

        return sprintf('%02d:%02d', $this->endHour, $this->endMinute);
    }

    public function timeRangeFormatted(): ?string
    {
        $start = $this->startFormatted();
        $end = $this->endFormatted();
        if ($start === null || $end === null) {
            return null;
        }

        return sprintf('%s-%s', $start, $end);
    }

    public function withoutPrivateNote(): self
    {
        if ($this->privateNote === null) {
            return $this;
        }

        return new self(
            id: $this->id,
            templateId: $this->templateId,
            code: $this->code,
            title: $this->title,
            startHour: $this->startHour,
            startMinute: $this->startMinute,
            endHour: $this->endHour,
            endMinute: $this->endMinute,
            countsInGroupCoverage: $this->countsInGroupCoverage,
            targetAreaId: $this->targetAreaId,
            note: $this->note,
            privateNote: null,
            enteredByEmployee: $this->enteredByEmployee,
            createdByDisplayName: $this->createdByDisplayName,
        );
    }
}
