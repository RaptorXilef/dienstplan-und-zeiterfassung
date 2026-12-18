<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;

final readonly class DayScheduleView
{
    /**
     * @param list<DayEventView>          $dayEvents
     * @param list<ShiftBlockView>        $additionalBlocks
     * @param list<ShiftBlockView>        $actualAdditionalBlocks
     * @param list<ScheduleCodeBadgeView> $codeBadges
     */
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
        public ?ShiftBlockView $actualBlock1 = null,
        public ?ShiftBlockView $actualBlock2 = null,
        public ?int $actualBreakCorrectionMinutes = null,
        public ?string $actualCorrectionReason = null,
        public ?string $actualRecordedByDisplayName = null,
        public bool $isInactiveDay = false,
        public ?string $inactiveReason = null,
        public bool $isExternalWorkDay = false,
        public array $dayEvents = [],
        public array $additionalBlocks = [],
        public array $actualAdditionalBlocks = [],
        public ?string $timesheetRemarkOverride = null,
        public ?string $unpublishedDiffKind = null,
        public ?string $unpublishedDiffTooltip = null,
        public array $codeBadges = [],
    ) {
    }

    public function hasActualCorrection(): bool
    {
        return $this->actualBlock1 !== null && ($this->actualBlock1->start !== null || $this->actualBlock1->end !== null);
    }

    public function actualSummaryLabel(): ?string
    {
        if (!$this->hasActualCorrection() || $this->actualBlock1 === null) {
            return null;
        }

        $parts = [
            sprintf('%s-%s', $this->actualBlock1->start ?? '', $this->actualBlock1->end ?? ''),
        ];

        if ($this->actualBlock2 !== null && ($this->actualBlock2->start !== null || $this->actualBlock2->end !== null)) {
            $parts[] = sprintf('%s-%s', $this->actualBlock2->start ?? '', $this->actualBlock2->end ?? '');
        }

        $extraCount = count($this->actualAdditionalBlocks);
        $suffix = $extraCount > 0 ? sprintf(' +%d', $extraCount) : '';

        return 'Ist: '.implode(', ', $parts).$suffix;
    }

    public function actualSummaryTooltip(): string
    {
        $allRanges = [];
        if ($this->actualBlock1 !== null && ($this->actualBlock1->start !== null || $this->actualBlock1->end !== null)) {
            $allRanges[] = sprintf('%s-%s', $this->actualBlock1->start ?? '', $this->actualBlock1->end ?? '');
        }
        if ($this->actualBlock2 !== null && ($this->actualBlock2->start !== null || $this->actualBlock2->end !== null)) {
            $allRanges[] = sprintf('%s-%s', $this->actualBlock2->start ?? '', $this->actualBlock2->end ?? '');
        }
        foreach ($this->actualAdditionalBlocks as $extra) {
            if ($extra->start !== null || $extra->end !== null) {
                $allRanges[] = sprintf('%s-%s', $extra->start ?? '', $extra->end ?? '');
            }
        }

        $rangesText = $allRanges !== [] ? 'Ist-Zeiten: '.implode(', ', $allRanges) : '';
        if ($this->actualCorrectionReason !== null && $this->actualCorrectionReason !== '') {
            return $rangesText !== ''
                ? sprintf('%s - %s', $rangesText, $this->actualCorrectionReason)
                : $this->actualCorrectionReason;
        }

        return $rangesText !== ''
            ? $rangesText
            : 'Tatsaechliche Abweichung (Originalplan bleibt unveraendert)';
    }

    public function hasOverrides(): bool
    {
        return ($this->block2 !== null && ($this->block2->start !== null || $this->block2->end !== null))
            || $this->additionalBlocks !== []
            || $this->hasActualCorrection()
            || $this->actualAdditionalBlocks !== []
            || ($this->manualBreakCorrectionMinutes !== null && $this->manualBreakCorrectionMinutes !== 0)
            || ($this->manualOvertimeCorrectionDecimal !== null && $this->manualOvertimeCorrectionDecimal !== 0.0)
            || ($this->manualOvertimeCorrectionMinutes !== null && $this->manualOvertimeCorrectionMinutes !== 0)
            || $this->weeklyHoursOverride !== null
            || ($this->timesheetRemarkOverride !== null && $this->timesheetRemarkOverride !== '')
            || $this->dayEvents !== [];
    }

    /**
     * @return array{
     *     dayOfWeek: int,
     *     dateIso: string,
     *     block1: ?array{start: ?string, end: ?string},
     *     block2: ?array{start: ?string, end: ?string},
     *     additionalBlocks: list<array{start: ?string, end: ?string}>,
     *     actualBlock1: ?array{start: ?string, end: ?string},
     *     actualBlock2: ?array{start: ?string, end: ?string},
     *     actualAdditionalBlocks: list<array{start: ?string, end: ?string}>,
     *     actualBreakCorrectionMinutes: ?int,
     *     actualCorrectionReason: ?string,
     *     actualRecordedByDisplayName: ?string,
     *     hasActualCorrection: bool,
     *     actualSummaryLabel: ?string,
     *     dayNote: ?string,
     *     timesheetRemarkOverride: ?string,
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
     *     isInactiveDay: bool,
     *     inactiveReason: ?string,
     *     isExternalWorkDay: bool,
     *     dayEvents: list<array{
     *         id: string,
     *         templateId: ?string,
     *         code: string,
     *         title: string,
     *         start: ?string,
     *         end: ?string,
     *         timeRangeFormatted: ?string,
     *         countsInGroupCoverage: bool,
     *         targetAreaId: ?string,
     *         targetAreaName: ?string,
     *         note: ?string,
     *         privateNote: ?string,
     *         enteredByEmployee: bool,
     *         createdByDisplayName: ?string,
     *         pillLabel: string,
     *     }>,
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
     *     unpublishedDiffKind: ?string,
     *     unpublishedDiffTooltip: ?string,
     *     codeBadges: list<array{
     *         code: string,
     *         fullName: string,
     *         cssSlug: string,
     *         effectSummary: string,
     *         origin: string,
     *         isSensitive: bool,
     *     }>,
     * }
     */
    public function toArray(): array
    {
        return [
            'dayOfWeek' => $this->dayOfWeek,
            'dateIso' => $this->dateIso,
            'block1' => $this->block1?->toArray(),
            'block2' => $this->block2?->toArray(),
            'additionalBlocks' => array_map(
                static fn (ShiftBlockView $block): array => $block->toArray(),
                $this->additionalBlocks,
            ),
            'actualBlock1' => $this->actualBlock1?->toArray(),
            'actualBlock2' => $this->actualBlock2?->toArray(),
            'actualAdditionalBlocks' => array_map(
                static fn (ShiftBlockView $block): array => $block->toArray(),
                $this->actualAdditionalBlocks,
            ),
            'actualBreakCorrectionMinutes' => $this->actualBreakCorrectionMinutes,
            'actualCorrectionReason' => $this->actualCorrectionReason,
            'actualRecordedByDisplayName' => $this->actualRecordedByDisplayName,
            'hasActualCorrection' => $this->hasActualCorrection(),
            'actualSummaryLabel' => $this->actualSummaryLabel(),
            'dayNote' => $this->dayNote,
            'timesheetRemarkOverride' => $this->timesheetRemarkOverride,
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
            'isInactiveDay' => $this->isInactiveDay,
            'inactiveReason' => $this->inactiveReason,
            'isExternalWorkDay' => $this->isExternalWorkDay,
            'dayEvents' => array_map(
                static fn (DayEventView $event): array => $event->toArray(),
                $this->dayEvents,
            ),
            'absenceBadge' => $this->absenceBadge?->toArray(),
            'unpublishedDiffKind' => $this->unpublishedDiffKind,
            'unpublishedDiffTooltip' => $this->unpublishedDiffTooltip,
            'codeBadges' => array_map(
                static fn (ScheduleCodeBadgeView $badge): array => $badge->toArray(),
                $this->codeBadges,
            ),
        ];
    }
}
