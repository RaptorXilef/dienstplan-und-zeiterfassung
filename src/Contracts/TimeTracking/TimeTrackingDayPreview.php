<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

/**
 * @phpstan-type DayPreviewWorkBlock array{
 *     start: string,
 *     end: ?string,
 *     workLocation: string,
 *     isRemote: bool,
 *     isOpen: bool,
 *     endsNextDay?: bool,
 *     fromPreviousDay?: bool
 * }
 * @phpstan-type DayPreviewBreakInterval array{
 *     start: string,
 *     end: ?string,
 *     durationMinutes: int,
 *     isOpen: bool,
 *     endsNextDay?: bool,
 *     fromPreviousDay?: bool
 * }
 */
final readonly class TimeTrackingDayPreview
{
    public const string STATUS_CHECKED_OUT = 'checked_out';
    public const string STATUS_OPEN_PUNCH = 'open_punch';
    public const string STATUS_NO_RECORD = 'no_record';

    /**
     * @param list<DayPreviewWorkBlock>     $workBlocks
     * @param list<DayPreviewBreakInterval> $breakIntervals
     */
    public function __construct(
        public string $dateIso,
        public string $dateGerman,
        public string $status,
        public string $statusLabel,
        public ?string $openSince,
        public array $workBlocks,
        public array $breakIntervals,
        public int $rawStampedBreakMinutes,
        public int $effectiveBreakMinutes,
        public ?int $netMinutes,
        public ?string $netFormatted,
        public ?string $plannedShiftSummary,
        public bool $hasStampedData,
        public ?string $suggestedStart,
        public ?string $suggestedEnd,
        public int $suggestedBreakMinutes,
        public string $summaryText,
        public bool $suggestedEndsNextDay = false,
    ) {
    }

    /**
     * @return array{
     *     dateIso: string,
     *     dateGerman: string,
     *     status: string,
     *     statusLabel: string,
     *     openSince: ?string,
     *     workBlocks: list<DayPreviewWorkBlock>,
     *     breakIntervals: list<DayPreviewBreakInterval>,
     *     rawStampedBreakMinutes: int,
     *     effectiveBreakMinutes: int,
     *     netMinutes: ?int,
     *     netFormatted: ?string,
     *     plannedShiftSummary: ?string,
     *     hasStampedData: bool,
     *     suggestedStart: ?string,
     *     suggestedEnd: ?string,
     *     suggestedBreakMinutes: int,
     *     suggestedEndsNextDay: bool,
     *     summaryText: string
     * }
     */
    public function toArray(): array
    {
        return [
            'dateIso' => $this->dateIso,
            'dateGerman' => $this->dateGerman,
            'status' => $this->status,
            'statusLabel' => $this->statusLabel,
            'openSince' => $this->openSince,
            'workBlocks' => $this->workBlocks,
            'breakIntervals' => $this->breakIntervals,
            'rawStampedBreakMinutes' => $this->rawStampedBreakMinutes,
            'effectiveBreakMinutes' => $this->effectiveBreakMinutes,
            'netMinutes' => $this->netMinutes,
            'netFormatted' => $this->netFormatted,
            'plannedShiftSummary' => $this->plannedShiftSummary,
            'hasStampedData' => $this->hasStampedData,
            'suggestedStart' => $this->suggestedStart,
            'suggestedEnd' => $this->suggestedEnd,
            'suggestedBreakMinutes' => $this->suggestedBreakMinutes,
            'suggestedEndsNextDay' => $this->suggestedEndsNextDay,
            'summaryText' => $this->summaryText,
        ];
    }
}
