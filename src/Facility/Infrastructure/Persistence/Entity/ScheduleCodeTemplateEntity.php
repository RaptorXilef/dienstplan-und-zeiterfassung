<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'schedule_code_templates')]
#[ORM\Index(name: 'idx_schedule_code_templates_carrier', columns: ['carrier_id'])]
#[ORM\Index(name: 'idx_schedule_code_templates_facility', columns: ['facility_id'])]
#[ORM\UniqueConstraint(name: 'uniq_schedule_code_carrier_norm', columns: ['carrier_id', 'normalized_code'])]
#[ORM\UniqueConstraint(name: 'uniq_schedule_code_facility_norm', columns: ['facility_id', 'normalized_code'])]
class ScheduleCodeTemplateEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'carrier_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $carrierId;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $facilityId;

    #[ORM\Column(name: 'code', type: Types::STRING, length: 32)]
    private string $code;

    #[ORM\Column(name: 'normalized_code', type: Types::STRING, length: 64)]
    private string $normalizedCode;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'aliases_json', type: Types::JSON)]
    private array $aliasesJson = [];

    #[ORM\Column(name: 'full_name', type: Types::STRING, length: 100)]
    private string $fullName;

    #[ORM\Column(name: 'effect', type: Types::STRING, length: 32, enumType: ScheduleCodeEffect::class)]
    private ScheduleCodeEffect $effect;

    #[ORM\Column(name: 'counter', type: Types::STRING, length: 32, enumType: ScheduleCodeCounter::class)]
    private ScheduleCodeCounter $counter;

    #[ORM\Column(name: 'counter_delta', type: Types::FLOAT)]
    private float $counterDelta;

    #[ORM\Column(name: 'absence_fraction', type: Types::FLOAT)]
    private float $absenceFraction;

    #[ORM\Column(name: 'is_sensitive', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isSensitive = false;

    #[ORM\Column(name: 'text_color_hex', type: Types::STRING, length: 7, nullable: true)]
    private ?string $textColorHex = null;

    #[ORM\Column(name: 'badge_background_hex', type: Types::STRING, length: 7, nullable: true)]
    private ?string $badgeBackgroundHex = null;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER, options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(name: 'is_active', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(name: 'requestable_on_absence_hub', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $requestableOnAbsenceHub = false;

    #[ORM\Column(name: 'show_in_annual_summary', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $showInAnnualSummary = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<string> $aliases
     */
    public function __construct(
        string $id,
        ?CarrierId $carrierId,
        ?FacilityId $facilityId,
        string $code,
        string $fullName,
        ScheduleCodeEffect $effect,
        ScheduleCodeCounter $counter = ScheduleCodeCounter::None,
        float $counterDelta = 0.0,
        float $absenceFraction = 0.0,
        bool $isSensitive = false,
        ?string $textColorHex = null,
        ?string $badgeBackgroundHex = null,
        array $aliases = [],
        int $sortOrder = 0,
        bool $isActive = true,
        ?\DateTimeImmutable $now = null,
        bool $requestableOnAbsenceHub = false,
        bool $showInAnnualSummary = false,
    ) {
        if (($carrierId === null) === ($facilityId === null)) {
            throw new \InvalidArgumentException('Eine Notiz-/Code-Vorlage muss genau einem Traeger oder genau einer Einrichtung zugeordnet sein.');
        }

        $this->id = $id;
        $this->carrierId = $carrierId?->toString();
        $this->facilityId = $facilityId?->toString();
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;

        $this->update(
            code: $code,
            fullName: $fullName,
            effect: $effect,
            counter: $counter,
            counterDelta: $counterDelta,
            absenceFraction: $absenceFraction,
            isSensitive: $isSensitive,
            textColorHex: $textColorHex,
            badgeBackgroundHex: $badgeBackgroundHex,
            aliases: $aliases,
            sortOrder: $sortOrder,
            isActive: $isActive,
            now: $timestamp,
            requestableOnAbsenceHub: $requestableOnAbsenceHub,
            showInAnnualSummary: $showInAnnualSummary,
        );
    }

    /**
     * @param list<string> $aliases
     */
    public function update(
        string $code,
        string $fullName,
        ScheduleCodeEffect $effect,
        ScheduleCodeCounter $counter,
        float $counterDelta,
        float $absenceFraction,
        bool $isSensitive,
        ?string $textColorHex,
        ?string $badgeBackgroundHex,
        array $aliases,
        int $sortOrder = 0,
        bool $isActive = true,
        ?\DateTimeImmutable $now = null,
        bool $requestableOnAbsenceHub = false,
        bool $showInAnnualSummary = false,
    ): void {
        // Validate through immutable domain value object
        $validated = new ScheduleCodeDefinition(
            id: $this->id,
            code: $code,
            fullName: $fullName,
            effect: $effect,
            counter: $counter,
            counterDelta: $counterDelta,
            absenceFraction: $absenceFraction,
            isSensitive: $isSensitive,
            textColorHex: $textColorHex,
            badgeBackgroundHex: $badgeBackgroundHex,
            origin: $this->getOrigin(),
            sortOrder: $sortOrder,
            isActive: $isActive,
            aliases: $aliases,
            requestableOnAbsenceHub: $requestableOnAbsenceHub,
            showInAnnualSummary: $showInAnnualSummary,
        );

        $this->code = $validated->code;
        $this->normalizedCode = $validated->normalizedCode();
        $this->aliasesJson = $validated->aliases;
        $this->fullName = $validated->fullName;
        $this->effect = $validated->effect;
        $this->counter = $validated->counter;
        $this->counterDelta = $validated->counterDelta;
        $this->absenceFraction = $validated->absenceFraction;
        $this->isSensitive = $validated->isSensitive;
        $this->textColorHex = $validated->textColorHex;
        $this->badgeBackgroundHex = $validated->badgeBackgroundHex;
        $this->sortOrder = $validated->sortOrder;
        $this->isActive = $validated->isActive;
        $this->requestableOnAbsenceHub = $validated->requestableOnAbsenceHub;
        $this->showInAnnualSummary = $validated->showInAnnualSummary;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCarrierId(): ?CarrierId
    {
        return $this->carrierId !== null ? CarrierId::fromString($this->carrierId) : null;
    }

    public function getCarrierIdString(): ?string
    {
        return $this->carrierId;
    }

    public function getFacilityId(): ?FacilityId
    {
        return $this->facilityId !== null ? FacilityId::fromString($this->facilityId) : null;
    }

    public function getFacilityIdString(): ?string
    {
        return $this->facilityId;
    }

    public function getOrigin(): ScheduleCodeOrigin
    {
        return $this->carrierId !== null
            ? ScheduleCodeOrigin::Carrier
            : ScheduleCodeOrigin::Facility;
    }

    public function isCarrierOwned(): bool
    {
        return $this->carrierId !== null;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getNormalizedCode(): string
    {
        return $this->normalizedCode;
    }

    /**
     * @return list<string>
     */
    public function getAliases(): array
    {
        return $this->aliasesJson;
    }

    public function getFullName(): string
    {
        return $this->fullName;
    }

    public function getEffect(): ScheduleCodeEffect
    {
        return $this->effect;
    }

    public function getCounter(): ScheduleCodeCounter
    {
        return $this->counter;
    }

    public function getCounterDelta(): float
    {
        return $this->counterDelta;
    }

    public function getAbsenceFraction(): float
    {
        return $this->absenceFraction;
    }

    public function isSensitive(): bool
    {
        return $this->isSensitive;
    }

    public function getTextColorHex(): ?string
    {
        return $this->textColorHex;
    }

    public function getBadgeBackgroundHex(): ?string
    {
        return $this->badgeBackgroundHex;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isRequestableOnAbsenceHub(): bool
    {
        return $this->requestableOnAbsenceHub;
    }

    public function showInAnnualSummary(): bool
    {
        return $this->showInAnnualSummary;
    }

    public function setActive(bool $isActive, ?\DateTimeImmutable $now = null): void
    {
        $this->isActive = $isActive;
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

    public function toDefinition(): ScheduleCodeDefinition
    {
        return new ScheduleCodeDefinition(
            id: $this->id,
            code: $this->code,
            fullName: $this->fullName,
            effect: $this->effect,
            counter: $this->counter,
            counterDelta: $this->counterDelta,
            absenceFraction: $this->absenceFraction,
            isSensitive: $this->isSensitive,
            textColorHex: $this->textColorHex,
            badgeBackgroundHex: $this->badgeBackgroundHex,
            origin: $this->getOrigin(),
            sortOrder: $this->sortOrder,
            isActive: $this->isActive,
            aliases: $this->aliasesJson,
            requestableOnAbsenceHub: $this->requestableOnAbsenceHub,
            showInAnnualSummary: $this->showInAnnualSummary,
        );
    }
}
