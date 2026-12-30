<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Entity;

use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'absence_quota_rules')]
#[ORM\Index(name: 'idx_absence_quota_facility', columns: ['facility_id'])]
#[ORM\Index(name: 'idx_absence_quota_facility_dates', columns: ['facility_id', 'start_date', 'end_date'])]
#[ORM\Index(name: 'idx_absence_quota_facility_scope_area', columns: ['facility_id', 'scope', 'target_area_id'])]
class AbsenceQuotaRuleEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'name', type: Types::STRING, length: 160)]
    private string $name;

    #[ORM\Column(name: 'scope', type: Types::STRING, length: 24, options: ['default' => QuotaRuleDefinition::SCOPE_LEGACY_COMBINED])]
    private string $scope = QuotaRuleDefinition::SCOPE_LEGACY_COMBINED;

    #[ORM\Column(name: 'target_area_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $targetAreaId = null;

    #[ORM\Column(name: 'start_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startDate;

    #[ORM\Column(name: 'end_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endDate;

    #[ORM\Column(name: 'max_per_area', type: Types::INTEGER, nullable: true)]
    private ?int $maxPerArea;

    #[ORM\Column(name: 'max_per_facility', type: Types::INTEGER, nullable: true)]
    private ?int $maxPerFacility;

    #[ORM\Column(name: 'is_active', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $isActive;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        string $name,
        ?\DateTimeImmutable $startDate,
        ?\DateTimeImmutable $endDate,
        ?int $maxPerArea,
        ?int $maxPerFacility,
        bool $isActive = true,
        ?\DateTimeImmutable $createdAt = null,
        string $scope = QuotaRuleDefinition::SCOPE_LEGACY_COMBINED,
        ?string $targetAreaId = null,
    ) {
        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->update($name, $startDate, $endDate, $maxPerArea, $maxPerFacility, $isActive, $scope, $targetAreaId);
    }

    public function update(
        string $name,
        ?\DateTimeImmutable $startDate,
        ?\DateTimeImmutable $endDate,
        ?int $maxPerArea,
        ?int $maxPerFacility,
        bool $isActive,
        string $scope = QuotaRuleDefinition::SCOPE_LEGACY_COMBINED,
        ?string $targetAreaId = null,
    ): void {
        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 160) {
            throw new \InvalidArgumentException('Der Name der Kontingent-Regel muss zwischen 1 und 160 Zeichen lang sein.');
        }

        if (($startDate === null) !== ($endDate === null)) {
            throw new \InvalidArgumentException('Fuer eine Zeitraum-Regel muessen Start- und Enddatum gemeinsam angegeben werden.');
        }

        $normalizedStart = $startDate?->setTime(0, 0, 0);
        $normalizedEnd = $endDate?->setTime(0, 0, 0);

        if ($normalizedStart !== null && $normalizedEnd !== null && $normalizedEnd < $normalizedStart) {
            throw new \InvalidArgumentException('Das Enddatum der Kontingent-Regel darf nicht vor dem Startdatum liegen.');
        }

        $normalizedTargetArea = $targetAreaId !== null && trim($targetAreaId) !== '' ? trim($targetAreaId) : null;

        // Reuse domain invariants so entity and domain model can never drift.
        new QuotaRuleDefinition(
            id: $this->id,
            name: $trimmedName,
            startDateIso: $normalizedStart?->format('Y-m-d'),
            endDateIso: $normalizedEnd?->format('Y-m-d'),
            maxPerArea: $maxPerArea,
            maxPerFacility: $maxPerFacility,
            isActive: $isActive,
            scope: $scope,
            targetAreaId: $normalizedTargetArea,
        );

        $this->name = $trimmedName;
        $this->scope = $scope;
        $this->targetAreaId = $normalizedTargetArea;
        $this->startDate = $normalizedStart;
        $this->endDate = $normalizedEnd;
        $this->maxPerArea = $maxPerArea;
        $this->maxPerFacility = $maxPerFacility;
        $this->isActive = $isActive;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->facilityId);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getTargetAreaId(): ?string
    {
        return $this->targetAreaId;
    }

    public function getStartDate(): ?\DateTimeImmutable
    {
        return $this->startDate;
    }

    public function getEndDate(): ?\DateTimeImmutable
    {
        return $this->endDate;
    }

    public function getStartDateIso(): ?string
    {
        return $this->startDate?->format('Y-m-d');
    }

    public function getEndDateIso(): ?string
    {
        return $this->endDate?->format('Y-m-d');
    }

    public function isDefaultRule(): bool
    {
        return $this->startDate === null && $this->endDate === null;
    }

    public function getMaxPerArea(): ?int
    {
        return $this->maxPerArea;
    }

    public function getMaxPerFacility(): ?int
    {
        return $this->maxPerFacility;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function toDefinition(): QuotaRuleDefinition
    {
        return new QuotaRuleDefinition(
            id: $this->id,
            name: $this->name,
            startDateIso: $this->getStartDateIso(),
            endDateIso: $this->getEndDateIso(),
            maxPerArea: $this->maxPerArea,
            maxPerFacility: $this->maxPerFacility,
            isActive: $this->isActive,
            scope: $this->scope,
            targetAreaId: $this->targetAreaId,
        );
    }
}
