<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffMemberRecord
{
    public const int MIN_WEEKLY_WORK_DAYS = 1;
    public const int MAX_WEEKLY_WORK_DAYS = 5;
    public const float MIN_WEEKLY_HOURS = 1.0;
    public const float MAX_WEEKLY_HOURS = 60.0;

    public string $displayName;
    public ?string $personnelNumber;

    /**
     * @var list<AreaId>
     */
    public array $secondaryAreaIds;

    /**
     * @param list<AreaId> $secondaryAreaIds
     */
    public function __construct(
        public StaffId $id,
        string $displayName,
        ?string $personnelNumber,
        public ?AreaId $areaId,
        public bool $isMinor,
        public int $weeklyWorkDays,
        public float $weeklyHours,
        public float $annualLeaveDays,
        public float $carryoverLeaveDays,
        public int $overtimeCarryoverMinutes,
        public float $azvDays,
        public float $regenerationDays,
        public int $sortOrder,
        public bool $isActive,
        public StaffQualification $qualification = StaffQualification::Fachkraft,
        public bool $isKeyHolder = false,
        array $secondaryAreaIds = [],
    ) {
        $trimmedName = trim($displayName);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 160) {
            throw new \InvalidArgumentException('Mitarbeitername muss zwischen 1 und 160 Zeichen lang sein.');
        }

        $trimmedPersonnelNumber = $personnelNumber !== null ? trim($personnelNumber) : null;
        if ($trimmedPersonnelNumber === '') {
            $trimmedPersonnelNumber = null;
        }
        if ($trimmedPersonnelNumber !== null && mb_strlen($trimmedPersonnelNumber) > 64) {
            throw new \InvalidArgumentException('Personalnummer darf maximal 64 Zeichen lang sein.');
        }

        if ($weeklyWorkDays < self::MIN_WEEKLY_WORK_DAYS || $weeklyWorkDays > self::MAX_WEEKLY_WORK_DAYS) {
            throw new \InvalidArgumentException(sprintf('Wochenarbeitstage muessen zwischen %d und %d liegen, erhalten: %d.', self::MIN_WEEKLY_WORK_DAYS, self::MAX_WEEKLY_WORK_DAYS, $weeklyWorkDays));
        }

        if (!is_finite($weeklyHours) || $weeklyHours < self::MIN_WEEKLY_HOURS || $weeklyHours > self::MAX_WEEKLY_HOURS) {
            throw new \InvalidArgumentException(sprintf('Wochenstunden muessen zwischen %.1f und %.1f liegen.', self::MIN_WEEKLY_HOURS, self::MAX_WEEKLY_HOURS));
        }

        self::assertFinite($annualLeaveDays, 'Jahresurlaub');
        self::assertFinite($carryoverLeaveDays, 'Resturlaub Vorjahr');
        self::assertFinite($azvDays, 'AZV-Tage');
        self::assertFinite($regenerationDays, 'Regenerationstage');

        if ($sortOrder < 0) {
            throw new \InvalidArgumentException('Sortierreihenfolge darf nicht negativ sein.');
        }

        $normalizedSecondary = [];
        $seenSecondary = [];
        foreach ($secondaryAreaIds as $secondaryAreaId) {
            if ($areaId !== null && $areaId->equals($secondaryAreaId)) {
                throw new \InvalidArgumentException('Ein zusaetzlicher Einsatzbereich darf nicht mit dem Hauptbereich identisch sein.');
            }
            $key = $secondaryAreaId->toString();
            if (isset($seenSecondary[$key])) {
                continue;
            }
            $seenSecondary[$key] = true;
            $normalizedSecondary[] = $secondaryAreaId;
        }

        $this->displayName = $trimmedName;
        $this->personnelNumber = $trimmedPersonnelNumber;
        $this->secondaryAreaIds = $normalizedSecondary;
    }

    private static function assertFinite(float $value, string $fieldLabel): void
    {
        if (!is_finite($value)) {
            throw new \InvalidArgumentException(sprintf('%s muss eine gueltige Zahl sein.', $fieldLabel));
        }
    }
}
