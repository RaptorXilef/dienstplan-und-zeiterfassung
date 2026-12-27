<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\StaffId;

final readonly class RollingRotationRecord
{
    public string $id;
    public string $name;
    public ?string $shiftTypeId;
    public string $dayNote;

    /**
     * @var list<int>
     */
    public array $weekdays;

    /**
     * @var list<StaffId>
     */
    public array $participantStaffIds;

    /**
     * @param list<int>     $weekdays
     * @param list<StaffId> $participantStaffIds
     */
    public function __construct(
        string $id,
        string $name,
        ?string $shiftTypeId,
        array $weekdays,
        public int $startHour,
        public int $startMinute,
        public int $endHour,
        public int $endMinute,
        string $dayNote,
        array $participantStaffIds,
        public int $anchorWeek = 1,
        public int $rotationIntervalWeeks = 1,
        public bool $isActive = true,
        public int $anchorYear = 0,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || strlen($trimmedId) > 36) {
            throw new \InvalidArgumentException('Rotations-ID muss zwischen 1 und 36 Zeichen lang sein.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Rotationsname muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $trimmedShiftTypeId = $shiftTypeId !== null ? trim($shiftTypeId) : null;
        if ($trimmedShiftTypeId === '') {
            $trimmedShiftTypeId = null;
        }
        if ($trimmedShiftTypeId !== null && strlen($trimmedShiftTypeId) > 36) {
            throw new \InvalidArgumentException('Schichttyp-ID darf maximal 36 Zeichen lang sein.');
        }

        $normalizedWeekdays = [];
        foreach ($weekdays as $day) {
            if ($day < 1 || $day > 5) {
                throw new \InvalidArgumentException(sprintf('Wochentag muss zwischen 1 und 5 liegen, erhalten: %d.', $day));
            }
            $normalizedWeekdays[$day] = $day;
        }
        if ($normalizedWeekdays === []) {
            throw new \InvalidArgumentException('Mindestens ein Wochentag (Mo-Fr) muss fuer den rollenden Dienst gewaehlt sein.');
        }
        ksort($normalizedWeekdays);

        self::assertHour($startHour, 'startHour');
        self::assertMinute($startMinute, 'startMinute');
        self::assertHour($endHour, 'endHour');
        self::assertMinute($endMinute, 'endMinute');

        $startTotal = ($startHour * 60) + $startMinute;
        $endTotal = ($endHour * 60) + $endMinute;
        if ($endTotal <= $startTotal) {
            throw new \InvalidArgumentException('Endzeit eines rollenden Dienstes muss nach der Startzeit liegen.');
        }

        $trimmedDayNote = trim($dayNote);
        if (mb_strlen($trimmedDayNote) > 120) {
            throw new \InvalidArgumentException('Tagesnotiz darf maximal 120 Zeichen lang sein.');
        }

        $uniqueParticipants = [];
        $seen = [];
        foreach ($participantStaffIds as $staffId) {
            $key = $staffId->toString();
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $uniqueParticipants[] = $staffId;
        }
        if ($uniqueParticipants === []) {
            throw new \InvalidArgumentException('Mindestens eine teilnehmende Person muss fuer den rollenden Dienst gewaehlt sein.');
        }

        if ($anchorWeek < 1 || $anchorWeek > 53) {
            throw new \InvalidArgumentException(sprintf('Start-Kalenderwoche muss zwischen 1 und 53 liegen, erhalten: %d.', $anchorWeek));
        }

        if ($rotationIntervalWeeks < 1 || $rotationIntervalWeeks > 52) {
            throw new \InvalidArgumentException(sprintf('Rotationsintervall muss zwischen 1 und 52 Wochen liegen, erhalten: %d.', $rotationIntervalWeeks));
        }

        if ($anchorYear !== 0 && ($anchorYear < 2000 || $anchorYear > 2100)) {
            throw new \InvalidArgumentException(sprintf('Start-Jahr muss 0 oder zwischen 2000 und 2100 liegen, erhalten: %d.', $anchorYear));
        }

        $this->id = $trimmedId;
        $this->name = $trimmedName;
        $this->shiftTypeId = $trimmedShiftTypeId;
        $this->dayNote = $trimmedDayNote;
        $this->weekdays = array_values($normalizedWeekdays);
        $this->participantStaffIds = $uniqueParticipants;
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
