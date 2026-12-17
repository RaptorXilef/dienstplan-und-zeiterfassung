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

    /**
     * @param list<string> $knownEmployeeNames
     */
    public function validate(
        EmployeeWeekDraft $draft,
        array $knownEmployeeNames,
        bool $isYouth = false,
        ?TimeOfDay $previousWeekLastDayEnd = null,
        ?int $previousWeekLastDayOfWeek = null,
        bool $checkRestPeriods = true,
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

        /** @var array<int, array{earliestStart: int, latestEnd: int}> $dayBounds */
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
            }
        }

        if ($checkRestPeriods) {
            $this->validateRestPeriods(
                dayBounds: $dayBounds,
                dayCount: count($draft->days),
                isYouth: $isYouth,
                previousWeekLastDayEnd: $previousWeekLastDayEnd,
                previousWeekLastDayOfWeek: $previousWeekLastDayOfWeek,
                errors: $errors,
            );
        }

        return new ShiftValidationResult($errors);
    }

    /**
     * @param list<ShiftBlockInput>      $additionalBlocks
     * @param list<ShiftValidationError> $errors
     *
     * @return ?array{earliestStart: int, latestEnd: int}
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
        foreach ($validBlocks as $block) {
            $startMin = ($block['range']->start->hour * 60) + $block['range']->start->minute;
            $endMin = ($block['range']->end->hour * 60) + $block['range']->end->minute;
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
        ];
    }

    /**
     * @param array<int, array{earliestStart: int, latestEnd: int}> $dayBounds
     * @param list<ShiftValidationError>                            $errors
     */
    private function validateRestPeriods(
        array $dayBounds,
        int $dayCount,
        bool $isYouth,
        ?TimeOfDay $previousWeekLastDayEnd,
        ?int $previousWeekLastDayOfWeek,
        array &$errors,
    ): void {
        $minRestMinutes = $isYouth ? self::YOUTH_MIN_REST_MINUTES : self::ADULT_MIN_REST_MINUTES;
        $minRestHours = intdiv($minRestMinutes, 60);
        $lawLabel = $isYouth ? 'JArbSchG' : 'ArbZG';

        if (
            $previousWeekLastDayEnd !== null
            && $previousWeekLastDayOfWeek !== null
            && $previousWeekLastDayOfWeek >= 1
            && $previousWeekLastDayOfWeek <= 7
            && isset($dayBounds[1])
        ) {
            $prevEndMinutes = ($previousWeekLastDayEnd->hour * 60) + $previousWeekLastDayEnd->minute;
            $intermediateDays = 7 - $previousWeekLastDayOfWeek;
            $restMinutes = (self::MINUTES_PER_DAY - $prevEndMinutes)
                + ($intermediateDays * self::MINUTES_PER_DAY)
                + $dayBounds[1]['earliestStart'];

            if ($restMinutes < $minRestMinutes) {
                $prevLabel = self::DAY_SHORT_LABELS[$previousWeekLastDayOfWeek];
                $errors[] = new ShiftValidationError(
                    code: ShiftValidationErrorCode::RestPeriodViolation,
                    message: sprintf(
                        'Vorwoche %s -> Mo: Ruhezeit unterschritten (%s h statt mind. %d Std. nach %s).',
                        $prevLabel,
                        Minutes::fromInt(max(0, $restMinutes))->format(),
                        $minRestHours,
                        $lawLabel,
                    ),
                    dayOfWeek: 1,
                    blockNumber: 1,
                );
            }
        }

        for ($day = 1; $day < $dayCount; ++$day) {
            $nextDay = $day + 1;
            if (!isset($dayBounds[$day]) || !isset($dayBounds[$nextDay])) {
                continue;
            }

            $restMinutes = (self::MINUTES_PER_DAY - $dayBounds[$day]['latestEnd']) + $dayBounds[$nextDay]['earliestStart'];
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
