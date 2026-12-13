<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class QuotaRuleDefinition
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $startDateIso,
        public ?string $endDateIso,
        public int $maxPerArea,
        public int $maxPerFacility,
        public bool $isActive = true,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('Kontingent-Regelname darf nicht leer sein.');
        }

        if ($maxPerArea < 0 || $maxPerFacility < 0) {
            throw new \InvalidArgumentException('Kontingent-Obergrenzen duerfen nicht negativ sein.');
        }

        if (($startDateIso === null) !== ($endDateIso === null)) {
            throw new \InvalidArgumentException('Fuer eine Zeitraum-Regel muessen sowohl Start- als auch Enddatum angegeben werden.');
        }

        if ($startDateIso !== null && $endDateIso !== null) {
            $start = WorkdayRangeExpander::parseIsoDate($startDateIso, 'Regel-Startdatum');
            $end = WorkdayRangeExpander::parseIsoDate($endDateIso, 'Regel-Enddatum');
            if ($end < $start) {
                throw new \InvalidArgumentException('Das Regel-Enddatum darf nicht vor dem Regel-Startdatum liegen.');
            }
        }
    }

    public function isDefaultRule(): bool
    {
        return $this->startDateIso === null && $this->endDateIso === null;
    }

    public function appliesToDate(string $dateIso): bool
    {
        if (!$this->isActive) {
            return false;
        }

        if ($this->isDefaultRule()) {
            return true;
        }

        return $dateIso >= $this->startDateIso && $dateIso <= $this->endDateIso;
    }
}
