<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class QuotaRuleDefinition
{
    public const string SCOPE_GLOBAL_FACILITY = 'global_facility';
    public const string SCOPE_GENERAL_AREA = 'general_area';
    public const string SCOPE_AREA_SPECIFIC = 'area_specific';
    public const string SCOPE_LEGACY_COMBINED = 'legacy_combined';

    public const array ALL_SCOPES = [
        self::SCOPE_GLOBAL_FACILITY,
        self::SCOPE_GENERAL_AREA,
        self::SCOPE_AREA_SPECIFIC,
        self::SCOPE_LEGACY_COMBINED,
    ];

    public function __construct(
        public string $id,
        public string $name,
        public ?string $startDateIso,
        public ?string $endDateIso,
        public ?int $maxPerArea,
        public ?int $maxPerFacility,
        public bool $isActive = true,
        public string $scope = self::SCOPE_LEGACY_COMBINED,
        public ?string $targetAreaId = null,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('Kontingent-Regelname darf nicht leer sein.');
        }

        if (!in_array($scope, self::ALL_SCOPES, true)) {
            throw new \InvalidArgumentException('Ungueltige Kontingent-Regel-Ebene.');
        }

        $normalizedTargetArea = $targetAreaId !== null && trim($targetAreaId) !== '' ? trim($targetAreaId) : null;

        match ($scope) {
            self::SCOPE_GLOBAL_FACILITY => self::assertGlobalFacilityInvariants($maxPerArea, $maxPerFacility, $normalizedTargetArea),
            self::SCOPE_GENERAL_AREA => self::assertGeneralAreaInvariants($maxPerArea, $maxPerFacility, $normalizedTargetArea),
            self::SCOPE_AREA_SPECIFIC => self::assertAreaSpecificInvariants($maxPerArea, $maxPerFacility, $normalizedTargetArea),
            self::SCOPE_LEGACY_COMBINED => self::assertLegacyCombinedInvariants($maxPerArea, $maxPerFacility, $normalizedTargetArea),
        };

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

    public static function scopeLabel(string $scope): string
    {
        return match ($scope) {
            self::SCOPE_GLOBAL_FACILITY => 'Stufe 1: Global (Haus)',
            self::SCOPE_GENERAL_AREA => 'Stufe 2: Pro Bereich',
            self::SCOPE_AREA_SPECIFIC => 'Stufe 3: Bereichs-Ausnahme',
            default => 'Kombi (Bestandsregel)',
        };
    }

    private static function assertGlobalFacilityInvariants(?int $maxPerArea, ?int $maxPerFacility, ?string $targetAreaId): void
    {
        if ($maxPerFacility === null || $maxPerFacility < 0) {
            throw new \InvalidArgumentException('Fuer eine globale Haus-Regel muss eine nicht-negative Haus-Obergrenze angegeben werden.');
        }
        if ($maxPerArea !== null) {
            throw new \InvalidArgumentException('Eine globale Haus-Regel darf keine Bereichs-Obergrenze setzen.');
        }
        if ($targetAreaId !== null) {
            throw new \InvalidArgumentException('Eine globale Haus-Regel darf keinem einzelnen Bereich zugeordnet sein.');
        }
    }

    private static function assertGeneralAreaInvariants(?int $maxPerArea, ?int $maxPerFacility, ?string $targetAreaId): void
    {
        if ($maxPerArea === null || $maxPerArea < 0) {
            throw new \InvalidArgumentException('Fuer eine allgemeine Bereichs-Regel muss eine nicht-negative Bereichs-Obergrenze angegeben werden.');
        }
        if ($maxPerFacility !== null) {
            throw new \InvalidArgumentException('Eine allgemeine Bereichs-Regel darf keine Haus-Obergrenze setzen.');
        }
        if ($targetAreaId !== null) {
            throw new \InvalidArgumentException('Eine allgemeine Bereichs-Regel darf keinem einzelnen Bereich zugeordnet sein.');
        }
    }

    private static function assertAreaSpecificInvariants(?int $maxPerArea, ?int $maxPerFacility, ?string $targetAreaId): void
    {
        if ($maxPerArea === null || $maxPerArea < 0) {
            throw new \InvalidArgumentException('Fuer eine bereichsspezifische Ausnahme muss eine nicht-negative Bereichs-Obergrenze angegeben werden.');
        }
        if ($maxPerFacility !== null) {
            throw new \InvalidArgumentException('Eine bereichsspezifische Ausnahme darf keine Haus-Obergrenze setzen.');
        }
        if ($targetAreaId === null) {
            throw new \InvalidArgumentException('Fuer eine bereichsspezifische Ausnahme muss ein Ziel-Bereich ausgewaehlt werden.');
        }
    }

    private static function assertLegacyCombinedInvariants(?int $maxPerArea, ?int $maxPerFacility, ?string $targetAreaId): void
    {
        if ($maxPerArea === null || $maxPerFacility === null || $maxPerArea < 0 || $maxPerFacility < 0) {
            throw new \InvalidArgumentException('Kontingent-Obergrenzen duerfen nicht negativ sein.');
        }
        if ($targetAreaId !== null) {
            throw new \InvalidArgumentException('Eine kombinierte Bestandsregel darf keinem einzelnen Bereich zugeordnet sein.');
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
