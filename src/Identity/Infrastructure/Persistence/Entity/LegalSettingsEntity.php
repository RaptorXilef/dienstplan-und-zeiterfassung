<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'legal_settings')]
class LegalSettingsEntity
{
    public const string SINGLETON_ID = 'default';
    public const string DEFAULT_COUNTRY = 'Deutschland';
    public const string DEFAULT_HOSTING_PROVIDER_NAME = '[Hosting-Anbieter eintragen]';
    public const string DEFAULT_HOSTING_PROVIDER_DETAILS = '[Name, Anschrift und Standort des Hosting-Anbieters sowie Hinweis zur Auftragsverarbeitung gemaess Art. 28 DSGVO im Superadmin-Bereich unter /admin/legal eintragen]';
    public const string DEFAULT_RETENTION_WORK_TIME_NOTE = 'Personenbezogene Beschaeftigten-, Dienstplan- und Arbeitszeitdaten werden gemaess dem Grundsatz der Speicherbegrenzung (Art. 5 Abs. 1 lit. e DSGVO) nur so lange gespeichert, wie dies fuer die Durchfuehrung des Beschaeftigungsverhaeltnisses und zur Erfuellung gesetzlicher Aufbewahrungspflichten erforderlich ist. Nach Sec. 16 Abs. 2 ArbZG werden Arbeitszeitnachweise ueber die werktaegliche Arbeitszeit hinaus mindestens 2 Jahre aufbewahrt; fuer steuer-, handels- oder sozialversicherungsrechtlich relevante Lohn- und Abrechnungsunterlagen koennen laengere gesetzliche Aufbewahrungsfristen (in der Regel 6 bis 10 Jahre) gelten. Nach Ablauf der jeweiligen Fristen werden die Daten intern geloescht oder anonymisiert.';

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $id;

    #[ORM\Column(name: 'organization_name', type: Types::STRING, length: 200, options: ['default' => ''])]
    private string $organizationName = '';

    #[ORM\Column(name: 'street_address', type: Types::STRING, length: 200, options: ['default' => ''])]
    private string $streetAddress = '';

    #[ORM\Column(name: 'postal_code_city', type: Types::STRING, length: 200, options: ['default' => ''])]
    private string $postalCodeCity = '';

    #[ORM\Column(name: 'country', type: Types::STRING, length: 100, options: ['default' => self::DEFAULT_COUNTRY])]
    private string $country = self::DEFAULT_COUNTRY;

    #[ORM\Column(name: 'authorized_representative', type: Types::STRING, length: 200, options: ['default' => ''])]
    private string $authorizedRepresentative = '';

    #[ORM\Column(name: 'contact_email', type: Types::STRING, length: 254, options: ['default' => ''])]
    private string $contactEmail = '';

    #[ORM\Column(name: 'contact_phone', type: Types::STRING, length: 60, options: ['default' => ''])]
    private string $contactPhone = '';

    #[ORM\Column(name: 'registry_info', type: Types::TEXT, nullable: true)]
    private ?string $registryInfo = null;

    #[ORM\Column(name: 'data_protection_officer_contact', type: Types::TEXT, nullable: true)]
    private ?string $dataProtectionOfficerContact = null;

    #[ORM\Column(name: 'hosting_provider_name', type: Types::STRING, length: 200, options: ['default' => self::DEFAULT_HOSTING_PROVIDER_NAME])]
    private string $hostingProviderName = self::DEFAULT_HOSTING_PROVIDER_NAME;

    #[ORM\Column(name: 'hosting_provider_details', type: Types::TEXT)]
    private string $hostingProviderDetails = self::DEFAULT_HOSTING_PROVIDER_DETAILS;

    #[ORM\Column(name: 'retention_work_time_note', type: Types::TEXT)]
    private string $retentionWorkTimeNote = self::DEFAULT_RETENTION_WORK_TIME_NOTE;

    #[ORM\Column(name: 'additional_impressum_note', type: Types::TEXT, nullable: true)]
    private ?string $additionalImpressumNote = null;

    #[ORM\Column(name: 'additional_privacy_note', type: Types::TEXT, nullable: true)]
    private ?string $additionalPrivacyNote = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(?\DateTimeImmutable $updatedAt = null)
    {
        $this->id = self::SINGLETON_ID;
        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now');
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getOrganizationName(): string
    {
        return $this->organizationName;
    }

    public function getStreetAddress(): string
    {
        return $this->streetAddress;
    }

    public function getPostalCodeCity(): string
    {
        return $this->postalCodeCity;
    }

    public function getCountry(): string
    {
        return $this->country !== '' ? $this->country : self::DEFAULT_COUNTRY;
    }

    public function getAuthorizedRepresentative(): string
    {
        return $this->authorizedRepresentative;
    }

    public function getContactEmail(): string
    {
        return $this->contactEmail;
    }

    public function getContactPhone(): string
    {
        return $this->contactPhone;
    }

    public function getRegistryInfo(): ?string
    {
        return $this->registryInfo;
    }

    public function getDataProtectionOfficerContact(): ?string
    {
        return $this->dataProtectionOfficerContact;
    }

    public function getHostingProviderName(): string
    {
        return $this->hostingProviderName !== '' ? $this->hostingProviderName : self::DEFAULT_HOSTING_PROVIDER_NAME;
    }

    public function getHostingProviderDetails(): string
    {
        $details = trim($this->hostingProviderDetails);

        return $details !== '' ? $details : self::DEFAULT_HOSTING_PROVIDER_DETAILS;
    }

    public function getRetentionWorkTimeNote(): string
    {
        $note = trim($this->retentionWorkTimeNote);

        return $note !== '' ? $note : self::DEFAULT_RETENTION_WORK_TIME_NOTE;
    }

    public function getAdditionalImpressumNote(): ?string
    {
        return $this->additionalImpressumNote;
    }

    public function getAdditionalPrivacyNote(): ?string
    {
        return $this->additionalPrivacyNote;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function isOperatorConfigured(): bool
    {
        return $this->organizationName !== ''
            && $this->streetAddress !== ''
            && $this->postalCodeCity !== ''
            && $this->contactEmail !== '';
    }

    public function update(
        string $organizationName,
        string $streetAddress,
        string $postalCodeCity,
        string $country,
        string $authorizedRepresentative,
        string $contactEmail,
        string $contactPhone,
        ?string $registryInfo,
        ?string $dataProtectionOfficerContact,
        string $hostingProviderName,
        string $hostingProviderDetails,
        string $retentionWorkTimeNote,
        ?string $additionalImpressumNote,
        ?string $additionalPrivacyNote,
        \DateTimeImmutable $updatedAt,
    ): void {
        $this->organizationName = self::normalizeLine($organizationName, 200);
        $this->streetAddress = self::normalizeLine($streetAddress, 200);
        $this->postalCodeCity = self::normalizeLine($postalCodeCity, 200);
        $normalizedCountry = self::normalizeLine($country, 100);
        $this->country = $normalizedCountry !== '' ? $normalizedCountry : self::DEFAULT_COUNTRY;
        $this->authorizedRepresentative = self::normalizeLine($authorizedRepresentative, 200);
        $this->contactEmail = self::normalizeLine($contactEmail, 254);
        $this->contactPhone = self::normalizeLine($contactPhone, 60);
        $this->registryInfo = self::normalizeOptionalText($registryInfo, 2000);
        $this->dataProtectionOfficerContact = self::normalizeOptionalText($dataProtectionOfficerContact, 2000);

        $normalizedHostName = self::normalizeLine($hostingProviderName, 200);
        $this->hostingProviderName = $normalizedHostName !== '' ? $normalizedHostName : self::DEFAULT_HOSTING_PROVIDER_NAME;

        $normalizedHostDetails = self::normalizeOptionalText($hostingProviderDetails, 2000);
        $this->hostingProviderDetails = $normalizedHostDetails ?? self::DEFAULT_HOSTING_PROVIDER_DETAILS;

        $normalizedRetention = self::normalizeOptionalText($retentionWorkTimeNote, 4000);
        $this->retentionWorkTimeNote = $normalizedRetention ?? self::DEFAULT_RETENTION_WORK_TIME_NOTE;

        $this->additionalImpressumNote = self::normalizeOptionalText($additionalImpressumNote, 4000);
        $this->additionalPrivacyNote = self::normalizeOptionalText($additionalPrivacyNote, 6000);
        $this->updatedAt = $updatedAt;
    }

    private static function normalizeLine(string $value, int $maxLength): string
    {
        return mb_substr(trim($value), 0, $maxLength);
    }

    private static function normalizeOptionalText(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", trim($value));
        if ($normalized === '') {
            return null;
        }

        return mb_substr($normalized, 0, $maxLength);
    }
}
