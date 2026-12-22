<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class ShiftBlockRecord
{
    public function __construct(
        public int $startHour,
        public int $startMinute,
        public int $endHour,
        public int $endMinute,
    ) {
        self::assertHour($startHour, 'startHour');
        self::assertMinute($startMinute, 'startMinute');
        self::assertEndTime($endHour, $endMinute);
    }

    private static function assertHour(int $hour, string $field): void
    {
        if ($hour < 0 || $hour > 23) {
            throw new \InvalidArgumentException(sprintf('%s must be between 0 and 23, got %d.', $field, $hour));
        }
    }

    private static function assertEndTime(int $hour, int $minute): void
    {
        if ($hour === 24) {
            if ($minute !== 0) {
                throw new \InvalidArgumentException(sprintf('endMinute must be 0 when endHour is 24, got %d.', $minute));
            }

            return;
        }

        if ($hour < 0 || $hour > 23) {
            throw new \InvalidArgumentException(sprintf('endHour must be between 0 and 24, got %d.', $hour));
        }

        self::assertMinute($minute, 'endMinute');
    }

    private static function assertMinute(int $minute, string $field): void
    {
        if ($minute < 0 || $minute > 59) {
            throw new \InvalidArgumentException(sprintf('%s must be between 0 and 59, got %d.', $field, $minute));
        }
    }
}
