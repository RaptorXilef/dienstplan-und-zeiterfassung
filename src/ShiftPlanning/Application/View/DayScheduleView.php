<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;

final readonly class DayScheduleView
{
    public function __construct(
        public int $dayOfWeek,
        public string $dateIso,
        public ?ShiftBlockView $block1,
        public ?ShiftBlockView $block2,
        public ?string $dayNote,
        public ?string $colorKey,
        public ?string $colorHex,
        public ?int $automaticBreakMinutes,
        public ?int $manualBreakCorrectionMinutes,
        public ?int $totalBreakMinutes,
        public ?int $workedMinutes,
        public ?int $grossMinutes,
        public ?int $netMinutes,
        public ?string $netFormatted,
        public ?float $manualOvertimeCorrectionDecimal,
        public ?int $manualOvertimeCorrectionMinutes,
        public ?string $manualOvertimeCorrectionTimeFormatted,
        public ?float $weeklyHoursOverride,
        public ?ApprovedAbsenceBadge $absenceBadge = null,
    ) {
    }

    public function hasOverrides(): bool
    {
        return ($this->block2 !== null && ($this->block2->start !== null || $this->block2->end !== null))
            || ($this->manualBreakCorrectionMinutes !== null && $this->manualBreakCorrectionMinutes !== 0)
            || ($this->manualOvertimeCorrectionDecimal !== null && $this->manualOvertimeCorrectionDecimal !== 0.0)
            || ($this->manualOvertimeCorrectionMinutes !== null && $this->manualOvertimeCorrectionMinutes !== 0)
            || $this->weeklyHoursOverride !== null;
    }

    /**
     * @return array{
     *     dayOfWeek: int,
     *     dateIso: string,
     *     block1: ?array{start: ?string, end: ?string},
     *     block2: ?array{start: ?string, end: ?string},
     *     dayNote: ?string,
     *     colorKey: ?string,
     *     colorHex: ?string,
     *     automaticBreakMinutes: ?int,
     *     manualBreakCorrectionMinutes: ?int,
     *     totalBreakMinutes: ?int,
     *     workedMinutes: ?int,
     *     grossMinutes: ?int,
     *     netMinutes: ?int,
     *     netFormatted: ?string,
     *     manualOvertimeCorrectionDecimal: ?float,
     *     manualOvertimeCorrectionMinutes: ?int,
     *     manualOvertimeCorrectionTimeFormatted: ?string,
     *     weeklyHoursOverride: ?float,
     *     hasOverrides: bool,
     *     absenceBadge: ?array{
     *         date: string,
     *         staffId: string,
     *         category: string,
     *         label: string,
     *         rangeFrom: string,
     *         rangeTo: string,
     *         isHourly: bool,
     *         hourlyWindow: ?string,
     *         source: string,
     *     },
     * }
     */
    public function toArray(): array
    {
        return [
            'dayOfWeek' => $this->dayOfWeek,
            'dateIso' => $this->dateIso,
            'block1' => $this->block1?->toArray(),
            'block2' => $this->block2?->toArray(),
            'dayNote' => $this->dayNote,
            'colorKey' => $this->colorKey,
            'colorHex' => $this->colorHex,
            'automaticBreakMinutes' => $this->automaticBreakMinutes,
            'manualBreakCorrectionMinutes' => $this->manualBreakCorrectionMinutes,
            'totalBreakMinutes' => $this->totalBreakMinutes,
            'workedMinutes' => $this->workedMinutes,
            'grossMinutes' => $this->grossMinutes,
            'netMinutes' => $this->netMinutes,
            'netFormatted' => $this->netFormatted,
            'manualOvertimeCorrectionDecimal' => $this->manualOvertimeCorrectionDecimal,
            'manualOvertimeCorrectionMinutes' => $this->manualOvertimeCorrectionMinutes,
            'manualOvertimeCorrectionTimeFormatted' => $this->manualOvertimeCorrectionTimeFormatted,
            'weeklyHoursOverride' => $this->weeklyHoursOverride,
            'hasOverrides' => $this->hasOverrides(),
            'absenceBadge' => $this->absenceBadge?->toArray(),
        ];
    }
}
