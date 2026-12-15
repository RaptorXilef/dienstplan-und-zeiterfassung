<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\TimeRange;

final readonly class ShiftValidator
{
    /**
     * @param list<string> $knownEmployeeNames
     */
    public function validate(EmployeeWeekDraft $draft, array $knownEmployeeNames): ShiftValidationResult
    {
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

        foreach ($draft->days as $index => $day) {
            $dayOfWeek = $index + 1;

            /** @var list<array{number: int, range: TimeRange}> $validBlocks */
            $validBlocks = [];

            $firstRange = $this->validateBlock($day->firstBlock, $dayOfWeek, 1, $errors);
            if ($firstRange !== null && $firstRange->isValid()) {
                $validBlocks[] = ['number' => 1, 'range' => $firstRange];
            }

            $secondRange = $this->validateBlock($day->secondBlock, $dayOfWeek, 2, $errors);
            if ($secondRange !== null && $secondRange->isValid()) {
                $validBlocks[] = ['number' => 2, 'range' => $secondRange];
            }

            foreach ($day->additionalBlocks as $extraIndex => $extraBlock) {
                $blockNumber = $extraIndex + 3;
                $extraRange = $this->validateBlock($extraBlock, $dayOfWeek, $blockNumber, $errors);
                if ($extraRange !== null && $extraRange->isValid()) {
                    $validBlocks[] = ['number' => $blockNumber, 'range' => $extraRange];
                }
            }

            $validCount = count($validBlocks);
            for ($blockIdx = 1; $blockIdx < $validCount; ++$blockIdx) {
                $previous = $validBlocks[$blockIdx - 1];
                $current = $validBlocks[$blockIdx];

                if (!$previous['range']->isFollowedWithoutOverlapBy($current['range'])) {
                    $errors[] = new ShiftValidationError(
                        code: ShiftValidationErrorCode::SecondShiftOverlapsFirst,
                        message: $current['number'] === 2 && $previous['number'] === 1
                            ? sprintf(
                                'Tag %d: Zweiter Dienstblock (%s) beginnt vor Ende des ersten Dienstblocks (%s).',
                                $dayOfWeek,
                                $current['range']->format(),
                                $previous['range']->format(),
                            )
                            : sprintf(
                                'Tag %d: Dienstblock %d (%s) beginnt vor Ende von Dienstblock %d (%s).',
                                $dayOfWeek,
                                $current['number'],
                                $current['range']->format(),
                                $previous['number'],
                                $previous['range']->format(),
                            ),
                        dayOfWeek: $dayOfWeek,
                        blockNumber: $current['number'],
                    );
                }
            }
        }

        return new ShiftValidationResult($errors);
    }

    /**
     * @param list<ShiftValidationError> $errors
     */
    private function validateBlock(
        ?ShiftBlockInput $block,
        int $dayOfWeek,
        int $blockNumber,
        array &$errors,
    ): ?TimeRange {
        if ($block === null || $block->isEmpty()) {
            return null;
        }

        if ($block->isIncomplete()) {
            $errors[] = new ShiftValidationError(
                code: ShiftValidationErrorCode::IncompleteTimePair,
                message: sprintf('Tag %d, Block %d: Start- oder Endzeit fehlt.', $dayOfWeek, $blockNumber),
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
                message: sprintf('Tag %d, Block %d: Endzeit (%s) liegt vor der Startzeit (%s).', $dayOfWeek, $blockNumber, $range->end->format(), $range->start->format()),
                dayOfWeek: $dayOfWeek,
                blockNumber: $blockNumber,
            );
        } elseif ($range->isStartEqualToEnd()) {
            $errors[] = new ShiftValidationError(
                code: ShiftValidationErrorCode::StartEqualsEnd,
                message: sprintf('Tag %d, Block %d: Start- und Endzeit sind identisch (%s).', $dayOfWeek, $blockNumber, $range->start->format()),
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
