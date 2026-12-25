<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\Contracts\Facility\BrandLogoPlacementOrder;
use App\Contracts\Facility\OrganizationTerminology;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'carriers')]
#[ORM\UniqueConstraint(name: 'uniq_carriers_short_code', columns: ['short_code'])]
class CarrierEntity
{
    public const int DEFAULT_KIOSK_PIN_RETENTION_DAYS = 30;
    public const int MIN_KIOSK_PIN_RETENTION_DAYS = 1;
    public const int MAX_KIOSK_PIN_RETENTION_DAYS = 3650;
    public const int DEFAULT_MAX_KARENZ_DAYS_PER_YEAR = 3;
    public const int MIN_MAX_KARENZ_DAYS_PER_YEAR = 0;
    public const int MAX_MAX_KARENZ_DAYS_PER_YEAR = 30;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: 160)]
    private string $name;

    #[ORM\Column(name: 'short_code', type: Types::STRING, length: 20, nullable: true)]
    private ?string $shortCode = null;

    #[ORM\Column(name: 'login_domain_suffix', type: Types::STRING, length: 16, nullable: true)]
    private ?string $loginDomainSuffix = null;

    #[ORM\Column(name: 'kiosk_pin_retention_days', type: Types::INTEGER, nullable: true, options: ['default' => self::DEFAULT_KIOSK_PIN_RETENTION_DAYS])]
    private ?int $kioskPinRetentionDays = self::DEFAULT_KIOSK_PIN_RETENTION_DAYS;

    #[ORM\Column(name: 'annual_summary_cutoff_month', type: Types::SMALLINT, options: ['default' => AnnualCutoffDate::DEFAULT_MONTH])]
    private int $annualSummaryCutoffMonth = AnnualCutoffDate::DEFAULT_MONTH;

    #[ORM\Column(name: 'annual_summary_cutoff_day', type: Types::SMALLINT, options: ['default' => AnnualCutoffDate::DEFAULT_DAY])]
    private int $annualSummaryCutoffDay = AnnualCutoffDate::DEFAULT_DAY;

    #[ORM\Column(name: 'schedule_publish_email_scope', type: Types::STRING, length: 32, enumType: SchedulePublishEmailScope::class, options: ['default' => 'own_only'])]
    private SchedulePublishEmailScope $schedulePublishEmailScope = SchedulePublishEmailScope::OwnOnly;

    #[ORM\Column(name: 'allow_facility_schedule_email_scope_override', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $allowFacilityScheduleEmailScopeOverride = true;

    #[ORM\Column(name: 'default_max_karenz_days_per_year', type: Types::SMALLINT, options: ['default' => self::DEFAULT_MAX_KARENZ_DAYS_PER_YEAR])]
    private int $defaultMaxKarenzDaysPerYear = self::DEFAULT_MAX_KARENZ_DAYS_PER_YEAR;

    #[ORM\Column(name: 'default_azv_enabled', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $defaultAzvEnabled = true;

    #[ORM\Column(name: 'default_rt_enabled', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $defaultRtEnabled = true;

    #[ORM\Column(name: 'default_bu_enabled', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $defaultBuEnabled = true;

    #[ORM\Column(name: 'export_zip_password_encrypted', type: Types::TEXT, nullable: true)]
    private ?string $exportZipPasswordEncrypted = null;

    #[ORM\Column(name: 'allow_system_mail_fallback', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $allowSystemMailFallback = false;

    #[ORM\Column(name: 'term_org_singular', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH, nullable: true)]
    private ?string $termOrgSingular = null;

    #[ORM\Column(name: 'term_org_plural', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH, nullable: true)]
    private ?string $termOrgPlural = null;

    #[ORM\Column(name: 'term_region_singular', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH, nullable: true)]
    private ?string $termRegionSingular = null;

    #[ORM\Column(name: 'term_region_plural', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH, nullable: true)]
    private ?string $termRegionPlural = null;

    #[ORM\Column(name: 'term_unit_singular', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH, nullable: true)]
    private ?string $termUnitSingular = null;

    #[ORM\Column(name: 'term_unit_plural', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH, nullable: true)]
    private ?string $termUnitPlural = null;

    #[ORM\Column(name: 'logo_filename', type: Types::STRING, length: 120, nullable: true)]
    private ?string $logoFilename = null;

    #[ORM\Column(name: 'logo_updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $logoUpdatedAt = null;

    #[ORM\Column(name: 'logo_placement_order', type: Types::STRING, length: 32, enumType: BrandLogoPlacementOrder::class, options: ['default' => 'carrier_left'])]
    private BrandLogoPlacementOrder $logoPlacementOrder = BrandLogoPlacementOrder::CarrierLeft;

    #[ORM\Column(name: 'ees_visible_to_carrier', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $eesVisibleToCarrier = true;

    #[ORM\Column(name: 'ees_visible_to_regional_lead', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $eesVisibleToRegionalLead = false;

    #[ORM\Column(name: 'ees_visible_to_facility_lead', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $eesVisibleToFacilityLead = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        CarrierId $id,
        string $name,
        ?\DateTimeImmutable $now = null,
        ?string $shortCode = null,
        ?string $loginDomainSuffix = null,
        ?int $kioskPinRetentionDays = self::DEFAULT_KIOSK_PIN_RETENTION_DAYS,
        ?AnnualCutoffDate $annualSummaryCutoffDate = null,
        ?SchedulePublishEmailScope $schedulePublishEmailScope = null,
        bool $allowFacilityScheduleEmailScopeOverride = true,
        int $defaultMaxKarenzDaysPerYear = self::DEFAULT_MAX_KARENZ_DAYS_PER_YEAR,
        bool $defaultAzvEnabled = true,
        bool $defaultRtEnabled = true,
        bool $defaultBuEnabled = true,
        bool $allowSystemMailFallback = false,
        ?string $termOrgSingular = null,
        ?string $termOrgPlural = null,
        ?string $termRegionSingular = null,
        ?string $termRegionPlural = null,
        ?string $termUnitSingular = null,
        ?string $termUnitPlural = null,
    ) {
        $this->id = $id->toString();
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;
        $this->allowSystemMailFallback = $allowSystemMailFallback;
        $this->updateDetails(
            name: $name,
            shortCode: $shortCode,
            loginDomainSuffix: $loginDomainSuffix,
            now: $timestamp,
            kioskPinRetentionDays: $kioskPinRetentionDays,
            updateKioskPinRetention: true,
            annualSummaryCutoffDate: $annualSummaryCutoffDate ?? AnnualCutoffDate::calendarYear(),
            updateAnnualSummaryCutoff: true,
            schedulePublishEmailScope: $schedulePublishEmailScope ?? SchedulePublishEmailScope::OwnOnly,
            allowFacilityScheduleEmailScopeOverride: $allowFacilityScheduleEmailScopeOverride,
            updateSchedulePublishEmailPolicy: true,
            defaultMaxKarenzDaysPerYear: $defaultMaxKarenzDaysPerYear,
            updateDefaultMaxKarenzDays: true,
            defaultAzvEnabled: $defaultAzvEnabled,
            defaultRtEnabled: $defaultRtEnabled,
            defaultBuEnabled: $defaultBuEnabled,
            updateDefaultOptionalAbsences: true,
            termOrgSingular: $termOrgSingular,
            termOrgPlural: $termOrgPlural,
            termRegionSingular: $termRegionSingular,
            termRegionPlural: $termRegionPlural,
            termUnitSingular: $termUnitSingular,
            termUnitPlural: $termUnitPlural,
            updateTerminology: true,
        );
    }

    public function getId(): CarrierId
    {
        return CarrierId::fromString($this->id);
    }

    public function getIdString(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortCode(): ?string
    {
        return $this->shortCode;
    }

    public function getLoginDomainSuffix(): ?string
    {
        return $this->loginDomainSuffix;
    }

    public function getLoginDomain(): ?string
    {
        if ($this->shortCode === null) {
            return null;
        }

        return sprintf('%s.%s', $this->shortCode, $this->loginDomainSuffix ?? 'de');
    }

    public function getKioskPinRetentionDays(): ?int
    {
        return $this->kioskPinRetentionDays;
    }

    public function getAnnualSummaryCutoffMonth(): int
    {
        return $this->annualSummaryCutoffMonth;
    }

    public function getAnnualSummaryCutoffDay(): int
    {
        return $this->annualSummaryCutoffDay;
    }

    public function getAnnualSummaryCutoffDate(): AnnualCutoffDate
    {
        return new AnnualCutoffDate($this->annualSummaryCutoffMonth, $this->annualSummaryCutoffDay);
    }

    public function getSchedulePublishEmailScope(): SchedulePublishEmailScope
    {
        return $this->schedulePublishEmailScope;
    }

    public function allowFacilityScheduleEmailScopeOverride(): bool
    {
        return $this->allowFacilityScheduleEmailScopeOverride;
    }

    public function getDefaultMaxKarenzDaysPerYear(): int
    {
        return $this->defaultMaxKarenzDaysPerYear;
    }

    public function setDefaultMaxKarenzDaysPerYear(int $days, ?\DateTimeImmutable $now = null): void
    {
        $this->defaultMaxKarenzDaysPerYear = self::normalizeMaxKarenzDays($days);
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function isDefaultAzvEnabled(): bool
    {
        return $this->defaultAzvEnabled;
    }

    public function isDefaultRtEnabled(): bool
    {
        return $this->defaultRtEnabled;
    }

    public function isDefaultBuEnabled(): bool
    {
        return $this->defaultBuEnabled;
    }

    public function setDefaultOptionalAbsencesEnabled(
        bool $azvEnabled,
        bool $rtEnabled,
        bool $buEnabled,
        ?\DateTimeImmutable $now = null,
    ): void {
        $this->defaultAzvEnabled = $azvEnabled;
        $this->defaultRtEnabled = $rtEnabled;
        $this->defaultBuEnabled = $buEnabled;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function isSystemMailFallbackAllowed(): bool
    {
        return $this->allowSystemMailFallback;
    }

    public function setSystemMailFallbackAllowed(bool $allowed, ?\DateTimeImmutable $now = null): void
    {
        $this->allowSystemMailFallback = $allowed;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getTermOrgSingular(): ?string
    {
        return $this->termOrgSingular;
    }

    public function getTermOrgPlural(): ?string
    {
        return $this->termOrgPlural;
    }

    public function getTermRegionSingular(): ?string
    {
        return $this->termRegionSingular;
    }

    public function getTermRegionPlural(): ?string
    {
        return $this->termRegionPlural;
    }

    public function getTermUnitSingular(): ?string
    {
        return $this->termUnitSingular;
    }

    public function getTermUnitPlural(): ?string
    {
        return $this->termUnitPlural;
    }

    public function getTerminology(): OrganizationTerminology
    {
        return OrganizationTerminology::fromNullableOverrides(
            orgSingular: $this->termOrgSingular,
            orgPlural: $this->termOrgPlural,
            regionSingular: $this->termRegionSingular,
            regionPlural: $this->termRegionPlural,
            unitSingular: $this->termUnitSingular,
            unitPlural: $this->termUnitPlural,
        );
    }

    public function setTerminologyOverrides(
        ?string $orgSingular,
        ?string $orgPlural,
        ?string $regionSingular,
        ?string $regionPlural,
        ?string $unitSingular,
        ?string $unitPlural,
        ?\DateTimeImmutable $now = null,
    ): void {
        $this->termOrgSingular = OrganizationTerminology::normalizeTerm($orgSingular, 'Ebene 1 (Singular)');
        $this->termOrgPlural = OrganizationTerminology::normalizeTerm($orgPlural, 'Ebene 1 (Plural)');
        $this->termRegionSingular = OrganizationTerminology::normalizeTerm($regionSingular, 'Ebene 2 (Singular)');
        $this->termRegionPlural = OrganizationTerminology::normalizeTerm($regionPlural, 'Ebene 2 (Plural)');
        $this->termUnitSingular = OrganizationTerminology::normalizeTerm($unitSingular, 'Ebene 3 (Singular)');
        $this->termUnitPlural = OrganizationTerminology::normalizeTerm($unitPlural, 'Ebene 3 (Plural)');
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

    public function getLogoPlacementOrder(): BrandLogoPlacementOrder
    {
        return $this->logoPlacementOrder;
    }

    public function setLogoPlacementOrder(BrandLogoPlacementOrder $order, ?\DateTimeImmutable $now = null): void
    {
        $this->logoPlacementOrder = $order;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function isEesVisibleToCarrier(): bool
    {
        return $this->eesVisibleToCarrier;
    }

    public function isEesVisibleToRegionalLead(): bool
    {
        return $this->eesVisibleToRegionalLead;
    }

    public function isEesVisibleToFacilityLead(): bool
    {
        return $this->eesVisibleToFacilityLead;
    }

    public function updateEesVisibilityPolicy(
        bool $visibleToCarrier,
        bool $visibleToRegionalLead,
        bool $visibleToFacilityLead,
        ?\DateTimeImmutable $now = null,
    ): void {
        $this->eesVisibleToCarrier = $visibleToCarrier;
        $this->eesVisibleToRegionalLead = $visibleToRegionalLead;
        $this->eesVisibleToFacilityLead = $visibleToFacilityLead;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function rename(string $name, ?\DateTimeImmutable $now = null): void
    {
        $this->updateDetails($name, $this->shortCode, $this->loginDomainSuffix, $now);
    }

    public function setKioskPinRetentionDays(?int $kioskPinRetentionDays, ?\DateTimeImmutable $now = null): void
    {
        $this->kioskPinRetentionDays = self::normalizeKioskPinRetentionDays($kioskPinRetentionDays);
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function setAnnualSummaryCutoffDate(AnnualCutoffDate $cutoffDate, ?\DateTimeImmutable $now = null): void
    {
        $this->annualSummaryCutoffMonth = $cutoffDate->month;
        $this->annualSummaryCutoffDay = $cutoffDate->day;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function setSchedulePublishEmailPolicy(
        SchedulePublishEmailScope $scope,
        bool $allowFacilityOverride,
        ?\DateTimeImmutable $now = null,
    ): void {
        $this->schedulePublishEmailScope = $scope;
        $this->allowFacilityScheduleEmailScopeOverride = $allowFacilityOverride;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function updateDetails(
        string $name,
        ?string $shortCode = null,
        ?string $loginDomainSuffix = null,
        ?\DateTimeImmutable $now = null,
        ?int $kioskPinRetentionDays = self::DEFAULT_KIOSK_PIN_RETENTION_DAYS,
        bool $updateKioskPinRetention = false,
        ?AnnualCutoffDate $annualSummaryCutoffDate = null,
        bool $updateAnnualSummaryCutoff = false,
        ?SchedulePublishEmailScope $schedulePublishEmailScope = null,
        bool $allowFacilityScheduleEmailScopeOverride = true,
        bool $updateSchedulePublishEmailPolicy = false,
        int $defaultMaxKarenzDaysPerYear = self::DEFAULT_MAX_KARENZ_DAYS_PER_YEAR,
        bool $updateDefaultMaxKarenzDays = false,
        bool $defaultAzvEnabled = true,
        bool $defaultRtEnabled = true,
        bool $defaultBuEnabled = true,
        bool $updateDefaultOptionalAbsences = false,
        bool $allowSystemMailFallback = false,
        bool $updateAllowSystemMailFallback = false,
        ?string $termOrgSingular = null,
        ?string $termOrgPlural = null,
        ?string $termRegionSingular = null,
        ?string $termRegionPlural = null,
        ?string $termUnitSingular = null,
        ?string $termUnitPlural = null,
        bool $updateTerminology = false,
    ): void {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed) > 160) {
            throw new \InvalidArgumentException('Carrier name must be between 1 and 160 characters.');
        }

        $normalizedShortCode = self::normalizeShortCode($shortCode);
        $normalizedSuffix = self::normalizeLoginDomainSuffix($loginDomainSuffix, $normalizedShortCode);
        if ($updateKioskPinRetention) {
            $this->kioskPinRetentionDays = self::normalizeKioskPinRetentionDays($kioskPinRetentionDays);
        }
        if ($updateAnnualSummaryCutoff) {
            $effectiveCutoff = $annualSummaryCutoffDate ?? AnnualCutoffDate::calendarYear();
            $this->annualSummaryCutoffMonth = $effectiveCutoff->month;
            $this->annualSummaryCutoffDay = $effectiveCutoff->day;
        }
        if ($updateSchedulePublishEmailPolicy) {
            $this->schedulePublishEmailScope = $schedulePublishEmailScope ?? SchedulePublishEmailScope::OwnOnly;
            $this->allowFacilityScheduleEmailScopeOverride = $allowFacilityScheduleEmailScopeOverride;
        }
        if ($updateDefaultMaxKarenzDays) {
            $this->defaultMaxKarenzDaysPerYear = self::normalizeMaxKarenzDays($defaultMaxKarenzDaysPerYear);
        }
        if ($updateDefaultOptionalAbsences) {
            $this->defaultAzvEnabled = $defaultAzvEnabled;
            $this->defaultRtEnabled = $defaultRtEnabled;
            $this->defaultBuEnabled = $defaultBuEnabled;
        }
        if ($updateAllowSystemMailFallback) {
            $this->allowSystemMailFallback = $allowSystemMailFallback;
        }
        if ($updateTerminology) {
            $this->termOrgSingular = OrganizationTerminology::normalizeTerm($termOrgSingular, 'Ebene 1 (Singular)');
            $this->termOrgPlural = OrganizationTerminology::normalizeTerm($termOrgPlural, 'Ebene 1 (Plural)');
            $this->termRegionSingular = OrganizationTerminology::normalizeTerm($termRegionSingular, 'Ebene 2 (Singular)');
            $this->termRegionPlural = OrganizationTerminology::normalizeTerm($termRegionPlural, 'Ebene 2 (Plural)');
            $this->termUnitSingular = OrganizationTerminology::normalizeTerm($termUnitSingular, 'Ebene 3 (Singular)');
            $this->termUnitPlural = OrganizationTerminology::normalizeTerm($termUnitPlural, 'Ebene 3 (Plural)');
        }

        $this->name = $trimmed;
        $this->shortCode = $normalizedShortCode;
        $this->loginDomainSuffix = $normalizedSuffix;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function normalizeMaxKarenzDays(int $days): int
    {
        if ($days < self::MIN_MAX_KARENZ_DAYS_PER_YEAR || $days > self::MAX_MAX_KARENZ_DAYS_PER_YEAR) {
            throw new \InvalidArgumentException(sprintf('Die maximale Anzahl an Karenztagen pro Jahr muss zwischen %d und %d liegen.', self::MIN_MAX_KARENZ_DAYS_PER_YEAR, self::MAX_MAX_KARENZ_DAYS_PER_YEAR));
        }

        return $days;
    }

    public static function normalizeKioskPinRetentionDays(?int $days): ?int
    {
        if ($days === null) {
            return null;
        }

        if ($days < self::MIN_KIOSK_PIN_RETENTION_DAYS || $days > self::MAX_KIOSK_PIN_RETENTION_DAYS) {
            throw new \InvalidArgumentException(sprintf('Die Speicherdauer fuer Kiosk-PIN-Karten muss zwischen %d und %d Tagen liegen (oder unbegrenzt sein).', self::MIN_KIOSK_PIN_RETENTION_DAYS, self::MAX_KIOSK_PIN_RETENTION_DAYS));
        }

        return $days;
    }

    public static function normalizeShortCode(?string $shortCode): ?string
    {
        if ($shortCode === null) {
            return null;
        }

        $normalized = strtolower(trim($shortCode));
        if ($normalized === '') {
            return null;
        }

        if (mb_strlen($normalized) < 2 || mb_strlen($normalized) > 20 || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,18}[a-z0-9])?$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Traegerkuerzel muss 2 bis 20 Zeichen lang sein und darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten.');
        }

        return $normalized;
    }

    public static function normalizeLoginDomainSuffix(?string $suffix, ?string $normalizedShortCode): ?string
    {
        if ($suffix === null) {
            return $normalizedShortCode !== null ? 'de' : null;
        }

        $normalized = ltrim(strtolower(trim($suffix)), '.');
        if ($normalized === '') {
            return $normalizedShortCode !== null ? 'de' : null;
        }

        if (preg_match('/^[a-z]{2,10}$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Domain-Endung muss aus 2 bis 10 Buchstaben bestehen (z. B. "de", "org", "local").');
        }

        return $normalized;
    }
}
