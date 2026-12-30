<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffMemberRecord
{
    public const int MIN_WEEKLY_WORK_DAYS = 1;
    public const int MAX_WEEKLY_WORK_DAYS = 5;
    public const float MIN_WEEKLY_HOURS = 1.0;
    public const float MAX_WEEKLY_HOURS = 60.0;

    public string $displayName;
    public ?string $personnelNumber;
    public ?string $shortName;
    public ?string $birthDate;
    public ?string $educationSpecialization;
    public ?string $entryDate;
    public ?string $exitDate;
    public ?string $contractEndDate;
    public ?string $probationEndDate;

    /**
     * @var list<AreaId>
     */
    public array $secondaryAreaIds;

    /**
     * @var list<ContractPhaseRecord>
     */
    public array $contractPhases;

    /**
     * @var list<KitaRoleAssignmentRecord>
     */
    public array $kitaRoles;

    /**
     * @var list<InactivePeriodRecord>
     */
    public array $inactivePeriods;

    /**
     * @var list<StaffQualificationAssignmentRecord>
     */
    public array $qualifications;

    /**
     * @var array<int, float>
     */
    public array $defaultFixedWeekdayHours;

    /**
     * @var list<float>
     */
    public array $defaultFlexibleDailyHourPool;

    /**
     * @var list<ShiftTimeTemplateRecord>
     */
    public array $shiftTimeTemplates;

    /**
     * @param list<AreaId>                             $secondaryAreaIds
     * @param list<ContractPhaseRecord>                $contractPhases
     * @param list<KitaRoleAssignmentRecord>           $kitaRoles
     * @param list<InactivePeriodRecord>               $inactivePeriods
     * @param list<StaffQualificationAssignmentRecord> $qualifications
     * @param array<int, float>                        $defaultFixedWeekdayHours
     * @param list<ShiftTimeTemplateRecord>            $shiftTimeTemplates
     * @param list<float>                              $defaultFlexibleDailyHourPool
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
        ?string $shortName = null,
        ?string $birthDate = null,
        public ?EducationStatus $educationStatus = null,
        ?string $educationSpecialization = null,
        public ?bool $countsAsQualifiedSpecialist = null,
        ?string $entryDate = null,
        ?string $exitDate = null,
        ?string $contractEndDate = null,
        ?string $probationEndDate = null,
        public float $additionalLeaveDays = 0.0,
        array $contractPhases = [],
        public ?NonFacilityDayRuleRecord $nonFacilityDayRule = null,
        array $kitaRoles = [],
        array $inactivePeriods = [],
        array $qualifications = [],
        public FlextimeConfig $flextimeConfig = new FlextimeConfig(),
        public bool $remoteWorkAllowed = false,
        public DailyDistributionMode $defaultDistributionMode = DailyDistributionMode::Even,
        array $defaultFixedWeekdayHours = [],
        array $shiftTimeTemplates = [],
        public bool $isScheduledInRoster = true,
        array $defaultFlexibleDailyHourPool = [],
    ) {
        $trimmedName = trim($displayName);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 160) {
            throw new \InvalidArgumentException('Mitarbeitername muss zwischen 1 und 160 Zeichen lang sein.');
        }

        $trimmedPersonnelNumber = self::normalizeOptionalString($personnelNumber, 64, 'Personalnummer');
        $trimmedShortName = self::normalizeOptionalString($shortName, 32, 'Kuerzel / Rufname');
        $trimmedSpecialization = self::normalizeOptionalString($educationSpecialization, 80, 'Fachrichtung');

        $normalizedBirthDate = self::normalizeOptionalIsoDate($birthDate, 'Geburtsdatum');
        $normalizedEntryDate = self::normalizeOptionalIsoDate($entryDate, 'Eintrittsdatum');
        $normalizedExitDate = self::normalizeOptionalIsoDate($exitDate, 'Austrittsdatum');
        $normalizedContractEnd = self::normalizeOptionalIsoDate($contractEndDate, 'Vertragsende / Befristung');
        $normalizedProbationEnd = self::normalizeOptionalIsoDate($probationEndDate, 'Ende der Probezeit');

        if ($normalizedEntryDate !== null && $normalizedExitDate !== null && $normalizedEntryDate > $normalizedExitDate) {
            throw new \InvalidArgumentException(sprintf('Eintrittsdatum (%s) darf nicht nach dem Austrittsdatum (%s) liegen.', $normalizedEntryDate, $normalizedExitDate));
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
        self::assertFinite($additionalLeaveDays, 'Zusatzurlaub');
        if ($additionalLeaveDays < 0.0) {
            throw new \InvalidArgumentException('Zusatzurlaub darf nicht negativ sein.');
        }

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

        $sortedPhases = $contractPhases;
        usort($sortedPhases, static fn (ContractPhaseRecord $a, ContractPhaseRecord $b): int => $a->validFrom <=> $b->validFrom);
        $phaseCount = count($sortedPhases);
        for ($i = 1; $i < $phaseCount; ++$i) {
            if ($sortedPhases[$i]->validFrom <= $sortedPhases[$i - 1]->validTo) {
                throw new \InvalidArgumentException(sprintf('Vertragsphasen duerfen sich nicht ueberschneiden (%s bis %s und %s bis %s).', $sortedPhases[$i - 1]->validFrom, $sortedPhases[$i - 1]->validTo, $sortedPhases[$i]->validFrom, $sortedPhases[$i]->validTo));
            }
        }

        $dedupedRoles = [];
        $seenRoles = [];
        foreach ($kitaRoles as $roleAssignment) {
            $roleKey = $roleAssignment->roleCode;
            if (isset($seenRoles[$roleKey])) {
                continue;
            }
            $seenRoles[$roleKey] = true;
            $dedupedRoles[] = $roleAssignment;
        }

        $dedupedQualifications = [];
        $seenQualifications = [];
        foreach ($qualifications as $qualificationAssignment) {
            $qualKey = $qualificationAssignment->code.'|'.mb_strtolower($qualificationAssignment->specialization ?? '');
            if (isset($seenQualifications[$qualKey])) {
                continue;
            }
            $seenQualifications[$qualKey] = true;
            $dedupedQualifications[] = $qualificationAssignment;
        }

        $sortedInactive = $inactivePeriods;
        usort($sortedInactive, static fn (InactivePeriodRecord $a, InactivePeriodRecord $b): int => $a->fromDate <=> $b->fromDate);

        $maxContractWorkDays = $weeklyWorkDays;
        foreach ($sortedPhases as $phase) {
            if ($phase->weeklyWorkDays > $maxContractWorkDays) {
                $maxContractWorkDays = $phase->weeklyWorkDays;
            }
        }
        $flextimeConfig->assertFitsWeeklyWorkDays($maxContractWorkDays);

        $normalizedDefaultFixed = [];
        foreach ($defaultFixedWeekdayHours as $day => $hours) {
            if ($day < 1 || $day > 7) {
                throw new \InvalidArgumentException(sprintf('Ungueltiger Wochentag %d im Standard-Tagessoll (erlaubt: 1-7).', $day));
            }
            if (!is_finite($hours) || $hours < 0.0 || $hours > 12.0) {
                throw new \InvalidArgumentException('Tagesstunden im Standard-Tagessoll muessen zwischen 0,0 und 12,0 liegen.');
            }
            $normalizedDefaultFixed[$day] = round($hours, 2);
        }
        ksort($normalizedDefaultFixed);

        $normalizedDefaultPool = [];
        foreach ($defaultFlexibleDailyHourPool as $hours) {
            if (!is_finite($hours) || $hours <= 0.0 || $hours > 12.0) {
                throw new \InvalidArgumentException('Tagesstunden-Pakete im Standard-Kontingent muessen groesser 0 und maximal 12,0 sein.');
            }
            $normalizedDefaultPool[] = round($hours, 2);
        }

        if ($defaultDistributionMode === DailyDistributionMode::CustomFixed) {
            if ($normalizedDefaultFixed === []) {
                throw new \InvalidArgumentException('Fuer ein individuelles Tagessoll muessen Wochentagsstunden angegeben werden.');
            }
            $fixedSum = array_sum($normalizedDefaultFixed);
            if (abs($fixedSum - $weeklyHours) > ContractPhaseRecord::DISTRIBUTION_SUM_TOLERANCE) {
                throw new \InvalidArgumentException(sprintf('Summe des individuellen Tagessolls (%.2f h) muss den Wochenstunden (%.2f h) entsprechen.', $fixedSum, $weeklyHours));
            }
        }

        if ($defaultDistributionMode === DailyDistributionMode::CustomFlexiblePool) {
            if ($normalizedDefaultPool === [] || count($normalizedDefaultPool) > 5) {
                throw new \InvalidArgumentException('Das flexible Tagesstunden-Kontingent muss zwischen 1 und 5 Werte enthalten.');
            }
            $poolSum = array_sum($normalizedDefaultPool);
            $poolDiff = round($poolSum - $weeklyHours, 2);
            if (
                $poolDiff < -ContractPhaseRecord::FLEXIBLE_POOL_MAX_UNDERAGE
                || $poolDiff > ContractPhaseRecord::FLEXIBLE_POOL_MAX_OVERAGE
            ) {
                throw new \InvalidArgumentException(sprintf('Summe der Tagesstunden-Pakete (%.2f h) weicht zu stark von den Wochenstunden (%.2f h) ab (erlaubt: -%.2f h bis +%.2f h).', $poolSum, $weeklyHours, ContractPhaseRecord::FLEXIBLE_POOL_MAX_UNDERAGE, ContractPhaseRecord::FLEXIBLE_POOL_MAX_OVERAGE));
            }
        }

        $this->displayName = $trimmedName;
        $this->personnelNumber = $trimmedPersonnelNumber;
        $this->shortName = $trimmedShortName;
        $this->birthDate = $normalizedBirthDate;
        $this->educationSpecialization = $trimmedSpecialization;
        $this->entryDate = $normalizedEntryDate;
        $this->exitDate = $normalizedExitDate;
        $this->contractEndDate = $normalizedContractEnd;
        $this->probationEndDate = $normalizedProbationEnd;
        $this->secondaryAreaIds = $normalizedSecondary;
        $this->contractPhases = $sortedPhases;
        $this->kitaRoles = $dedupedRoles;
        $this->inactivePeriods = $sortedInactive;
        $this->qualifications = $dedupedQualifications;
        $this->defaultFixedWeekdayHours = $normalizedDefaultFixed;
        $this->defaultFlexibleDailyHourPool = $normalizedDefaultPool;
        $this->shiftTimeTemplates = ShiftTimeTemplateRecord::normalizeList($shiftTimeTemplates);
    }

    public function effectiveEducationStatus(): EducationStatus
    {
        if ($this->educationStatus !== null) {
            return $this->educationStatus;
        }

        foreach ($this->qualifications as $assignment) {
            $matched = EducationStatus::tryFrom($assignment->code);
            if ($matched !== null) {
                return $matched;
            }
        }

        return EducationStatus::fromLegacyQualification($this->qualification);
    }

    /**
     * @return list<StaffQualificationAssignmentRecord>
     */
    public function effectiveQualifications(): array
    {
        if ($this->qualifications !== []) {
            return $this->qualifications;
        }

        $status = $this->effectiveEducationStatus();

        return [
            StaffQualificationAssignmentRecord::fromEducationStatus(
                status: $status,
                specialization: $this->educationSpecialization,
                countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist ?? $status->defaultCountsAsQualifiedSpecialist(),
            ),
        ];
    }

    public function effectiveCountsAsQualifiedSpecialist(): bool
    {
        if ($this->countsAsQualifiedSpecialist !== null) {
            return $this->countsAsQualifiedSpecialist;
        }

        if ($this->qualifications !== []) {
            foreach ($this->qualifications as $assignment) {
                if ($assignment->countsAsQualifiedSpecialist) {
                    return true;
                }
            }

            return false;
        }

        if ($this->educationStatus !== null) {
            return $this->educationStatus->defaultCountsAsQualifiedSpecialist();
        }

        return $this->qualification->isQualifiedAdult(false);
    }

    public function compactDisplayName(): string
    {
        return $this->shortName ?? $this->displayName;
    }

    public function publicScheduleName(): string
    {
        if ($this->shortName !== null && trim($this->shortName) !== '') {
            return trim($this->shortName);
        }

        return $this->displayName;
    }

    public function totalAnnualLeaveEntitlement(): float
    {
        return round($this->annualLeaveDays + $this->additionalLeaveDays, 2);
    }

    public function withSortOrder(int $sortOrder): self
    {
        return new self(
            id: $this->id,
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $this->carryoverLeaveDays,
            overtimeCarryoverMinutes: $this->overtimeCarryoverMinutes,
            azvDays: $this->azvDays,
            regenerationDays: $this->regenerationDays,
            sortOrder: $sortOrder,
            isActive: $this->isActive,
            qualification: $this->qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $this->secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $this->birthDate,
            educationStatus: $this->educationStatus,
            educationSpecialization: $this->educationSpecialization,
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $this->entryDate,
            exitDate: $this->exitDate,
            contractEndDate: $this->contractEndDate,
            probationEndDate: $this->probationEndDate,
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $this->contractPhases,
            nonFacilityDayRule: $this->nonFacilityDayRule,
            kitaRoles: $this->kitaRoles,
            inactivePeriods: $this->inactivePeriods,
            qualifications: $this->qualifications,
            flextimeConfig: $this->flextimeConfig,
            remoteWorkAllowed: $this->remoteWorkAllowed,
            defaultDistributionMode: $this->defaultDistributionMode,
            defaultFixedWeekdayHours: $this->defaultFixedWeekdayHours,
            shiftTimeTemplates: $this->shiftTimeTemplates,
            isScheduledInRoster: $this->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $this->defaultFlexibleDailyHourPool,
        );
    }

    public function hasDeactivationPeriod(): bool
    {
        foreach ($this->inactivePeriods as $period) {
            if ($period->type === InactivePeriodType::Deaktiviert) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<InactivePeriodRecord> $inactivePeriods
     */
    public function withActiveAndInactivePeriods(bool $isActive, array $inactivePeriods): self
    {
        return new self(
            id: $this->id,
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $this->carryoverLeaveDays,
            overtimeCarryoverMinutes: $this->overtimeCarryoverMinutes,
            azvDays: $this->azvDays,
            regenerationDays: $this->regenerationDays,
            sortOrder: $this->sortOrder,
            isActive: $isActive,
            qualification: $this->qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $this->secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $this->birthDate,
            educationStatus: $this->educationStatus,
            educationSpecialization: $this->educationSpecialization,
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $this->entryDate,
            exitDate: $this->exitDate,
            contractEndDate: $this->contractEndDate,
            probationEndDate: $this->probationEndDate,
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $this->contractPhases,
            nonFacilityDayRule: $this->nonFacilityDayRule,
            kitaRoles: $this->kitaRoles,
            inactivePeriods: $inactivePeriods,
            qualifications: $this->qualifications,
            flextimeConfig: $this->flextimeConfig,
            remoteWorkAllowed: $this->remoteWorkAllowed,
            defaultDistributionMode: $this->defaultDistributionMode,
            defaultFixedWeekdayHours: $this->defaultFixedWeekdayHours,
            shiftTimeTemplates: $this->shiftTimeTemplates,
            isScheduledInRoster: $this->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $this->defaultFlexibleDailyHourPool,
        );
    }

    public function withActive(bool $isActive): self
    {
        return new self(
            id: $this->id,
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $this->carryoverLeaveDays,
            overtimeCarryoverMinutes: $this->overtimeCarryoverMinutes,
            azvDays: $this->azvDays,
            regenerationDays: $this->regenerationDays,
            sortOrder: $this->sortOrder,
            isActive: $isActive,
            qualification: $this->qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $this->secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $this->birthDate,
            educationStatus: $this->educationStatus,
            educationSpecialization: $this->educationSpecialization,
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $this->entryDate,
            exitDate: $this->exitDate,
            contractEndDate: $this->contractEndDate,
            probationEndDate: $this->probationEndDate,
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $this->contractPhases,
            nonFacilityDayRule: $this->nonFacilityDayRule,
            kitaRoles: $this->kitaRoles,
            inactivePeriods: $this->inactivePeriods,
            qualifications: $this->qualifications,
            flextimeConfig: $this->flextimeConfig,
            remoteWorkAllowed: $this->remoteWorkAllowed,
            defaultDistributionMode: $this->defaultDistributionMode,
            defaultFixedWeekdayHours: $this->defaultFixedWeekdayHours,
            shiftTimeTemplates: $this->shiftTimeTemplates,
            isScheduledInRoster: $this->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $this->defaultFlexibleDailyHourPool,
        );
    }

    public function withRemoteWorkAllowed(bool $remoteWorkAllowed): self
    {
        return new self(
            id: $this->id,
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $this->carryoverLeaveDays,
            overtimeCarryoverMinutes: $this->overtimeCarryoverMinutes,
            azvDays: $this->azvDays,
            regenerationDays: $this->regenerationDays,
            sortOrder: $this->sortOrder,
            isActive: $this->isActive,
            qualification: $this->qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $this->secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $this->birthDate,
            educationStatus: $this->educationStatus,
            educationSpecialization: $this->educationSpecialization,
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $this->entryDate,
            exitDate: $this->exitDate,
            contractEndDate: $this->contractEndDate,
            probationEndDate: $this->probationEndDate,
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $this->contractPhases,
            nonFacilityDayRule: $this->nonFacilityDayRule,
            kitaRoles: $this->kitaRoles,
            inactivePeriods: $this->inactivePeriods,
            qualifications: $this->qualifications,
            flextimeConfig: $this->flextimeConfig,
            remoteWorkAllowed: $remoteWorkAllowed,
            defaultDistributionMode: $this->defaultDistributionMode,
            defaultFixedWeekdayHours: $this->defaultFixedWeekdayHours,
            shiftTimeTemplates: $this->shiftTimeTemplates,
            isScheduledInRoster: $this->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $this->defaultFlexibleDailyHourPool,
        );
    }

    public function withExitDate(?string $exitDate): self
    {
        return $this->withEmploymentDates($this->entryDate, $exitDate);
    }

    public function withEmploymentDates(?string $entryDate, ?string $exitDate): self
    {
        return new self(
            id: $this->id,
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $this->carryoverLeaveDays,
            overtimeCarryoverMinutes: $this->overtimeCarryoverMinutes,
            azvDays: $this->azvDays,
            regenerationDays: $this->regenerationDays,
            sortOrder: $this->sortOrder,
            isActive: $this->isActive,
            qualification: $this->qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $this->secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $this->birthDate,
            educationStatus: $this->educationStatus,
            educationSpecialization: $this->educationSpecialization,
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $entryDate,
            exitDate: $exitDate,
            contractEndDate: $this->contractEndDate,
            probationEndDate: $this->probationEndDate,
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $this->contractPhases,
            nonFacilityDayRule: $this->nonFacilityDayRule,
            kitaRoles: $this->kitaRoles,
            inactivePeriods: $this->inactivePeriods,
            qualifications: $this->qualifications,
            flextimeConfig: $this->flextimeConfig,
            remoteWorkAllowed: $this->remoteWorkAllowed,
            defaultDistributionMode: $this->defaultDistributionMode,
            defaultFixedWeekdayHours: $this->defaultFixedWeekdayHours,
            shiftTimeTemplates: $this->shiftTimeTemplates,
            isScheduledInRoster: $this->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $this->defaultFlexibleDailyHourPool,
        );
    }

    public function withOpeningBalances(
        float $carryoverLeaveDays,
        int $overtimeCarryoverMinutes,
        float $azvDays,
        float $regenerationDays,
        ?int $sortOrder = null,
    ): self {
        return new self(
            id: $this->id,
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $carryoverLeaveDays,
            overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
            azvDays: $azvDays,
            regenerationDays: $regenerationDays,
            sortOrder: $sortOrder ?? $this->sortOrder,
            isActive: $this->isActive,
            qualification: $this->qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $this->secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $this->birthDate,
            educationStatus: $this->educationStatus,
            educationSpecialization: $this->educationSpecialization,
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $this->entryDate,
            exitDate: $this->exitDate,
            contractEndDate: $this->contractEndDate,
            probationEndDate: $this->probationEndDate,
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $this->contractPhases,
            nonFacilityDayRule: $this->nonFacilityDayRule,
            kitaRoles: $this->kitaRoles,
            inactivePeriods: $this->inactivePeriods,
            qualifications: $this->qualifications,
            flextimeConfig: $this->flextimeConfig,
            remoteWorkAllowed: $this->remoteWorkAllowed,
            defaultDistributionMode: $this->defaultDistributionMode,
            defaultFixedWeekdayHours: $this->defaultFixedWeekdayHours,
            shiftTimeTemplates: $this->shiftTimeTemplates,
            isScheduledInRoster: $this->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $this->defaultFlexibleDailyHourPool,
        );
    }

    /**
     * @param list<ShiftTimeTemplateRecord> $shiftTimeTemplates
     */
    public function withShiftTimeTemplates(array $shiftTimeTemplates): self
    {
        return new self(
            id: $this->id,
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $this->carryoverLeaveDays,
            overtimeCarryoverMinutes: $this->overtimeCarryoverMinutes,
            azvDays: $this->azvDays,
            regenerationDays: $this->regenerationDays,
            sortOrder: $this->sortOrder,
            isActive: $this->isActive,
            qualification: $this->qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $this->secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $this->birthDate,
            educationStatus: $this->educationStatus,
            educationSpecialization: $this->educationSpecialization,
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $this->entryDate,
            exitDate: $this->exitDate,
            contractEndDate: $this->contractEndDate,
            probationEndDate: $this->probationEndDate,
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $this->contractPhases,
            nonFacilityDayRule: $this->nonFacilityDayRule,
            kitaRoles: $this->kitaRoles,
            inactivePeriods: $this->inactivePeriods,
            qualifications: $this->qualifications,
            flextimeConfig: $this->flextimeConfig,
            remoteWorkAllowed: $this->remoteWorkAllowed,
            defaultDistributionMode: $this->defaultDistributionMode,
            defaultFixedWeekdayHours: $this->defaultFixedWeekdayHours,
            shiftTimeTemplates: $shiftTimeTemplates,
            isScheduledInRoster: $this->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $this->defaultFlexibleDailyHourPool,
        );
    }

    private static function assertFinite(float $value, string $fieldLabel): void
    {
        if (!is_finite($value)) {
            throw new \InvalidArgumentException(sprintf('%s muss eine gueltige Zahl sein.', $fieldLabel));
        }
    }

    private static function normalizeOptionalString(?string $value, int $maxLength, string $label): ?string
    {
        $trimmed = $value !== null ? trim($value) : null;
        if ($trimmed === '') {
            return null;
        }
        if ($trimmed !== null && mb_strlen($trimmed) > $maxLength) {
            throw new \InvalidArgumentException(sprintf('%s darf maximal %d Zeichen lang sein.', $label, $maxLength));
        }

        return $trimmed;
    }

    private static function normalizeOptionalIsoDate(?string $value, string $label): ?string
    {
        $trimmed = $value !== null ? trim($value) : null;
        if ($trimmed === '') {
            return null;
        }
        if ($trimmed === null) {
            return null;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            throw new \InvalidArgumentException(sprintf('%s muss im Format JJJJ-MM-TT angegeben werden.', $label));
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new \InvalidArgumentException(sprintf('%s "%s" ist kein gueltiges Kalenderdatum.', $label, $trimmed));
        }

        return $trimmed;
    }
}
