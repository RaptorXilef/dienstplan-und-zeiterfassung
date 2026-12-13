<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class ShiftTypeRecord
{
    public string $id;
    public string $code;
    public string $name;

    public function __construct(
        string $id,
        string $code,
        string $name,
        public int $startHour,
        public int $startMinute,
        public int $endHour,
        public int $endMinute,
        public int $sortOrder = 0,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || strlen($trimmedId) > 36) {
            throw new \InvalidArgumentException('Schichttyp-ID muss zwischen 1 und 36 Zeichen lang sein.');
        }

        $trimmedCode = trim($code);
        if ($trimmedCode === '' || mb_strlen($trimmedCode) > 32) {
            throw new \InvalidArgumentException('Schichttyp-Kuerzel muss zwischen 1 und 32 Zeichen lang sein.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Schichttyp-Name muss zwischen 1 und 120 Zeichen lang sein.');
        }

        self::assertHour($startHour, 'startHour');
        self::assertMinute($startMinute, 'startMinute');
        self::assertHour($endHour, 'endHour');
        self::assertMinute($endMinute, 'endMinute');

        $startTotal = ($startHour * 60) + $startMinute;
        $endTotal = ($endHour * 60) + $endMinute;
        if ($endTotal <= $startTotal) {
            throw new \InvalidArgumentException('Endzeit eines Schichttyps muss nach der Startzeit liegen.');
        }

        if ($sortOrder < 0) {
            throw new \InvalidArgumentException('Sortierreihenfolge darf nicht negativ sein.');
        }

        $this->id = $trimmedId;
        $this->code = $trimmedCode;
        $this->name = $trimmedName;
    }

    public function startFormatted(): string
    {
        return sprintf('%02d:%02d', $this->startHour, $this->startMinute);
    }

    public function endFormatted(): string
    {
        return sprintf('%02d:%02d', $this->endHour, $this->endMinute);
    }

    public function timeRangeLabel(): string
    {
        return sprintf('%s-%s', $this->startFormatted(), $this->endFormatted());
    }

    private static function assertHour(int $hour, string $field): void
    {
        if ($hour < 0 || $hour > 23) {
            throw new \InvalidArgumentException(sprintf('%s muss zwischen 0 und 23 liegen, erhalten: %d.', $field, $hour));
        }
    }

    private static function assertMinute(int $minute, string $field): void
    {
        if ($minute < 0 || $minute > 59) {
            throw new \InvalidArgumentException(sprintf('%s muss zwischen 0 und 59 liegen, erhalten: %d.', $field, $minute));
        }
    }
}
