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
        self::assertHour($endHour, 'endHour');
        self::assertMinute($endMinute, 'endMinute');
    }

    private static function assertHour(int $hour, string $field): void
    {
        if ($hour < 0 || $hour > 23) {
            throw new \InvalidArgumentException(sprintf('%s must be between 0 and 23, got %d.', $field, $hour));
        }
    }

    private static function assertMinute(int $minute, string $field): void
    {
        if ($minute < 0 || $minute > 59) {
            throw new \InvalidArgumentException(sprintf('%s must be between 0 and 59, got %d.', $field, $minute));
        }
    }
}
