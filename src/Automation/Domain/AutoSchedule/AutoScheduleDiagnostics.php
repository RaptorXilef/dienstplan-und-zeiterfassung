<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

final readonly class AutoScheduleDiagnostics
{
    /**
     * @param list<string> $fairnessWarnings
     * @param list<string> $coverageExplanations
     * @param list<string> $infoNotes
     */
    public function __construct(
        public int $assignedShifts,
        public int $preservedAbsences,
        public int $preservedHolidays,
        public int $preservedExistingShifts,
        public int $skippedOutOfScopeStaff,
        public int $preferencesFulfilled,
        public int $preferencesMissed,
        public array $fairnessWarnings = [],
        public array $coverageExplanations = [],
        public array $infoNotes = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'assigned_shifts' => $this->assignedShifts,
            'preserved_absences' => $this->preservedAbsences,
            'preserved_holidays' => $this->preservedHolidays,
            'preserved_existing_shifts' => $this->preservedExistingShifts,
            'skipped_out_of_scope_staff' => $this->skippedOutOfScopeStaff,
            'preferences_fulfilled' => $this->preferencesFulfilled,
            'preferences_missed' => $this->preferencesMissed,
            'fairness_warnings' => $this->fairnessWarnings,
            'coverage_explanations' => $this->coverageExplanations,
            'info_notes' => $this->infoNotes,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            assignedShifts: is_int($data['assigned_shifts'] ?? null) ? $data['assigned_shifts'] : 0,
            preservedAbsences: is_int($data['preserved_absences'] ?? null) ? $data['preserved_absences'] : 0,
            preservedHolidays: is_int($data['preserved_holidays'] ?? null) ? $data['preserved_holidays'] : 0,
            preservedExistingShifts: is_int($data['preserved_existing_shifts'] ?? null) ? $data['preserved_existing_shifts'] : 0,
            skippedOutOfScopeStaff: is_int($data['skipped_out_of_scope_staff'] ?? null) ? $data['skipped_out_of_scope_staff'] : 0,
            preferencesFulfilled: is_int($data['preferences_fulfilled'] ?? null) ? $data['preferences_fulfilled'] : 0,
            preferencesMissed: is_int($data['preferences_missed'] ?? null) ? $data['preferences_missed'] : 0,
            fairnessWarnings: self::stringList($data['fairness_warnings'] ?? []),
            coverageExplanations: self::stringList($data['coverage_explanations'] ?? []),
            infoNotes: self::stringList($data['info_notes'] ?? []),
        );
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
