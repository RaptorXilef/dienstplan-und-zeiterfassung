<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class WeekDraftDiffResult
{
    /**
     * @param array<string, array<int, WeekCellDiffKind>> $changedCellsByStaffAndDay
     * @param array<int, true>                            $changedNoticeDays
     * @param list<string>                                $affectedStaffIds
     */
    public function __construct(
        public WeekPublicationStatus $status,
        public array $changedCellsByStaffAndDay = [],
        public array $changedNoticeDays = [],
        public array $affectedStaffIds = [],
    ) {
    }

    public function cellDiffKind(string $staffId, int $dayOfWeek): ?WeekCellDiffKind
    {
        return $this->changedCellsByStaffAndDay[$staffId][$dayOfWeek] ?? null;
    }

    public function isNoticeDayChanged(int $dayOfWeek): bool
    {
        return isset($this->changedNoticeDays[$dayOfWeek]);
    }

    public function hasAnyUnpublishedChanges(): bool
    {
        return $this->status->hasUnpublishedChanges();
    }

    public function changedCellCount(): int
    {
        $count = 0;
        foreach ($this->changedCellsByStaffAndDay as $days) {
            $count += count($days);
        }

        return $count;
    }
}
