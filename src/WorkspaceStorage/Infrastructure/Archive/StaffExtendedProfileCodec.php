<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Archive;

use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualificationAssignmentRecord;
use App\SharedKernel\Domain\FlextimeConfig;

final readonly class StaffExtendedProfileCodec
{
    /**
     * @return array<string, mixed>
     */
    public static function encodeExtendedProfile(StaffMemberRecord $staff): array
    {
        return [
            'education_status' => $staff->educationStatus?->value,
            'education_specialization' => $staff->educationSpecialization,
            'contract_end_date' => $staff->contractEndDate,
            'probation_end_date' => $staff->probationEndDate,
            'contract_phases' => array_map(
                static fn (ContractPhaseRecord $phase): array => [
                    'valid_from' => $phase->validFrom,
                    'valid_to' => $phase->validTo,
                    'weekly_hours' => $phase->weeklyHours,
                    'weekly_work_days' => $phase->weeklyWorkDays,
                    'distribution_mode' => $phase->distributionMode->value,
                    'fixed_weekday_hours' => $phase->fixedWeekdayHours,
                    'flexible_daily_hour_pool' => $phase->flexibleDailyHourPool,
                ],
                $staff->contractPhases,
            ),
            'non_facility_day_rule' => $staff->nonFacilityDayRule !== null ? [
                'mode' => $staff->nonFacilityDayRule->mode->value,
                'kind' => $staff->nonFacilityDayRule->kind->value,
                'label' => $staff->nonFacilityDayRule->label,
                'external_work_hours' => $staff->nonFacilityDayRule->externalWorkHours,
                'fixed_weekdays' => $staff->nonFacilityDayRule->fixedWeekdays,
                'candidate_weekdays' => $staff->nonFacilityDayRule->candidateWeekdays,
                'days_per_week' => $staff->nonFacilityDayRule->daysPerWeek,
            ] : null,
            'kita_roles' => array_map(
                static fn (KitaRoleAssignmentRecord $role): array => [
                    'role' => $role->roleCode,
                    'label' => $role->roleLabel,
                    'valid_until' => $role->validUntil,
                ],
                $staff->kitaRoles,
            ),
            'qualifications' => array_map(
                static fn (StaffQualificationAssignmentRecord $qualification): array => [
                    'code' => $qualification->code,
                    'label' => $qualification->label,
                    'specialization' => $qualification->specialization,
                    'counts_as_qualified_specialist' => $qualification->countsAsQualifiedSpecialist,
                ],
                $staff->qualifications,
            ),
            'inactive_periods' => array_map(
                static fn (InactivePeriodRecord $period): array => [
                    'type' => $period->type->value,
                    'from_date' => $period->fromDate,
                    'to_date' => $period->toDate,
                    'note' => $period->note,
                ],
                $staff->inactivePeriods,
            ),
            'flextime' => !$staff->flextimeConfig->isFixedSchedule()
                ? $staff->flextimeConfig->toArray()
                : null,
            'remote_work_allowed' => $staff->remoteWorkAllowed,
            'default_distribution_mode' => $staff->defaultDistributionMode->value,
            'default_fixed_weekday_hours' => $staff->defaultFixedWeekdayHours,
            'default_flexible_daily_hour_pool' => $staff->defaultFlexibleDailyHourPool,
            'shift_time_templates' => array_map(
                static fn (ShiftTimeTemplateRecord $template): array => $template->toArray(),
                $staff->shiftTimeTemplates,
            ),
            'is_scheduled_in_roster' => $staff->isScheduledInRoster,
        ];
    }

    public static function hasExtendedProfileData(StaffMemberRecord $staff): bool
    {
        return $staff->educationStatus !== null
            || $staff->educationSpecialization !== null
            || $staff->contractEndDate !== null
            || $staff->probationEndDate !== null
            || $staff->contractPhases !== []
            || $staff->nonFacilityDayRule !== null
            || $staff->kitaRoles !== []
            || $staff->inactivePeriods !== []
            || $staff->qualifications !== []
            || !$staff->flextimeConfig->isFixedSchedule()
            || $staff->remoteWorkAllowed
            || $staff->defaultDistributionMode !== DailyDistributionMode::Even
            || $staff->defaultFixedWeekdayHours !== []
            || $staff->defaultFlexibleDailyHourPool !== []
            || $staff->shiftTimeTemplates !== []
            || !$staff->isScheduledInRoster;
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return array{
     *     educationStatus: ?EducationStatus,
     *     educationSpecialization: ?string,
     *     contractEndDate: ?string,
     *     probationEndDate: ?string,
     *     contractPhases: list<ContractPhaseRecord>,
     *     nonFacilityDayRule: ?NonFacilityDayRuleRecord,
     *     kitaRoles: list<KitaRoleAssignmentRecord>,
     *     inactivePeriods: list<InactivePeriodRecord>,
     *     qualifications: list<StaffQualificationAssignmentRecord>,
     *     flextimeConfig: FlextimeConfig,
     *     remoteWorkAllowed: bool,
     *     defaultDistributionMode: DailyDistributionMode,
     *     defaultFixedWeekdayHours: array<int, float>,
     *     defaultFlexibleDailyHourPool: list<float>,
     *     shiftTimeTemplates: list<ShiftTimeTemplateRecord>,
     *     isScheduledInRoster: bool,
     * }
     */
    public static function decodeExtendedProfile(array $raw): array
    {
        $educationStatus = null;
        if (array_key_exists('education_status', $raw) && $raw['education_status'] !== null) {
            if (!is_string($raw['education_status'])) {
                throw new InvalidWorkspaceArchiveException('Feld "education_status" muss Text oder null sein.');
            }
            $educationStatus = EducationStatus::tryFrom($raw['education_status']);
            if ($educationStatus === null) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Bildungsstand "%s".', $raw['education_status']));
            }
        }

        $educationSpecialization = self::optionalString($raw, 'education_specialization');
        $contractEndDate = self::optionalString($raw, 'contract_end_date');
        $probationEndDate = self::optionalString($raw, 'probation_end_date');

        $contractPhases = [];
        if (array_key_exists('contract_phases', $raw) && $raw['contract_phases'] !== null) {
            if (!is_array($raw['contract_phases'])) {
                throw new InvalidWorkspaceArchiveException('Feld "contract_phases" muss eine Liste sein.');
            }
            foreach ($raw['contract_phases'] as $index => $phaseRaw) {
                if (!is_array($phaseRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Vertragsphase #%d ist ungueltig.', $index));
                }
                $modeRaw = self::optionalString($phaseRaw, 'distribution_mode') ?? DailyDistributionMode::Even->value;
                $distributionMode = DailyDistributionMode::tryFrom($modeRaw);
                if ($distributionMode === null) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Verteilungsmodus "%s".', $modeRaw));
                }

                $fixedHours = [];
                if (array_key_exists('fixed_weekday_hours', $phaseRaw) && is_array($phaseRaw['fixed_weekday_hours'])) {
                    foreach ($phaseRaw['fixed_weekday_hours'] as $dayKey => $hoursVal) {
                        if ((!is_int($dayKey) && !ctype_digit($dayKey)) || (!is_int($hoursVal) && !is_float($hoursVal))) {
                            throw new InvalidWorkspaceArchiveException('Ungueltiger Eintrag in "fixed_weekday_hours".');
                        }
                        $fixedHours[(int) $dayKey] = (float) $hoursVal;
                    }
                }

                $pool = [];
                if (array_key_exists('flexible_daily_hour_pool', $phaseRaw) && is_array($phaseRaw['flexible_daily_hour_pool'])) {
                    foreach ($phaseRaw['flexible_daily_hour_pool'] as $hoursVal) {
                        if (!is_int($hoursVal) && !is_float($hoursVal)) {
                            throw new InvalidWorkspaceArchiveException('Ungueltiger Eintrag in "flexible_daily_hour_pool".');
                        }
                        $pool[] = (float) $hoursVal;
                    }
                }

                $contractPhases[] = new ContractPhaseRecord(
                    validFrom: self::requireString($phaseRaw, 'valid_from'),
                    validTo: self::requireString($phaseRaw, 'valid_to'),
                    weeklyHours: self::requireFloat($phaseRaw, 'weekly_hours'),
                    weeklyWorkDays: self::requireInt($phaseRaw, 'weekly_work_days'),
                    distributionMode: $distributionMode,
                    fixedWeekdayHours: $fixedHours,
                    flexibleDailyHourPool: $pool,
                );
            }
        }

        $nonFacilityDayRule = null;
        if (array_key_exists('non_facility_day_rule', $raw) && $raw['non_facility_day_rule'] !== null) {
            if (!is_array($raw['non_facility_day_rule'])) {
                throw new InvalidWorkspaceArchiveException('Feld "non_facility_day_rule" muss ein Objekt oder null sein.');
            }
            $ruleRaw = $raw['non_facility_day_rule'];
            $modeRaw = self::requireString($ruleRaw, 'mode');
            $mode = NonFacilityDayMode::tryFrom($modeRaw);
            if ($mode === null) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Nicht-Einrichtungstag-Modus "%s".', $modeRaw));
            }
            $kindRaw = self::requireString($ruleRaw, 'kind');
            $kind = NonFacilityDayKind::tryFrom($kindRaw);
            if ($kind === null) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltige Nicht-Einrichtungstag-Art "%s".', $kindRaw));
            }

            $nonFacilityDayRule = new NonFacilityDayRuleRecord(
                mode: $mode,
                kind: $kind,
                label: self::optionalString($ruleRaw, 'label') ?? 'Frei',
                externalWorkHours: self::optionalFloat($ruleRaw, 'external_work_hours'),
                fixedWeekdays: self::optionalIntList($ruleRaw, 'fixed_weekdays'),
                candidateWeekdays: self::optionalIntList($ruleRaw, 'candidate_weekdays'),
                daysPerWeek: self::optionalInt($ruleRaw, 'days_per_week') ?? 1,
            );
        }

        $kitaRoles = [];
        if (array_key_exists('kita_roles', $raw) && $raw['kita_roles'] !== null) {
            if (!is_array($raw['kita_roles'])) {
                throw new InvalidWorkspaceArchiveException('Feld "kita_roles" muss eine Liste sein.');
            }
            foreach ($raw['kita_roles'] as $index => $roleRaw) {
                if (!is_array($roleRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Kita-Zusatzfunktion #%d ist ungueltig.', $index));
                }
                $roleCode = self::requireString($roleRaw, 'role');
                $roleLabel = self::optionalString($roleRaw, 'label');
                $roleEnum = KitaAdditionalRole::tryFrom($roleCode);
                if ($roleEnum !== null) {
                    $kitaRoles[] = new KitaRoleAssignmentRecord(
                        role: $roleEnum,
                        validUntil: self::optionalString($roleRaw, 'valid_until'),
                        roleLabel: $roleLabel,
                    );
                } else {
                    if ($roleLabel === null || trim($roleLabel) === '') {
                        throw new InvalidWorkspaceArchiveException(sprintf('Ungueltige Kita-Zusatzfunktion "%s".', $roleCode));
                    }
                    $kitaRoles[] = KitaRoleAssignmentRecord::custom(
                        roleCode: $roleCode,
                        roleLabel: $roleLabel,
                        validUntil: self::optionalString($roleRaw, 'valid_until'),
                    );
                }
            }
        }

        $qualifications = [];
        if (array_key_exists('qualifications', $raw) && $raw['qualifications'] !== null) {
            if (!is_array($raw['qualifications'])) {
                throw new InvalidWorkspaceArchiveException('Feld "qualifications" muss eine Liste sein.');
            }
            foreach ($raw['qualifications'] as $index => $qualRaw) {
                if (!is_array($qualRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Qualifikation #%d ist ungueltig.', $index));
                }
                $code = self::requireString($qualRaw, 'code');
                $label = self::requireString($qualRaw, 'label');
                $specialization = self::optionalString($qualRaw, 'specialization');
                $countsRaw = $qualRaw['counts_as_qualified_specialist'] ?? false;
                if (!is_bool($countsRaw)) {
                    throw new InvalidWorkspaceArchiveException('Feld "counts_as_qualified_specialist" in "qualifications" muss ein Wahrheitswert sein.');
                }
                $qualifications[] = new StaffQualificationAssignmentRecord(
                    code: $code,
                    label: $label,
                    specialization: $specialization,
                    countsAsQualifiedSpecialist: $countsRaw,
                );
            }
        }

        $inactivePeriods = [];
        if (array_key_exists('inactive_periods', $raw) && $raw['inactive_periods'] !== null) {
            if (!is_array($raw['inactive_periods'])) {
                throw new InvalidWorkspaceArchiveException('Feld "inactive_periods" muss eine Liste sein.');
            }
            foreach ($raw['inactive_periods'] as $index => $periodRaw) {
                if (!is_array($periodRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ruhende Phase #%d ist ungueltig.', $index));
                }
                $typeRaw = self::requireString($periodRaw, 'type');
                $typeEnum = InactivePeriodType::tryFrom($typeRaw);
                if ($typeEnum === null) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Typ fuer ruhende Phase "%s".', $typeRaw));
                }
                $inactivePeriods[] = new InactivePeriodRecord(
                    type: $typeEnum,
                    fromDate: self::requireString($periodRaw, 'from_date'),
                    toDate: self::requireString($periodRaw, 'to_date'),
                    note: self::optionalString($periodRaw, 'note'),
                );
            }
        }

        $flextimeConfig = FlextimeConfig::fixedSchedule();
        if (array_key_exists('flextime', $raw) && $raw['flextime'] !== null) {
            if (!is_array($raw['flextime'])) {
                throw new InvalidWorkspaceArchiveException('Feld "flextime" muss ein Objekt oder null sein.');
            }
            try {
                /** @var array<string, mixed> $flextimeRaw */
                $flextimeRaw = $raw['flextime'];
                $flextimeConfig = FlextimeConfig::fromArray($flextimeRaw);
            } catch (\InvalidArgumentException $exception) {
                throw new InvalidWorkspaceArchiveException($exception->getMessage(), 0, $exception);
            }
        }

        $remoteWorkAllowed = false;
        if (array_key_exists('remote_work_allowed', $raw) && $raw['remote_work_allowed'] !== null) {
            if (!is_bool($raw['remote_work_allowed'])) {
                throw new InvalidWorkspaceArchiveException('Feld "remote_work_allowed" muss ein Wahrheitswert oder null sein.');
            }
            $remoteWorkAllowed = $raw['remote_work_allowed'];
        }

        $defaultDistributionMode = DailyDistributionMode::Even;
        $rawDefaultMode = self::optionalString($raw, 'default_distribution_mode');
        if ($rawDefaultMode !== null) {
            $parsedDefaultMode = DailyDistributionMode::tryFrom($rawDefaultMode);
            if ($parsedDefaultMode === null) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Standard-Verteilungsmodus "%s".', $rawDefaultMode));
            }
            $defaultDistributionMode = $parsedDefaultMode;
        }

        $defaultFixedWeekdayHours = [];
        if (array_key_exists('default_fixed_weekday_hours', $raw) && is_array($raw['default_fixed_weekday_hours'])) {
            foreach ($raw['default_fixed_weekday_hours'] as $dayKey => $hoursVal) {
                if ((!is_int($dayKey) && !ctype_digit($dayKey)) || (!is_int($hoursVal) && !is_float($hoursVal))) {
                    throw new InvalidWorkspaceArchiveException('Ungueltiger Eintrag in "default_fixed_weekday_hours".');
                }
                $defaultFixedWeekdayHours[(int) $dayKey] = (float) $hoursVal;
            }
        }

        $defaultFlexibleDailyHourPool = [];
        if (array_key_exists('default_flexible_daily_hour_pool', $raw) && is_array($raw['default_flexible_daily_hour_pool'])) {
            foreach ($raw['default_flexible_daily_hour_pool'] as $hoursVal) {
                if (!is_int($hoursVal) && !is_float($hoursVal)) {
                    throw new InvalidWorkspaceArchiveException('Ungueltiger Eintrag in "default_flexible_daily_hour_pool".');
                }
                $defaultFlexibleDailyHourPool[] = (float) $hoursVal;
            }
        }

        $shiftTimeTemplates = [];
        if (array_key_exists('shift_time_templates', $raw) && $raw['shift_time_templates'] !== null) {
            if (!is_array($raw['shift_time_templates'])) {
                throw new InvalidWorkspaceArchiveException('Feld "shift_time_templates" muss eine Liste oder null sein.');
            }
            try {
                $shiftTimeTemplates = ShiftTimeTemplateRecord::fromArrayList($raw['shift_time_templates']);
            } catch (\InvalidArgumentException $exception) {
                throw new InvalidWorkspaceArchiveException($exception->getMessage(), 0, $exception);
            }
        }

        $isScheduledInRoster = true;
        if (array_key_exists('is_scheduled_in_roster', $raw) && $raw['is_scheduled_in_roster'] !== null) {
            if (!is_bool($raw['is_scheduled_in_roster'])) {
                throw new InvalidWorkspaceArchiveException('Feld "is_scheduled_in_roster" muss ein Wahrheitswert oder null sein.');
            }
            $isScheduledInRoster = $raw['is_scheduled_in_roster'];
        }

        return [
            'educationStatus' => $educationStatus,
            'educationSpecialization' => $educationSpecialization,
            'contractEndDate' => $contractEndDate,
            'probationEndDate' => $probationEndDate,
            'contractPhases' => $contractPhases,
            'nonFacilityDayRule' => $nonFacilityDayRule,
            'kitaRoles' => $kitaRoles,
            'inactivePeriods' => $inactivePeriods,
            'qualifications' => $qualifications,
            'flextimeConfig' => $flextimeConfig,
            'remoteWorkAllowed' => $remoteWorkAllowed,
            'defaultDistributionMode' => $defaultDistributionMode,
            'defaultFixedWeekdayHours' => $defaultFixedWeekdayHours,
            'defaultFlexibleDailyHourPool' => $defaultFlexibleDailyHourPool,
            'shiftTimeTemplates' => $shiftTimeTemplates,
            'isScheduledInRoster' => $isScheduledInRoster,
        ];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private static function requireString(array $data, string $key): string
    {
        if (!array_key_exists($key, $data) || !is_string($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist kein Text.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private static function optionalString(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_string($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss Text oder null sein.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private static function requireInt(array $data, string $key): int
    {
        if (!array_key_exists($key, $data) || !is_int($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist keine Ganzzahl.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private static function optionalInt(array $data, string $key): ?int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_int($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss eine Ganzzahl oder null sein.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private static function requireFloat(array $data, string $key): float
    {
        if (!array_key_exists($key, $data) || (!is_int($data[$key]) && !is_float($data[$key]))) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist keine Zahl.', $key));
        }

        return (float) $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private static function optionalFloat(array $data, string $key): ?float
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_int($data[$key]) && !is_float($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss eine Zahl oder null sein.', $key));
        }

        return (float) $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<int>
     */
    private static function optionalIntList(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return [];
        }
        if (!is_array($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss eine Liste sein.', $key));
        }

        $result = [];
        foreach ($data[$key] as $item) {
            if (!is_int($item)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" darf nur Ganzzahlen enthalten.', $key));
            }
            $result[] = $item;
        }

        return $result;
    }
}
