<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class FairnessPolicyRecord
{
    public string $earlyShiftTypeCode;
    public string $lateShiftTypeCode;
    public string $lateGapShiftTypeCode;

    public function __construct(
        public int $defaultTargetLateShiftsPerWeek = 1,
        public int $defaultMaxLateShiftsPerWeek = 2,
        public int $maxFridayLateShiftsPerRollingWeeks = 1,
        public int $fridayLateShiftRollingWindowWeeks = 4,
        string $earlyShiftTypeCode = 'fruehdienst',
        string $lateShiftTypeCode = 'spaetdienst',
        string $lateGapShiftTypeCode = 'spaetschicht',
        public bool $enforceMinRestPeriod = true,
        public bool $enforceMaxDailyWorkTime = true,
    ) {
        if ($this->defaultTargetLateShiftsPerWeek < 0 || $this->defaultTargetLateShiftsPerWeek > 5) {
            throw new \InvalidArgumentException('Standard-Zielwert fuer Spaetdienste pro Woche muss zwischen 0 und 5 liegen.');
        }

        if ($this->defaultMaxLateShiftsPerWeek < 0 || $this->defaultMaxLateShiftsPerWeek > 5) {
            throw new \InvalidArgumentException('Standard-Maximum fuer Spaetdienste pro Woche muss zwischen 0 und 5 liegen.');
        }

        if ($this->defaultTargetLateShiftsPerWeek > $this->defaultMaxLateShiftsPerWeek) {
            throw new \InvalidArgumentException('Standard-Zielwert fuer Spaetdienste darf das Maximum nicht ueberschreiten.');
        }

        if ($this->maxFridayLateShiftsPerRollingWeeks < 0 || $this->maxFridayLateShiftsPerRollingWeeks > 12) {
            throw new \InvalidArgumentException('Max. Freitags-Spaetdienste im Zeitfenster muessen zwischen 0 und 12 liegen.');
        }

        if ($this->fridayLateShiftRollingWindowWeeks < 1 || $this->fridayLateShiftRollingWindowWeeks > 12) {
            throw new \InvalidArgumentException('Rollierendes Freitags-Zeitfenster muss zwischen 1 und 12 Wochen liegen.');
        }

        $this->earlyShiftTypeCode = trim($earlyShiftTypeCode);
        $this->lateShiftTypeCode = trim($lateShiftTypeCode);
        $this->lateGapShiftTypeCode = trim($lateGapShiftTypeCode);
    }

    public static function default(): self
    {
        return new self();
    }
}
