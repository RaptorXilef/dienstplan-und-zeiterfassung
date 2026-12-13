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

            $firstRange = $this->validateBlock($day->firstBlock, $dayOfWeek, 1, $errors);
            $secondRange = $this->validateBlock($day->secondBlock, $dayOfWeek, 2, $errors);

            if (
                $firstRange !== null
                && $secondRange !== null
                && $firstRange->isValid()
                && $secondRange->isValid()
                && !$firstRange->isFollowedWithoutOverlapBy($secondRange)
            ) {
                $errors[] = new ShiftValidationError(
                    code: ShiftValidationErrorCode::SecondShiftOverlapsFirst,
                    message: sprintf(
                        'Tag %d: Zweiter Dienstblock (%s) beginnt vor Ende des ersten Dienstblocks (%s).',
                        $dayOfWeek,
                        $secondRange->format(),
                        $firstRange->format(),
                    ),
                    dayOfWeek: $dayOfWeek,
                    blockNumber: 2,
                );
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
