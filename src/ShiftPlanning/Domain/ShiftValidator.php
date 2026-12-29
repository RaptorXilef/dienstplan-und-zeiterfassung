<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;

final readonly class ShiftValidator
{
    private const int MINUTES_PER_DAY = 1440;
    private const int ADULT_MIN_REST_MINUTES = 660; // 11h per ArbZG
    private const int YOUTH_MIN_REST_MINUTES = 720; // 12h per JArbSchG
    private const int ADULT_MAX_DAILY_NET_MINUTES = 600; // 10h per ArbZG Sec. 3
    private const int YOUTH_MAX_DAILY_NET_MINUTES = 480; // 8h per JArbSchG Sec. 8
    private const int YOUTH_EARLIEST_START_MINUTES = 360; // 06:00 per JArbSchG Sec. 14
    private const int YOUTH_LATEST_END_MINUTES = 1200; // 20:00 per JArbSchG Sec. 14

    /** @var array<int, string> */
    private const array DAY_SHORT_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function __construct(
        private CrossWeekRestPeriodChecker $crossWeekRestChecker = new CrossWeekRestPeriodChecker(),
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    /**
     * @param list<string>          $knownEmployeeNames
     * @param array<int, bool>|null $dailyIsMinor
     */
    public function validate(
        EmployeeWeekDraft $draft,
        array $knownEmployeeNames,
        bool $isYouth = false,
        ?TimeOfDay $previousWeekLastDayEnd = null,
        ?int $previousWeekLastDayOfWeek = null,
        bool $checkRestPeriods = true,
        ?int $previousWeekLastDayEndMinutes = null,
        ?\DateTimeImmutable $weekStartDate = null,
        ?array $dailyIsMinor = null,
        BreakCalculationMode $breakMode = BreakCalculationMode::MinuteExact,
        bool $checkLegalLimits = true,
    ): ShiftValidationResult {
        /** @var list<ShiftValidationError> $errors */
        $errors = [];

        $normalizedKnown = [];
        foreach ($knownEmployeeNames as $knownName) {
            $normalized = $this->normalizeName($knownName);
            if ($normalized !== '') {
                $normalizedKnown[$normalized] = true;
            }
        }

        $hasAnyEntry = false;
        foreach ($draft->days as $day) {
            if ($day->hasAnyEntry()) {
                $hasAnyEntry = true;
                break;
            }
        }

        $normalizedEmployeeName = $this->normalizeName($draft->employeeName ?? '');

        if ($normalizedEmployeeName === '') {
            if ($hasAnyEntry) {
                $errors[] = new ShiftValidationError(
                    code: ShiftValidationErrorCode::MissingEmployeeName,
                    message: 'Es sind Eintraege vorhanden, aber kein Mitarbeitername angegeben.',
                );
            }
        } elseif (!isset($normalizedKnown[$normalizedEmployeeName])) {
            $errors[] = new ShiftValidationError(
                code: ShiftValidationErrorCode::UnknownEmployee,
                message: sprintf('Unbekannter Mitarbeiter "%s".', trim((string) $draft->employeeName)),
            );
        }

        /** @var array<int, array{earliestStart: int, latestEnd: int, validRanges: list<TimeRange>}> $dayBounds */
        $dayBounds = [];

        foreach ($draft->days as $index => $day) {
            $dayOfWeek = $index + 1;

            $plannedBounds = $this->validateBlockSequence(
                firstBlock: $day->firstBlock,
                secondBlock: $day->secondBlock,
                additionalBlocks: $day->additionalBlocks,
                dayOfWeek: $dayOfWeek,
                errors: $errors,
                labelPrefix: '',
            );

            $actualBounds = $this->validateBlockSequence(
                firstBlock: $day->actualFirstBlock,
                secondBlock: $day->actualSecondBlock,
                additionalBlocks: $day->actualAdditionalBlocks,
                dayOfWeek: $dayOfWeek,
                errors: $errors,
                labelPrefix: 'Ist-Korrektur ',
            );

            $effectiveBounds = $actualBounds ?? $plannedBounds;
            if ($effectiveBounds !== null) {
                $dayBounds[$dayOfWeek] = $effectiveBounds;

                if ($checkLegalLimits) {
                    $dayIsMinor = $dailyIsMinor[$dayOfWeek] ?? $isYouth;
                    $this->validateDailyLegalLimits(
                        dayOfWeek: $dayOfWeek,
                        bounds: $effectiveBounds,
                        note: $day->note,
                        isMinor: $dayIsMinor,
                        breakMode: $breakMode,
                        errors: $errors,
                    );
                }
            }
        }

        if ($checkRestPeriods) {
            $this->validateRestPeriods(
                dayBounds: $dayBounds,
                dayCount: count($draft->days),
                isYouth: $isYouth,
                dailyIsMinor: $dailyIsMinor,
                previousWeekLastDayEnd: $previousWeekLastDayEnd,
                previousWeekLastDayEndMinutes: $previousWeekLastDayEndMinutes,
                previousWeekLastDayOfWeek: $previousWeekLastDayOfWeek,
                weekStartDate: $weekStartDate,
                errors: $errors,
            );
        }

        return new ShiftValidationResult($errors);
    }

    /**
     * @param list<ShiftBlockInput>      $additionalBlocks
     * @param list<ShiftValidationError> $errors
     *
     * @return ?array{earliestStart: int, latestEnd: int, validRanges: list<TimeRange>}
     */
    private function validateBlockSequence(
        ?ShiftBlockInput $firstBlock,
        ?ShiftBlockInput $secondBlock,
        array $additionalBlocks,
        int $dayOfWeek,
        array &$errors,
        string $labelPrefix,
    ): ?array {
        /** @var list<array{number: int, range: TimeRange}> $validBlocks */
        $validBlocks = [];

        $firstRange = $this->validateBlock($firstBlock, $dayOfWeek, 1, $errors, $labelPrefix);
        if ($firstRange !== null && $firstRange->isValid()) {
            $validBlocks[] = ['number' => 1, 'range' => $firstRange];
        }

        $secondRange = $this->validateBlock($secondBlock, $dayOfWeek, 2, $errors, $labelPrefix);
        if ($secondRange !== null && $secondRange->isValid()) {
            $validBlocks[] = ['number' => 2, 'range' => $secondRange];
        }

        foreach ($additionalBlocks as $extraIndex => $extraBlock) {
            $blockNumber = $extraIndex + 3;
            $extraRange = $this->validateBlock($extraBlock, $dayOfWeek, $blockNumber, $errors, $labelPrefix);
            if ($extraRange !== null && $extraRange->isValid()) {
                $validBlocks[] = ['number' => $blockNumber, 'range' => $extraRange];
            }
        }

        $validCount = count($validBlocks);
        for ($blockIdx = 1; $blockIdx < $validCount; ++$blockIdx) {
            $previous = $validBlocks[$blockIdx - 1];
            $current = $validBlocks[$blockIdx];

            if (!$previous['range']->isFollowedWithoutOverlapBy($current['range'])) {
                if ($labelPrefix !== '') {
                    $message = sprintf(
                        'Tag %d: %sBlock %d (%s) beginnt vor Ende von %sBlock %d (%s).',
                        $dayOfWeek,
                        $labelPrefix,
                        $current['number'],
                        $current['range']->format(),
                        $labelPrefix,
                        $previous['number'],
                        $previous['range']->format(),
                    );
                } elseif ($current['number'] === 2 && $previous['number'] === 1) {
                    $message = sprintf(
                        'Tag %d: Zweiter Dienstblock (%s) beginnt vor Ende des ersten Dienstblocks (%s).',
                        $dayOfWeek,
                        $current['range']->format(),
                        $previous['range']->format(),
                    );
                } else {
                    $message = sprintf(
                        'Tag %d: Dienstblock %d (%s) beginnt vor Ende von Dienstblock %d (%s).',
                        $dayOfWeek,
                        $current['number'],
                        $current['range']->format(),
                        $previous['number'],
                        $previous['range']->format(),
                    );
                }

                $errors[] = new ShiftValidationError(
                    code: ShiftValidationErrorCode::SecondShiftOverlapsFirst,
                    message: $message,
                    dayOfWeek: $dayOfWeek,
                    blockNumber: $current['number'],
                );
            }
        }

        if ($validBlocks === []) {
            return null;
        }

        $earliestStart = \PHP_INT_MAX;
        $latestEnd = 0;
        /** @var list<TimeRange> $validRanges */
        $validRanges = [];
        foreach ($validBlocks as $block) {
            $validRanges[] = $block['range'];
            $startMin = $block['range']->start->toMinutesSinceMidnight();
            $endMin = $block['range']->endMinutes();
            if ($startMin < $earliestStart) {
                $earliestStart = $startMin;
            }
            if ($endMin > $latestEnd) {
                $latestEnd = $endMin;
            }
        }

        return [
            'earliestStart' => $earliestStart,
            'latestEnd' => $latestEnd,
            'validRanges' => $validRanges,
        ];
    }

    /**
     * @param array{earliestStart: int, latestEnd: int, validRanges: list<TimeRange>} $bounds
     * @param list<ShiftValidationError>                                              $errors
     */
    private function validateDailyLegalLimits(
        int $dayOfWeek,
        array $bounds,
        ?string $note,
        bool $isMinor,
        BreakCalculationMode $breakMode,
        array &$errors,
    ): void {
        $dayLabel = self::DAY_SHORT_LABELS[$dayOfWeek] ?? sprintf('Tag %d', $dayOfWeek);
        $ranges = $bounds['validRanges'];

        $totalDurationMinutes = 0;
        foreach ($ranges as $range) {
            $totalDurationMinutes += $range->duration()->value;
        }

        $firstRange = $ranges[0] ?? null;
        $secondRange = $ranges[1] ?? null;
        $additionalRanges = count($ranges) > 2 ? array_slice($ranges, 2) : [];
        $breakMinutes = $this->breakCalculator->calculate(
            firstBlock: $firstRange,
            secondBlock: $secondRange,
            isYouth: $isMinor,
            mode: $breakMode,
            note: $note,
            additionalBlocks: $additionalRanges,
        )->totalBreak->toInt();
        $netMinutes = max(0, $totalDurationMinutes - $breakMinutes);

        $maxNetMinutes = $isMinor ? self::YOUTH_MAX_DAILY_NET_MINUTES : self::ADULT_MAX_DAILY_NET_MINUTES;
        if ($netMinutes > $maxNetMinutes) {
            $maxHours = intdiv($maxNetMinutes, 60);
            $lawLabel = $isMinor ? 'JArbSchG' : 'ArbZG';
            $errors[] = new ShiftValidationError(
                code: ShiftValidationErrorCode::MaxDailyWorkTimeExceeded,
                message: sprintf(
                    '%s: Hoechstarbeitszeit ueberschritten (%s h netto statt max. %d Std. nach %s).',
                    $dayLabel,
                    Minutes::fromInt($netMinutes)->format(),
                    $maxHours,
                    $lawLabel,
                ),
                dayOfWeek: $dayOfWeek,
                blockNumber: 1,
            );
        }

        if ($isMinor) {
            if ($bounds['earliestStart'] < self::YOUTH_EARLIEST_START_MINUTES || $bounds['latestEnd'] > self::YOUTH_LATEST_END_MINUTES) {
                $errors[] = new ShiftValidationError(
                    code: ShiftValidationErrorCode::YouthNightWorkViolation,
                    message: sprintf(
                        '%s: Nachtruhe fuer Jugendliche verletzt (Einsatz ausserhalb 06:00-20:00 Uhr nach JArbSchG).',
                        $dayLabel,
                    ),
                    dayOfWeek: $dayOfWeek,
                    blockNumber: 1,
                );
            }

            if ($dayOfWeek >= 6) {
                $errors[] = new ShiftValidationError(
                    code: ShiftValidationErrorCode::YouthWeekendWorkViolation,
                    message: sprintf(
                        '%s: Wochenendarbeit fuer Jugendliche ist nach JArbSchG grundsaetzlich unzulaessig.',
                        $dayLabel,
                    ),
                    dayOfWeek: $dayOfWeek,
                    blockNumber: 1,
                );
            }
        }
    }

    /**
     * @param array<int, array{earliestStart: int, latestEnd: int, validRanges: list<TimeRange>}> $dayBounds
     * @param array<int, bool>|null                                                               $dailyIsMinor
     * @param list<ShiftValidationError>                                                          $errors
     */
    private function validateRestPeriods(
        array $dayBounds,
        int $dayCount,
        bool $isYouth,
        ?array $dailyIsMinor,
        ?TimeOfDay $previousWeekLastDayEnd,
        ?int $previousWeekLastDayEndMinutes,
        ?int $previousWeekLastDayOfWeek,
        ?\DateTimeImmutable $weekStartDate,
        array &$errors,
    ): void {
        $mondayIsYouth = $dailyIsMinor[1] ?? $isYouth;

        $crossWeekViolation = $this->crossWeekRestChecker->evaluate(
            previousWeekLastDayEnd: $previousWeekLastDayEnd,
            previousWeekLastDayOfWeek: $previousWeekLastDayOfWeek,
            mondayEarliestStartMinutes: $dayBounds[1]['earliestStart'] ?? null,
            isYouth: $mondayIsYouth,
            previousWeekLastDayEndMinutes: $previousWeekLastDayEndMinutes,
            weekStartDate: $weekStartDate,
        );
        if ($crossWeekViolation !== null) {
            $errors[] = $crossWeekViolation;
        }

        $mondayLocal = null;
        if ($weekStartDate !== null) {
            $tz = new \DateTimeZone('Europe/Berlin');
            $parsedMonday = \DateTimeImmutable::createFromFormat('!Y-m-d', $weekStartDate->format('Y-m-d'), $tz);
            if ($parsedMonday !== false) {
                $mondayLocal = $parsedMonday;
            }
        }

        for ($day = 1; $day < $dayCount; ++$day) {
            $nextDay = $day + 1;
            if (!isset($dayBounds[$day]) || !isset($dayBounds[$nextDay])) {
                continue;
            }

            $restIsYouth = $dailyIsMinor[$nextDay] ?? $isYouth;
            $minRestMinutes = $restIsYouth ? self::YOUTH_MIN_REST_MINUTES : self::ADULT_MIN_REST_MINUTES;
            $minRestHours = intdiv($minRestMinutes, 60);
            $lawLabel = $restIsYouth ? 'JArbSchG' : 'ArbZG';

            if ($mondayLocal !== null) {
                $prevDayLocal = $mondayLocal->modify(sprintf('+%d days', $day - 1));
                $nextDayLocal = $mondayLocal->modify(sprintf('+%d days', $nextDay - 1));
                $prevEndMins = $dayBounds[$day]['latestEnd'];
                $prevEndAt = $prevEndMins >= self::MINUTES_PER_DAY
                    ? $prevDayLocal->modify('+1 day')->setTime(0, 0)
                    : $prevDayLocal->setTime(intdiv($prevEndMins, 60), $prevEndMins % 60);
                $nextStartMins = $dayBounds[$nextDay]['earliestStart'];
                $nextStartAt = $nextDayLocal->setTime(intdiv($nextStartMins, 60), $nextStartMins % 60);
                $restMinutes = intdiv($nextStartAt->getTimestamp() - $prevEndAt->getTimestamp(), 60);
            } else {
                $restMinutes = (self::MINUTES_PER_DAY - $dayBounds[$day]['latestEnd']) + $dayBounds[$nextDay]['earliestStart'];
            }

            if ($restMinutes < $minRestMinutes) {
                $prevLabel = self::DAY_SHORT_LABELS[$day] ?? sprintf('Tag %d', $day);
                $nextLabel = self::DAY_SHORT_LABELS[$nextDay] ?? sprintf('Tag %d', $nextDay);
                $errors[] = new ShiftValidationError(
                    code: ShiftValidationErrorCode::RestPeriodViolation,
                    message: sprintf(
                        '%s -> %s: Ruhezeit unterschritten (%s h statt mind. %d Std. nach %s).',
                        $prevLabel,
                        $nextLabel,
                        Minutes::fromInt(max(0, $restMinutes))->format(),
                        $minRestHours,
                        $lawLabel,
                    ),
                    dayOfWeek: $nextDay,
                    blockNumber: 1,
                );
            }
        }
    }

    /**
     * @param list<ShiftValidationError> $errors
     */
    private function validateBlock(
        ?ShiftBlockInput $block,
        int $dayOfWeek,
        int $blockNumber,
        array &$errors,
        string $labelPrefix = '',
    ): ?TimeRange {
        if ($block === null || $block->isEmpty()) {
            return null;
        }

        if ($block->isIncomplete()) {
            $errors[] = new ShiftValidationError(
                code: ShiftValidationErrorCode::IncompleteTimePair,
                message: sprintf('Tag %d, %sBlock %d: Start- oder Endzeit fehlt.', $dayOfWeek, $labelPrefix, $blockNumber),
                dayOfWeek: $dayOfWeek,
                blockNumber: $blockNumber,
            );

            return null;
        }

        $range = $block->toTimeRange();
        if ($range === null) {
            return null;
        }

        if ($range->isEndBeforeStart()) {
            $errors[] = new ShiftValidationError(
                code: ShiftValidationErrorCode::EndBeforeStart,
                message: sprintf('Tag %d, %sBlock %d: Endzeit (%s) liegt vor der Startzeit (%s).', $dayOfWeek, $labelPrefix, $blockNumber, $range->end->format(), $range->start->format()),
                dayOfWeek: $dayOfWeek,
                blockNumber: $blockNumber,
            );
        } elseif ($range->isStartEqualToEnd()) {
            $errors[] = new ShiftValidationError(
                code: ShiftValidationErrorCode::StartEqualsEnd,
                message: sprintf('Tag %d, %sBlock %d: Start- und Endzeit sind identisch (%s).', $dayOfWeek, $labelPrefix, $blockNumber, $range->start->format()),
                dayOfWeek: $dayOfWeek,
                blockNumber: $blockNumber,
            );
        }

        return $range;
    }

    private function normalizeName(string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return '';
        }

        $collapsed = (string) preg_replace('/\s+/u', ' ', $trimmed);

        return mb_strtolower($collapsed, 'UTF-8');
    }
}
