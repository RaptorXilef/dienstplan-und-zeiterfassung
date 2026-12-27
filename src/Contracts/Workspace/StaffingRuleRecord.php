<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\AreaId;

final readonly class StaffingRuleRecord
{
    public string $id;
    public string $name;
    public ?AreaId $areaId;
    public StaffingRuleScopeMode $scopeMode;
    public ?string $shiftTypeId;

    /**
     * @var list<int>
     */
    public array $weekdays;

    /**
     * @param list<int> $weekdays
     */
    public function __construct(
        string $id,
        string $name,
        ?AreaId $areaId,
        array $weekdays,
        ?string $shiftTypeId,
        public int $startHour,
        public int $startMinute,
        public int $endHour,
        public int $endMinute,
        public int $minStaff,
        public ?int $idealStaff = null,
        public ?int $maxStaff = null,
        public int $minQualifiedAdults = 0,
        public bool $requireKeyHolder = false,
        public bool $isActive = true,
        ?StaffingRuleScopeMode $scopeMode = null,
    ) {
        $resolvedScope = $scopeMode ?? ($areaId !== null ? StaffingRuleScopeMode::Area : StaffingRuleScopeMode::Facility);
        if ($resolvedScope === StaffingRuleScopeMode::Area && $areaId === null) {
            throw new \InvalidArgumentException('Fuer den Geltungsbereich "Ein bestimmter Bereich" muss ein Bereich ausgewaehlt werden.');
        }

        $trimmedId = trim($id);
        if ($trimmedId === '' || strlen($trimmedId) > 36) {
            throw new \InvalidArgumentException('Regel-ID muss zwischen 1 und 36 Zeichen lang sein.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Regelname muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $normalizedWeekdays = [];
        foreach ($weekdays as $day) {
            if ($day < 1 || $day > 7) {
                throw new \InvalidArgumentException(sprintf('Wochentag muss zwischen 1 und 7 liegen, erhalten: %d.', $day));
            }
            $normalizedWeekdays[$day] = $day;
        }
        if ($normalizedWeekdays === []) {
            throw new \InvalidArgumentException('Mindestens ein Wochentag (Mo-So) muss ausgewaehlt sein.');
        }
        ksort($normalizedWeekdays);

        $trimmedShiftTypeId = $shiftTypeId !== null ? trim($shiftTypeId) : null;
        if ($trimmedShiftTypeId === '') {
            $trimmedShiftTypeId = null;
        }
        if ($trimmedShiftTypeId !== null && strlen($trimmedShiftTypeId) > 36) {
            throw new \InvalidArgumentException('Schichttyp-ID darf maximal 36 Zeichen lang sein.');
        }

        self::assertHour($startHour, 'startHour');
        self::assertMinute($startMinute, 'startMinute');
        self::assertHour($endHour, 'endHour');
        self::assertMinute($endMinute, 'endMinute');

        $startTotal = ($startHour * 60) + $startMinute;
        $endTotal = ($endHour * 60) + $endMinute;
        if ($endTotal <= $startTotal) {
            throw new \InvalidArgumentException('Endzeit einer Besetzungsregel muss nach der Startzeit liegen.');
        }

        if ($minStaff < 0) {
            throw new \InvalidArgumentException('Mindestbesetzung darf nicht negativ sein.');
        }

        if ($idealStaff !== null && $idealStaff < $minStaff) {
            throw new \InvalidArgumentException('Idealbesetzung darf nicht kleiner als die Mindestbesetzung sein.');
        }

        if ($maxStaff !== null && $maxStaff < $minStaff) {
            throw new \InvalidArgumentException('Hoechstbesetzung darf nicht kleiner als die Mindestbesetzung sein.');
        }

        if ($idealStaff !== null && $maxStaff !== null && $idealStaff > $maxStaff) {
            throw new \InvalidArgumentException('Idealbesetzung darf nicht groesser als die Hoechstbesetzung sein.');
        }

        if ($minQualifiedAdults < 0) {
            throw new \InvalidArgumentException('Mindestanzahl qualifizierter Erwachsener darf nicht negativ sein.');
        }

        $this->id = $trimmedId;
        $this->name = $trimmedName;
        $this->scopeMode = $resolvedScope;
        $this->areaId = $resolvedScope === StaffingRuleScopeMode::Area ? $areaId : null;
        $this->shiftTypeId = $trimmedShiftTypeId;
        $this->weekdays = array_values($normalizedWeekdays);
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
