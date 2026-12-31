<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\CustomKitaRoleDefinition;
use App\Contracts\Facility\CustomQualificationDefinition;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Facility\Application\KeywordColorDefaults;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * @phpstan-import-type KeywordColorGroup from KeywordColorDefaults
 */
#[ORM\Entity]
#[ORM\Table(name: 'facility')]
#[ORM\Index(name: 'idx_facility_carrier', columns: ['carrier_id'])]
#[ORM\UniqueConstraint(name: 'uniq_facility_kiosk_code', columns: ['kiosk_code'])]
class FacilityEntity
{
    public const int MIN_PLANNING_YEAR = 2000;
    public const int MAX_PLANNING_YEAR = 2100;
    public const int MIN_DETAIL_LEVEL = 1;
    public const int MAX_DETAIL_LEVEL = 6;
    public const int MIN_PUNCH_DEVIATION_THRESHOLD = 0;
    public const int MAX_PUNCH_DEVIATION_THRESHOLD = 60;
    public const int DEFAULT_PUNCH_DEVIATION_THRESHOLD = 5;
    public const int MIN_BREAK_GRACE_PERIOD = 0;
    public const int MAX_BREAK_GRACE_PERIOD = 30;
    public const int DEFAULT_BREAK_GRACE_PERIOD = 10;
    public const int MIN_ALERT_WINDOW_DAYS = 7;
    public const int MAX_ALERT_WINDOW_DAYS = 365;
    public const int DEFAULT_ALERT_WINDOW_DAYS = 30;
    public const int MIN_BREAK_WARNING_ALERT_COUNT = 1;
    public const int MAX_BREAK_WARNING_ALERT_COUNT = 50;
    public const int DEFAULT_BREAK_WARNING_ALERT_COUNT = 3;
    public const int MIN_SPONTANEOUS_OVERTIME_ALERT_MINUTES = 15;
    public const int MAX_SPONTANEOUS_OVERTIME_ALERT_MINUTES = 1200;
    public const int DEFAULT_SPONTANEOUS_OVERTIME_ALERT_MINUTES = 120;
    public const string TEAM_PRESENCE_FILTER_PRESENT_ONLY = 'present_only';
    public const string TEAM_PRESENCE_FILTER_ALL = 'all';
    public const string DEFAULT_TEAM_PRESENCE_FILTER = self::TEAM_PRESENCE_FILTER_PRESENT_ONLY;
    public const string KIOSK_SORT_ALPHABETICAL = 'alphabetical';
    public const string KIOSK_SORT_RECENT = 'recent';
    public const int DEFAULT_KIOSK_PIN_RETENTION_DAYS = 30;
    public const int MIN_KIOSK_PIN_RETENTION_DAYS = 1;
    public const int MAX_KIOSK_PIN_RETENTION_DAYS = 3650;
    public const int MIN_KIOSK_CODE_LENGTH = 3;
    public const int MAX_KIOSK_CODE_LENGTH = 40;
    public const string KIOSK_CODE_PATTERN = '/^[a-z0-9-]+$/';
    public const int DEFAULT_MAX_KARENZ_DAYS_PER_YEAR = 3;
    public const int MIN_MAX_KARENZ_DAYS_PER_YEAR = 0;
    public const int MAX_MAX_KARENZ_DAYS_PER_YEAR = 30;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: 160)]
    private string $name;

    #[ORM\Column(name: 'carrier_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $carrierId = null;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $type;

    #[ORM\Column(name: 'planning_year', type: Types::SMALLINT)]
    private int $planningYear;

    #[ORM\Column(name: 'break_calculation_mode', type: Types::STRING, length: 32)]
    private string $breakCalculationMode;

    #[ORM\Column(name: 'default_view_detail_level', type: Types::SMALLINT)]
    private int $defaultViewDetailLevel;

    /**
     * @var list<KeywordColorGroup>
     */
    #[ORM\Column(name: 'keyword_color_groups', type: Types::JSON)]
    private array $keywordColorGroups;

    /**
     * @var ?array{
     *     custom_qualifications?: list<array{code: string, name: string, default_counts_as_qualified_specialist: bool}>,
     *     custom_kita_roles?: list<array{code: string, name: string}>,
     * }
     */
    #[ORM\Column(name: 'custom_staff_catalogs_json', type: Types::JSON, nullable: true)]
    private ?array $customStaffCatalogsJson = null;

    /**
     * @var ?list<array{id: string, label: string, mode: string, startTime: ?string, endTime: ?string, sortOrder: int}>
     */
    #[ORM\Column(name: 'shift_time_templates_json', type: Types::JSON, nullable: true)]
    private ?array $shiftTimeTemplatesJson = null;

    /**
     * @var ?list<array<string, mixed>>
     */
    #[ORM\Column(name: 'rule_templates_json', type: Types::JSON, nullable: true)]
    private ?array $ruleTemplatesJson = null;

    #[ORM\Column(name: 'time_tracking_enabled', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $timeTrackingEnabled = false;

    #[ORM\Column(name: 'time_tracking_enabled_from', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $timeTrackingEnabledFrom = null;

    #[ORM\Column(name: 'overtime_calculation_source', type: Types::STRING, length: 32, enumType: OvertimeCalculationSource::class, options: ['default' => 'tracked_time'])]
    private OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::TrackedTime;

    #[ORM\Column(name: 'auto_approve_hourly_overtime_reduction', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $autoApproveHourlyOvertimeReduction = false;

    #[ORM\Column(name: 'punch_deviation_prompt_threshold_minutes', type: Types::SMALLINT, options: ['default' => self::DEFAULT_PUNCH_DEVIATION_THRESHOLD])]
    private int $punchDeviationPromptThresholdMinutes = self::DEFAULT_PUNCH_DEVIATION_THRESHOLD;

    #[ORM\Column(name: 'break_grace_period_minutes', type: Types::SMALLINT, options: ['default' => self::DEFAULT_BREAK_GRACE_PERIOD])]
    private int $breakGracePeriodMinutes = self::DEFAULT_BREAK_GRACE_PERIOD;

    #[ORM\Column(name: 'alert_window_days', type: Types::SMALLINT, options: ['default' => self::DEFAULT_ALERT_WINDOW_DAYS])]
    private int $alertWindowDays = self::DEFAULT_ALERT_WINDOW_DAYS;

    #[ORM\Column(name: 'break_warning_alert_threshold_count', type: Types::SMALLINT, options: ['default' => self::DEFAULT_BREAK_WARNING_ALERT_COUNT])]
    private int $breakWarningAlertThresholdCount = self::DEFAULT_BREAK_WARNING_ALERT_COUNT;

    #[ORM\Column(name: 'spontaneous_overtime_alert_threshold_minutes', type: Types::SMALLINT, options: ['default' => self::DEFAULT_SPONTANEOUS_OVERTIME_ALERT_MINUTES])]
    private int $spontaneousOvertimeAlertThresholdMinutes = self::DEFAULT_SPONTANEOUS_OVERTIME_ALERT_MINUTES;

    #[ORM\Column(name: 'default_team_presence_filter', type: Types::STRING, length: 24, options: ['default' => self::DEFAULT_TEAM_PRESENCE_FILTER])]
    private string $defaultTeamPresenceFilter = self::DEFAULT_TEAM_PRESENCE_FILTER;

    #[ORM\Column(name: 'employees_can_view_team_schedule', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $employeesCanViewTeamSchedule = true;

    #[ORM\Column(name: 'employees_can_view_live_presence', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $employeesCanViewLivePresence = false;

    #[ORM\Column(name: 'kiosk_card_sort_order', type: Types::STRING, length: 20, options: ['default' => self::KIOSK_SORT_ALPHABETICAL])]
    private string $kioskCardSortOrder = self::KIOSK_SORT_ALPHABETICAL;

    #[ORM\Column(name: 'kiosk_pin_retention_days', type: Types::INTEGER, nullable: true, options: ['default' => self::DEFAULT_KIOSK_PIN_RETENTION_DAYS])]
    private ?int $kioskPinRetentionDays = self::DEFAULT_KIOSK_PIN_RETENTION_DAYS;

    #[ORM\Column(name: 'kiosk_code', type: Types::STRING, length: 40, nullable: true)]
    private ?string $kioskCode = null;

    #[ORM\Column(name: 'kiosk_idle_timeout_seconds_override', type: Types::INTEGER, nullable: true)]
    private ?int $kioskIdleTimeoutSecondsOverride = null;

    #[ORM\Column(name: 'annual_summary_cutoff_month', type: Types::SMALLINT, nullable: true)]
    private ?int $annualSummaryCutoffMonth = null;

    #[ORM\Column(name: 'annual_summary_cutoff_day', type: Types::SMALLINT, nullable: true)]
    private ?int $annualSummaryCutoffDay = null;

    #[ORM\Column(name: 'schedule_publish_email_scope_override', type: Types::STRING, length: 32, nullable: true, enumType: SchedulePublishEmailScope::class)]
    private ?SchedulePublishEmailScope $schedulePublishEmailScopeOverride = null;

    #[ORM\Column(name: 'max_karenz_days_per_year_override', type: Types::SMALLINT, nullable: true)]
    private ?int $maxKarenzDaysPerYearOverride = null;

    #[ORM\Column(name: 'azv_enabled_override', type: Types::BOOLEAN, nullable: true)]
    private ?bool $azvEnabledOverride = null;

    #[ORM\Column(name: 'rt_enabled_override', type: Types::BOOLEAN, nullable: true)]
    private ?bool $rtEnabledOverride = null;

    #[ORM\Column(name: 'bu_enabled_override', type: Types::BOOLEAN, nullable: true)]
    private ?bool $buEnabledOverride = null;

    #[ORM\Column(name: 'export_zip_password_encrypted', type: Types::TEXT, nullable: true)]
    private ?string $exportZipPasswordEncrypted = null;

    #[ORM\Column(name: 'allow_system_mail_fallback', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $allowSystemMailFallback = false;

    #[ORM\Column(name: 'lead_approval_required', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $leadApprovalRequired = false;

    #[ORM\Column(name: 'logo_filename', type: Types::STRING, length: 120, nullable: true)]
    private ?string $logoFilename = null;

    #[ORM\Column(name: 'logo_updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $logoUpdatedAt = null;

    #[ORM\Column(name: 'ees_visible_to_facility_lead', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $eesVisibleToFacilityLead = true;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @var Collection<int, FacilityAreaEntity>
     */
    #[ORM\OneToMany(targetEntity: FacilityAreaEntity::class, mappedBy: 'facility', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $areas;

    /**
     * @param list<KeywordColorGroup>|null $keywordColorGroups
     */
    public function __construct(
        FacilityId $id,
        string $name,
        FacilityType|string $type,
        int $planningYear,
        string $breakCalculationMode = BreakCalculationSetting::MinuteExact->value,
        int $defaultViewDetailLevel = 3,
        ?array $keywordColorGroups = null,
        ?\DateTimeImmutable $now = null,
        ?CarrierId $carrierId = null,
    ) {
        $this->id = $id->toString();
        $this->carrierId = $carrierId?->toString();
        $this->areas = new ArrayCollection();
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;

        $this->updateSettings(
            name: $name,
            type: $type,
            planningYear: $planningYear,
            breakCalculationMode: $breakCalculationMode,
            defaultViewDetailLevel: $defaultViewDetailLevel,
            keywordColorGroups: $keywordColorGroups ?? KeywordColorDefaults::defaultGroups(),
            now: $timestamp,
        );
    }

    public function getId(): FacilityId
    {
        return FacilityId::fromString($this->id);
    }

    public function getIdString(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCarrierId(): ?CarrierId
    {
        return $this->carrierId !== null ? CarrierId::fromString($this->carrierId) : null;
    }

    public function getCarrierIdString(): ?string
    {
        return $this->carrierId;
    }

    public function assignCarrier(?CarrierId $carrierId, ?\DateTimeImmutable $now = null): void
    {
        $newCarrierId = $carrierId?->toString();
        if ($this->carrierId !== $newCarrierId) {
            $this->leadApprovalRequired = false;
        }
        $this->carrierId = $newCarrierId;
        $this->touch($now);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function changeType(FacilityType|string $type, ?\DateTimeImmutable $now = null): void
    {
        $normalizedType = FacilityType::normalizeCode($type);
        if ($normalizedType === '' || mb_strlen($normalizedType) > 64) {
            throw new \InvalidArgumentException('Einrichtungstyp darf nicht leer sein und hoechstens 64 Zeichen lang sein.');
        }

        $this->type = $normalizedType;
        $this->touch($now);
    }

    public function getPlanningYear(): int
    {
        return $this->planningYear;
    }

    public function getBreakCalculationMode(): string
    {
        return $this->breakCalculationMode;
    }

    public function getDefaultViewDetailLevel(): int
    {
        return $this->defaultViewDetailLevel;
    }

    /**
     * @return list<KeywordColorGroup>
     */
    public function getKeywordColorGroups(): array
    {
        return $this->keywordColorGroups;
    }

    /**
     * @return list<CustomQualificationDefinition>
     */
    public function getCustomQualifications(): array
    {
        $rawList = $this->customStaffCatalogsJson['custom_qualifications'] ?? [];
        $result = [];
        foreach ($rawList as $entry) {
            $result[] = new CustomQualificationDefinition(
                code: $entry['code'],
                name: $entry['name'],
                defaultCountsAsQualifiedSpecialist: $entry['default_counts_as_qualified_specialist'],
            );
        }

        return $result;
    }

    /**
     * @return list<CustomKitaRoleDefinition>
     */
    public function getCustomKitaRoles(): array
    {
        $rawList = $this->customStaffCatalogsJson['custom_kita_roles'] ?? [];
        $result = [];
        foreach ($rawList as $entry) {
            $result[] = new CustomKitaRoleDefinition(
                code: $entry['code'],
                name: $entry['name'],
            );
        }

        return $result;
    }

    public function addCustomQualification(
        string $name,
        bool $defaultCountsAsQualifiedSpecialist = false,
        ?\DateTimeImmutable $now = null,
    ): CustomQualificationDefinition {
        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Name einer eigenen Qualifikation muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $code = CustomQualificationDefinition::normalizeCode($trimmedName);
        if ($code === '') {
            throw new \InvalidArgumentException('Bitte einen gueltigen Namen fuer die Qualifikation angeben.');
        }

        if (EducationStatus::tryFrom($code) !== null) {
            throw new \InvalidArgumentException(sprintf('"%s" ist bereits als Standard-Qualifikation vorhanden.', $trimmedName));
        }

        $existing = $this->getCustomQualifications();
        foreach ($existing as $item) {
            if ($item->code === $code || mb_strtolower($item->name) === mb_strtolower($trimmedName)) {
                throw new \InvalidArgumentException(sprintf('Die eigene Qualifikation "%s" existiert bereits.', $trimmedName));
            }
        }

        $created = new CustomQualificationDefinition(
            code: $code,
            name: $trimmedName,
            defaultCountsAsQualifiedSpecialist: $defaultCountsAsQualifiedSpecialist,
        );
        $existing[] = $created;
        $this->persistCustomStaffCatalogs($existing, $this->getCustomKitaRoles(), $now);

        return $created;
    }

    public function removeCustomQualification(string $code, ?\DateTimeImmutable $now = null): void
    {
        $normalizedCode = CustomQualificationDefinition::normalizeCode($code);
        $existing = $this->getCustomQualifications();
        $remaining = [];
        $found = false;

        foreach ($existing as $item) {
            if ($item->code === $normalizedCode) {
                $found = true;
                continue;
            }
            $remaining[] = $item;
        }

        if (!$found) {
            throw new \InvalidArgumentException(sprintf('Eigene Qualifikation "%s" wurde nicht gefunden.', $code));
        }

        $this->persistCustomStaffCatalogs($remaining, $this->getCustomKitaRoles(), $now);
    }

    public function addCustomKitaRole(string $name, ?\DateTimeImmutable $now = null): CustomKitaRoleDefinition
    {
        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Name einer eigenen Kita-Zusatzfunktion muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $code = CustomKitaRoleDefinition::normalizeCode($trimmedName);
        if ($code === '') {
            throw new \InvalidArgumentException('Bitte einen gueltigen Namen fuer die Kita-Zusatzfunktion angeben.');
        }

        if (KitaAdditionalRole::tryFrom($code) !== null) {
            throw new \InvalidArgumentException(sprintf('"%s" ist bereits als Standard-Kita-Zusatzfunktion vorhanden.', $trimmedName));
        }

        $existing = $this->getCustomKitaRoles();
        foreach ($existing as $item) {
            if ($item->code === $code || mb_strtolower($item->name) === mb_strtolower($trimmedName)) {
                throw new \InvalidArgumentException(sprintf('Die eigene Kita-Zusatzfunktion "%s" existiert bereits.', $trimmedName));
            }
        }

        $created = new CustomKitaRoleDefinition(code: $code, name: $trimmedName);
        $existing[] = $created;
        $this->persistCustomStaffCatalogs($this->getCustomQualifications(), $existing, $now);

        return $created;
    }

    public function removeCustomKitaRole(string $code, ?\DateTimeImmutable $now = null): void
    {
        $normalizedCode = CustomKitaRoleDefinition::normalizeCode($code);
        $existing = $this->getCustomKitaRoles();
        $remaining = [];
        $found = false;

        foreach ($existing as $item) {
            if ($item->code === $normalizedCode) {
                $found = true;
                continue;
            }
            $remaining[] = $item;
        }

        if (!$found) {
            throw new \InvalidArgumentException(sprintf('Eigene Kita-Zusatzfunktion "%s" wurde nicht gefunden.', $code));
        }

        $this->persistCustomStaffCatalogs($this->getCustomQualifications(), $remaining, $now);
    }

    /**
     * @param list<CustomQualificationDefinition> $qualifications
     * @param list<CustomKitaRoleDefinition>      $kitaRoles
     */
    private function persistCustomStaffCatalogs(
        array $qualifications,
        array $kitaRoles,
        ?\DateTimeImmutable $now = null,
    ): void {
        if ($qualifications === [] && $kitaRoles === []) {
            $this->customStaffCatalogsJson = null;
            $this->touch($now);

            return;
        }

        $this->customStaffCatalogsJson = [
            'custom_qualifications' => array_map(
                static fn (CustomQualificationDefinition $item): array => [
                    'code' => $item->code,
                    'name' => $item->name,
                    'default_counts_as_qualified_specialist' => $item->defaultCountsAsQualifiedSpecialist,
                ],
                $qualifications,
            ),
            'custom_kita_roles' => array_map(
                static fn (CustomKitaRoleDefinition $item): array => [
                    'code' => $item->code,
                    'name' => $item->name,
                ],
                $kitaRoles,
            ),
        ];
        $this->touch($now);
    }

    /**
     * @return list<ShiftTimeTemplateRecord>
     */
    public function getShiftTimeTemplates(): array
    {
        if ($this->shiftTimeTemplatesJson === null || $this->shiftTimeTemplatesJson === []) {
            return [];
        }

        return ShiftTimeTemplateRecord::fromArrayList($this->shiftTimeTemplatesJson);
    }

    /**
     * @param list<ShiftTimeTemplateRecord> $templates
     */
    public function replaceShiftTimeTemplates(array $templates, ?\DateTimeImmutable $now = null): void
    {
        $normalized = ShiftTimeTemplateRecord::normalizeList($templates);
        $this->shiftTimeTemplatesJson = $normalized === []
            ? null
            : array_map(
                static fn (ShiftTimeTemplateRecord $template): array => $template->toArray(),
                $normalized,
            );
        $this->touch($now);
    }

    /**
     * @return list<RuleTemplateRecord>
     */
    public function getRuleTemplates(): array
    {
        if ($this->ruleTemplatesJson === null || $this->ruleTemplatesJson === []) {
            return [];
        }

        return RuleTemplateRecord::fromArrayList($this->ruleTemplatesJson);
    }

    /**
     * @param list<RuleTemplateRecord> $templates
     */
    public function replaceRuleTemplates(array $templates, ?\DateTimeImmutable $now = null): void
    {
        $normalized = RuleTemplateRecord::normalizeList($templates);
        $this->ruleTemplatesJson = $normalized === []
            ? null
            : array_map(
                static fn (RuleTemplateRecord $template): array => $template->toArray(),
                $normalized,
            );
        $this->touch($now);
    }

    public function isTimeTrackingEnabled(): bool
    {
        return $this->timeTrackingEnabled;
    }

    public function getTimeTrackingEnabledFrom(): ?\DateTimeImmutable
    {
        return $this->timeTrackingEnabledFrom;
    }

    public function setTimeTrackingEnabledFrom(?\DateTimeImmutable $date, ?\DateTimeImmutable $now = null): void
    {
        $this->timeTrackingEnabledFrom = $date?->setTime(0, 0, 0);
        $this->touch($now);
    }

    public function getOvertimeCalculationSource(): OvertimeCalculationSource
    {
        return $this->overtimeCalculationSource;
    }

    public function isAutoApproveHourlyOvertimeReduction(): bool
    {
        return $this->autoApproveHourlyOvertimeReduction;
    }

    public function getPunchDeviationPromptThresholdMinutes(): int
    {
        return $this->punchDeviationPromptThresholdMinutes;
    }

    public function getBreakGracePeriodMinutes(): int
    {
        return $this->breakGracePeriodMinutes;
    }

    public function getAlertWindowDays(): int
    {
        return $this->alertWindowDays;
    }

    public function getBreakWarningAlertThresholdCount(): int
    {
        return $this->breakWarningAlertThresholdCount;
    }

    public function getSpontaneousOvertimeAlertThresholdMinutes(): int
    {
        return $this->spontaneousOvertimeAlertThresholdMinutes;
    }

    public function getDefaultTeamPresenceFilter(): string
    {
        return $this->defaultTeamPresenceFilter;
    }

    public function employeesCanViewTeamSchedule(): bool
    {
        return $this->employeesCanViewTeamSchedule;
    }

    public function employeesCanViewLivePresence(): bool
    {
        return $this->employeesCanViewLivePresence;
    }

    public function getKioskCardSortOrder(): string
    {
        return $this->kioskCardSortOrder;
    }

    public function getKioskPinRetentionDays(): ?int
    {
        return $this->kioskPinRetentionDays;
    }

    public function getKioskCode(): ?string
    {
        return $this->kioskCode;
    }

    public function getKioskIdleTimeoutSecondsOverride(): ?int
    {
        return $this->kioskIdleTimeoutSecondsOverride;
    }

    public function getAnnualSummaryCutoffMonth(): ?int
    {
        return $this->annualSummaryCutoffMonth;
    }

    public function getAnnualSummaryCutoffDay(): ?int
    {
        return $this->annualSummaryCutoffDay;
    }

    public function getAnnualSummaryCutoffOverride(): ?AnnualCutoffDate
    {
        return AnnualCutoffDate::fromNullableMonthDay($this->annualSummaryCutoffMonth, $this->annualSummaryCutoffDay);
    }

    public function hasAnnualSummaryCutoffOverride(): bool
    {
        return $this->annualSummaryCutoffMonth !== null && $this->annualSummaryCutoffDay !== null;
    }

    public function setAnnualSummaryCutoffOverride(?AnnualCutoffDate $cutoffDate, ?\DateTimeImmutable $now = null): void
    {
        $this->annualSummaryCutoffMonth = $cutoffDate?->month;
        $this->annualSummaryCutoffDay = $cutoffDate?->day;
        $this->touch($now);
    }

    public function getSchedulePublishEmailScopeOverride(): ?SchedulePublishEmailScope
    {
        return $this->schedulePublishEmailScopeOverride;
    }

    public function setSchedulePublishEmailScopeOverride(?SchedulePublishEmailScope $scope, ?\DateTimeImmutable $now = null): void
    {
        $this->schedulePublishEmailScopeOverride = $scope;
        $this->touch($now);
    }

    public function getMaxKarenzDaysPerYearOverride(): ?int
    {
        return $this->maxKarenzDaysPerYearOverride;
    }

    public function setMaxKarenzDaysPerYearOverride(?int $days, ?\DateTimeImmutable $now = null): void
    {
        $this->maxKarenzDaysPerYearOverride = self::normalizeMaxKarenzDaysOverride($days);
        $this->touch($now);
    }

    public function getAzvEnabledOverride(): ?bool
    {
        return $this->azvEnabledOverride;
    }

    public function setAzvEnabledOverride(?bool $enabled, ?\DateTimeImmutable $now = null): void
    {
        $this->azvEnabledOverride = $enabled;
        $this->touch($now);
    }

    public function getRtEnabledOverride(): ?bool
    {
        return $this->rtEnabledOverride;
    }

    public function setRtEnabledOverride(?bool $enabled, ?\DateTimeImmutable $now = null): void
    {
        $this->rtEnabledOverride = $enabled;
        $this->touch($now);
    }

    public function getBuEnabledOverride(): ?bool
    {
        return $this->buEnabledOverride;
    }

    public function setBuEnabledOverride(?bool $enabled, ?\DateTimeImmutable $now = null): void
    {
        $this->buEnabledOverride = $enabled;
        $this->touch($now);
    }

    public static function normalizeMaxKarenzDaysOverride(?int $days): ?int
    {
        if ($days === null) {
            return null;
        }

        if ($days < self::MIN_MAX_KARENZ_DAYS_PER_YEAR || $days > self::MAX_MAX_KARENZ_DAYS_PER_YEAR) {
            throw new \InvalidArgumentException(sprintf('Die maximale Anzahl an Karenztagen pro Jahr muss zwischen %d und %d liegen.', self::MIN_MAX_KARENZ_DAYS_PER_YEAR, self::MAX_MAX_KARENZ_DAYS_PER_YEAR));
        }

        return $days;
    }

    public function resolveEffectiveSchedulePublishEmailScope(?CarrierEntity $carrier): SchedulePublishEmailScope
    {
        return SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
            carrierScope: $carrier?->getSchedulePublishEmailScope(),
            allowFacilityOverride: $carrier?->allowFacilityScheduleEmailScopeOverride() ?? true,
            facilityOverride: $this->schedulePublishEmailScopeOverride,
        );
    }

    public function getExportZipPasswordEncrypted(): ?string
    {
        return $this->exportZipPasswordEncrypted;
    }

    public function hasExportZipPassword(): bool
    {
        return $this->exportZipPasswordEncrypted !== null && $this->exportZipPasswordEncrypted !== '';
    }

    public function setExportZipPasswordEncrypted(?string $encryptedPassword, ?\DateTimeImmutable $now = null): void
    {
        $normalized = $encryptedPassword !== null ? trim($encryptedPassword) : null;
        $this->exportZipPasswordEncrypted = $normalized === '' ? null : $normalized;
        $this->touch($now);
    }

    public function isSystemMailFallbackAllowed(): bool
    {
        return $this->allowSystemMailFallback;
    }

    public function setSystemMailFallbackAllowed(bool $allowed, ?\DateTimeImmutable $now = null): void
    {
        $this->allowSystemMailFallback = $allowed;
        $this->touch($now);
    }

    public function isLeadApprovalRequired(): bool
    {
        return $this->carrierId !== null && $this->leadApprovalRequired;
    }

    public function setLeadApprovalRequired(bool $required, ?\DateTimeImmutable $now = null): void
    {
        if ($required && $this->carrierId === null) {
            throw new \InvalidArgumentException('Die Freigabepflicht fuer Einrichtungsleitungen kann fuer eigenstaendige Einrichtungen ohne Organisation nicht aktiviert werden.');
        }

        $this->leadApprovalRequired = $required;
        $this->touch($now);
    }

    public function getLogoFilename(): ?string
    {
        return $this->logoFilename;
    }

    public function hasLogo(): bool
    {
        return $this->logoFilename !== null && $this->logoFilename !== '';
    }

    public function getLogoUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->logoUpdatedAt;
    }

    public function getLogoVersion(): ?int
    {
        return $this->logoUpdatedAt?->getTimestamp();
    }

    public function setLogo(string $filename, ?\DateTimeImmutable $now = null): void
    {
        $trimmed = trim($filename);
        if ($trimmed === '' || strlen($trimmed) > 120) {
            throw new \InvalidArgumentException('Ungueltiger Logo-Dateiname.');
        }

        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->logoFilename = $trimmed;
        $this->logoUpdatedAt = $timestamp;
        $this->updatedAt = $timestamp;
    }

    public function clearLogo(?\DateTimeImmutable $now = null): void
    {
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->logoFilename = null;
        $this->logoUpdatedAt = null;
        $this->updatedAt = $timestamp;
    }

    public function isEesVisibleToFacilityLead(): bool
    {
        return $this->eesVisibleToFacilityLead;
    }

    public function setEesVisibleToFacilityLead(bool $visible, ?\DateTimeImmutable $now = null): void
    {
        $this->eesVisibleToFacilityLead = $visible;
        $this->touch($now);
    }

    public static function normalizeKioskCode(?string $rawCode): ?string
    {
        if ($rawCode === null) {
            return null;
        }

        $normalized = strtolower(trim($rawCode));

        return $normalized === '' ? null : $normalized;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return list<FacilityAreaEntity>
     */
    public function getAreas(): array
    {
        $areas = array_values($this->areas->toArray());
        usort(
            $areas,
            static fn (FacilityAreaEntity $left, FacilityAreaEntity $right): int => [$left->getSortOrder(), $left->getName()] <=> [$right->getSortOrder(), $right->getName()],
        );

        return $areas;
    }

    /**
     * @param list<KeywordColorGroup>|null $keywordColorGroups
     */
    public function updateSettings(
        string $name,
        FacilityType|string $type,
        int $planningYear,
        string $breakCalculationMode,
        int $defaultViewDetailLevel,
        ?array $keywordColorGroups = null,
        ?\DateTimeImmutable $now = null,
        bool $timeTrackingEnabled = false,
        OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::TrackedTime,
        bool $autoApproveHourlyOvertimeReduction = false,
        int $punchDeviationPromptThresholdMinutes = self::DEFAULT_PUNCH_DEVIATION_THRESHOLD,
        int $breakGracePeriodMinutes = self::DEFAULT_BREAK_GRACE_PERIOD,
        int $alertWindowDays = self::DEFAULT_ALERT_WINDOW_DAYS,
        int $breakWarningAlertThresholdCount = self::DEFAULT_BREAK_WARNING_ALERT_COUNT,
        int $spontaneousOvertimeAlertThresholdMinutes = self::DEFAULT_SPONTANEOUS_OVERTIME_ALERT_MINUTES,
        bool $employeesCanViewTeamSchedule = true,
        bool $employeesCanViewLivePresence = false,
        string $kioskCardSortOrder = self::KIOSK_SORT_ALPHABETICAL,
        ?int $kioskPinRetentionDays = self::DEFAULT_KIOSK_PIN_RETENTION_DAYS,
        ?string $kioskCode = null,
        bool $updateKioskCode = false,
        ?int $kioskIdleTimeoutSecondsOverride = null,
        bool $updateKioskIdleTimeoutSecondsOverride = false,
        ?AnnualCutoffDate $annualSummaryCutoffOverride = null,
        bool $updateAnnualSummaryCutoff = false,
        ?SchedulePublishEmailScope $schedulePublishEmailScopeOverride = null,
        bool $updateSchedulePublishEmailScopeOverride = false,
        ?\DateTimeImmutable $timeTrackingEnabledFrom = null,
        bool $updateTimeTrackingEnabledFrom = false,
        ?int $maxKarenzDaysPerYearOverride = null,
        bool $updateMaxKarenzDaysPerYearOverride = false,
        ?bool $azvEnabledOverride = null,
        bool $updateAzvEnabledOverride = false,
        ?bool $rtEnabledOverride = null,
        bool $updateRtEnabledOverride = false,
        ?bool $buEnabledOverride = null,
        bool $updateBuEnabledOverride = false,
        bool $eesVisibleToFacilityLead = true,
        bool $updateEesVisibleToFacilityLead = false,
        string $defaultTeamPresenceFilter = self::DEFAULT_TEAM_PRESENCE_FILTER,
    ): void {
        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 160) {
            throw new \InvalidArgumentException('Facility name must be between 1 and 160 characters.');
        }

        $normalizedType = FacilityType::normalizeCode($type);
        if ($normalizedType === '' || mb_strlen($normalizedType) > 64) {
            throw new \InvalidArgumentException('Einrichtungstyp darf nicht leer sein und hoechstens 64 Zeichen lang sein.');
        }

        if ($planningYear < self::MIN_PLANNING_YEAR || $planningYear > self::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planning year must be between %d and %d, got %d.', self::MIN_PLANNING_YEAR, self::MAX_PLANNING_YEAR, $planningYear));
        }

        if (BreakCalculationSetting::tryFrom($breakCalculationMode) === null) {
            throw new \InvalidArgumentException(sprintf('Invalid break calculation mode "%s".', $breakCalculationMode));
        }

        if ($defaultViewDetailLevel < self::MIN_DETAIL_LEVEL || $defaultViewDetailLevel > self::MAX_DETAIL_LEVEL) {
            throw new \InvalidArgumentException(sprintf('Default view detail level must be between %d and %d, got %d.', self::MIN_DETAIL_LEVEL, self::MAX_DETAIL_LEVEL, $defaultViewDetailLevel));
        }

        if ($punchDeviationPromptThresholdMinutes < self::MIN_PUNCH_DEVIATION_THRESHOLD || $punchDeviationPromptThresholdMinutes > self::MAX_PUNCH_DEVIATION_THRESHOLD) {
            throw new \InvalidArgumentException(sprintf('Die Rueckfrage-Schwelle bei Stempelabweichung muss zwischen %d und %d Minuten liegen.', self::MIN_PUNCH_DEVIATION_THRESHOLD, self::MAX_PUNCH_DEVIATION_THRESHOLD));
        }

        if ($breakGracePeriodMinutes < self::MIN_BREAK_GRACE_PERIOD || $breakGracePeriodMinutes > self::MAX_BREAK_GRACE_PERIOD) {
            throw new \InvalidArgumentException(sprintf('Die Pausen-Karenzzeit muss zwischen %d und %d Minuten liegen.', self::MIN_BREAK_GRACE_PERIOD, self::MAX_BREAK_GRACE_PERIOD));
        }

        if ($alertWindowDays < self::MIN_ALERT_WINDOW_DAYS || $alertWindowDays > self::MAX_ALERT_WINDOW_DAYS) {
            throw new \InvalidArgumentException(sprintf('Der Betrachtungszeitraum fuer Leitungs-Alarme muss zwischen %d und %d Tagen liegen.', self::MIN_ALERT_WINDOW_DAYS, self::MAX_ALERT_WINDOW_DAYS));
        }

        if ($breakWarningAlertThresholdCount < self::MIN_BREAK_WARNING_ALERT_COUNT || $breakWarningAlertThresholdCount > self::MAX_BREAK_WARNING_ALERT_COUNT) {
            throw new \InvalidArgumentException(sprintf('Die Alarmschwelle fuer Pausen-Hinweise muss zwischen %d und %d liegen.', self::MIN_BREAK_WARNING_ALERT_COUNT, self::MAX_BREAK_WARNING_ALERT_COUNT));
        }

        if ($spontaneousOvertimeAlertThresholdMinutes < self::MIN_SPONTANEOUS_OVERTIME_ALERT_MINUTES || $spontaneousOvertimeAlertThresholdMinutes > self::MAX_SPONTANEOUS_OVERTIME_ALERT_MINUTES) {
            throw new \InvalidArgumentException(sprintf('Die Alarmschwelle fuer spontane Mehrzeit muss zwischen %d und %d Minuten liegen.', self::MIN_SPONTANEOUS_OVERTIME_ALERT_MINUTES, self::MAX_SPONTANEOUS_OVERTIME_ALERT_MINUTES));
        }

        if (!in_array($kioskCardSortOrder, [self::KIOSK_SORT_ALPHABETICAL, self::KIOSK_SORT_RECENT], true)) {
            throw new \InvalidArgumentException(sprintf('Ungueltige Kiosk-Sortierung "%s".', $kioskCardSortOrder));
        }

        if (!in_array($defaultTeamPresenceFilter, [self::TEAM_PRESENCE_FILTER_PRESENT_ONLY, self::TEAM_PRESENCE_FILTER_ALL], true)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Standard-Filter fuer Team-Stempelzeiten "%s".', $defaultTeamPresenceFilter));
        }

        if ($kioskPinRetentionDays !== null && ($kioskPinRetentionDays < self::MIN_KIOSK_PIN_RETENTION_DAYS || $kioskPinRetentionDays > self::MAX_KIOSK_PIN_RETENTION_DAYS)) {
            throw new \InvalidArgumentException(sprintf('Die Kiosk-Speicherdauer muss zwischen %d und %d Tagen liegen (oder unbegrenzt sein).', self::MIN_KIOSK_PIN_RETENTION_DAYS, self::MAX_KIOSK_PIN_RETENTION_DAYS));
        }

        $normalizedKioskCode = null;
        if ($updateKioskCode) {
            $normalizedKioskCode = self::normalizeKioskCode($kioskCode);
            if ($normalizedKioskCode !== null) {
                $length = strlen($normalizedKioskCode);
                if (
                    $length < self::MIN_KIOSK_CODE_LENGTH
                    || $length > self::MAX_KIOSK_CODE_LENGTH
                    || preg_match(self::KIOSK_CODE_PATTERN, $normalizedKioskCode) !== 1
                ) {
                    throw new \InvalidArgumentException(sprintf('Der Kiosk-Code muss zwischen %d und %d Zeichen lang sein und darf nur Kleinbuchstaben (a-z), Ziffern (0-9) und Bindestriche (-) enthalten.', self::MIN_KIOSK_CODE_LENGTH, self::MAX_KIOSK_CODE_LENGTH));
                }
            }
        }

        $this->name = $trimmedName;
        $this->type = $normalizedType;
        $this->planningYear = $planningYear;
        $this->breakCalculationMode = $breakCalculationMode;
        $this->defaultViewDetailLevel = $defaultViewDetailLevel;
        $this->timeTrackingEnabled = $timeTrackingEnabled;
        $this->overtimeCalculationSource = $overtimeCalculationSource;
        $this->autoApproveHourlyOvertimeReduction = $autoApproveHourlyOvertimeReduction;
        $this->punchDeviationPromptThresholdMinutes = $punchDeviationPromptThresholdMinutes;
        $this->breakGracePeriodMinutes = $breakGracePeriodMinutes;
        $this->alertWindowDays = $alertWindowDays;
        $this->breakWarningAlertThresholdCount = $breakWarningAlertThresholdCount;
        $this->spontaneousOvertimeAlertThresholdMinutes = $spontaneousOvertimeAlertThresholdMinutes;
        $this->defaultTeamPresenceFilter = $defaultTeamPresenceFilter;
        $this->employeesCanViewTeamSchedule = $employeesCanViewTeamSchedule;
        $this->employeesCanViewLivePresence = $employeesCanViewLivePresence;
        $this->kioskCardSortOrder = $kioskCardSortOrder;
        $this->kioskPinRetentionDays = $kioskPinRetentionDays;
        if ($updateKioskCode) {
            $this->kioskCode = $normalizedKioskCode;
        }
        if ($updateKioskIdleTimeoutSecondsOverride) {
            if (
                $kioskIdleTimeoutSecondsOverride !== null
                && ($kioskIdleTimeoutSecondsOverride < IdleTimeoutPolicy::MIN_ALLOWED_BOUND || $kioskIdleTimeoutSecondsOverride > IdleTimeoutPolicy::MAX_ALLOWED_BOUND)
            ) {
                throw new \InvalidArgumentException(sprintf('Der Kiosk-Idle-Timeout muss zwischen %d und %d Sekunden liegen.', IdleTimeoutPolicy::MIN_ALLOWED_BOUND, IdleTimeoutPolicy::MAX_ALLOWED_BOUND));
            }
            $this->kioskIdleTimeoutSecondsOverride = $kioskIdleTimeoutSecondsOverride;
        }
        if ($updateAnnualSummaryCutoff) {
            $this->annualSummaryCutoffMonth = $annualSummaryCutoffOverride?->month;
            $this->annualSummaryCutoffDay = $annualSummaryCutoffOverride?->day;
        }
        if ($updateSchedulePublishEmailScopeOverride) {
            $this->schedulePublishEmailScopeOverride = $schedulePublishEmailScopeOverride;
        }
        if ($updateTimeTrackingEnabledFrom) {
            $this->timeTrackingEnabledFrom = $timeTrackingEnabledFrom?->setTime(0, 0, 0);
        }
        if ($updateMaxKarenzDaysPerYearOverride) {
            $this->maxKarenzDaysPerYearOverride = self::normalizeMaxKarenzDaysOverride($maxKarenzDaysPerYearOverride);
        }
        if ($updateAzvEnabledOverride) {
            $this->azvEnabledOverride = $azvEnabledOverride;
        }
        if ($updateRtEnabledOverride) {
            $this->rtEnabledOverride = $rtEnabledOverride;
        }
        if ($updateBuEnabledOverride) {
            $this->buEnabledOverride = $buEnabledOverride;
        }
        if ($updateEesVisibleToFacilityLead) {
            $this->eesVisibleToFacilityLead = $eesVisibleToFacilityLead;
        }

        if ($keywordColorGroups !== null) {
            $this->keywordColorGroups = KeywordColorDefaults::normalize($keywordColorGroups);
        }

        $this->touch($now);
    }

    public function updatePlanningYear(int $planningYear, ?\DateTimeImmutable $now = null): void
    {
        if ($planningYear < self::MIN_PLANNING_YEAR || $planningYear > self::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planning year must be between %d and %d, got %d.', self::MIN_PLANNING_YEAR, self::MAX_PLANNING_YEAR, $planningYear));
        }

        $this->planningYear = $planningYear;
        $this->touch($now);
    }

    public function addArea(AreaId $areaId, string $name, ?int $sortOrder = null, ?\DateTimeImmutable $now = null): FacilityAreaEntity
    {
        $resolvedSortOrder = $sortOrder ?? $this->nextAreaSortOrder();
        $area = new FacilityAreaEntity($areaId, $this, $name, $resolvedSortOrder);
        $this->areas->add($area);
        $this->touch($now);

        return $area;
    }

    public function findArea(AreaId $areaId): ?FacilityAreaEntity
    {
        foreach ($this->areas as $area) {
            if ($area->getId()->equals($areaId)) {
                return $area;
            }
        }

        return null;
    }

    public function removeArea(AreaId $areaId, ?\DateTimeImmutable $now = null): void
    {
        $area = $this->findArea($areaId);
        if ($area === null) {
            throw new \InvalidArgumentException(sprintf('Area "%s" does not belong to facility "%s".', $areaId->toString(), $this->id));
        }

        $this->areas->removeElement($area);
        $this->touch($now);
    }

    /**
     * @param list<AreaId> $orderedAreaIds
     */
    public function reorderAreas(array $orderedAreaIds, ?\DateTimeImmutable $now = null): void
    {
        $sortOrder = 0;
        $handled = [];

        foreach ($orderedAreaIds as $areaId) {
            $area = $this->findArea($areaId);
            if ($area === null) {
                throw new \InvalidArgumentException(sprintf('Area "%s" does not belong to facility "%s".', $areaId->toString(), $this->id));
            }

            $key = $areaId->toString();
            if (isset($handled[$key])) {
                continue;
            }

            $area->changeSortOrder($sortOrder);
            $handled[$key] = true;
            ++$sortOrder;
        }

        foreach ($this->getAreas() as $remainingArea) {
            $key = $remainingArea->getIdString();
            if (!isset($handled[$key])) {
                $remainingArea->changeSortOrder($sortOrder);
                ++$sortOrder;
            }
        }

        $this->touch($now);
    }

    private function nextAreaSortOrder(): int
    {
        $max = -1;
        foreach ($this->areas as $area) {
            if ($area->getSortOrder() > $max) {
                $max = $area->getSortOrder();
            }
        }

        return $max + 1;
    }

    private function touch(?\DateTimeImmutable $now = null): void
    {
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
