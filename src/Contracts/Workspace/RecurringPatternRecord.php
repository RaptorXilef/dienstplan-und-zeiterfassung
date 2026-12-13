<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\StaffId;

final readonly class RecurringPatternRecord
{
    public string $id;
    public string $name;

    /**
     * @var array<int, DayEntryRecord>
     */
    public array $days;

    /**
     * @param array<int, DayEntryRecord> $days
     */
    public function __construct(
        string $id,
        string $name,
        public StaffId $staffId,
        array $days = [],
        public bool $isActive = true,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || strlen($trimmedId) > 36) {
            throw new \InvalidArgumentException('Muster-ID muss zwischen 1 und 36 Zeichen lang sein.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Mustername muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $normalizedDays = [];
        foreach ($days as $dayKey => $entry) {
            if ($dayKey !== $entry->dayOfWeek) {
                throw new \InvalidArgumentException(sprintf('Tages-Schluessel %d stimmt nicht mit dayOfWeek %d ueberein.', $dayKey, $entry->dayOfWeek));
            }
            $normalizedDays[$dayKey] = $entry;
        }
        ksort($normalizedDays);

        $this->id = $trimmedId;
        $this->name = $trimmedName;
        $this->days = $normalizedDays;
    }
}
