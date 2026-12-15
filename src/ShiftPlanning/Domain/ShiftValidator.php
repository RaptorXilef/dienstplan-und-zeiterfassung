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

            $this->validateBlockSequence(
                firstBlock: $day->firstBlock,
                secondBlock: $day->secondBlock,
                additionalBlocks: $day->additionalBlocks,
                dayOfWeek: $dayOfWeek,
                errors: $errors,
                labelPrefix: '',
            );

            $this->validateBlockSequence(
                firstBlock: $day->actualFirstBlock,
                secondBlock: $day->actualSecondBlock,
                additionalBlocks: $day->actualAdditionalBlocks,
                dayOfWeek: $dayOfWeek,
                errors: $errors,
                labelPrefix: 'Ist-Korrektur ',
            );
        }

        return new ShiftValidationResult($errors);
    }

    /**
     * @param list<ShiftBlockInput>      $additionalBlocks
     * @param list<ShiftValidationError> $errors
     */
    private function validateBlockSequence(
        ?ShiftBlockInput $firstBlock,
        ?ShiftBlockInput $secondBlock,
        array $additionalBlocks,
        int $dayOfWeek,
        array &$errors,
        string $labelPrefix,
    ): void {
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
