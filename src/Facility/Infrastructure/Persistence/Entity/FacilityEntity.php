<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Facility\Application\KeywordColorDefaults;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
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
class FacilityEntity
{
    public const int MIN_PLANNING_YEAR = 2000;
    public const int MAX_PLANNING_YEAR = 2100;
    public const int MIN_DETAIL_LEVEL = 1;
    public const int MAX_DETAIL_LEVEL = 6;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: 160)]
    private string $name;

    #[ORM\Column(name: 'carrier_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $carrierId = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: FacilityType::class)]
    private FacilityType $type;

    #[ORM\Column(name: 'planning_year', type: Types::SMALLINT)]
    private int $planningYear;

    #[ORM\Column(name: 'storage_mode', type: Types::STRING, length: 32, enumType: FacilityStorageMode::class)]
    private FacilityStorageMode $storageMode;

    #[ORM\Column(name: 'break_calculation_mode', type: Types::STRING, length: 32)]
    private string $breakCalculationMode;

    #[ORM\Column(name: 'default_view_detail_level', type: Types::SMALLINT)]
    private int $defaultViewDetailLevel;

    /**
     * @var list<KeywordColorGroup>
     */
    #[ORM\Column(name: 'keyword_color_groups', type: Types::JSON)]
    private array $keywordColorGroups;

    #[ORM\Column(name: 'time_tracking_enabled', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $timeTrackingEnabled = false;

    #[ORM\Column(name: 'overtime_calculation_source', type: Types::STRING, length: 32, enumType: OvertimeCalculationSource::class, options: ['default' => 'schedule'])]
    private OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::Schedule;

    #[ORM\Column(name: 'auto_approve_hourly_overtime_reduction', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $autoApproveHourlyOvertimeReduction = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @var Collection<int, FacilityAreaEntity>
     */
    #[ORM\OneToMany(targetEntity: FacilityAreaEntity::class, mappedBy: 'facility', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['sortOrder' => 'ASC', 'name' => 'ASC'])]
    private Collection $areas;

    /**
     * @param list<KeywordColorGroup>|null $keywordColorGroups
     */
    public function __construct(
        FacilityId $id,
        string $name,
        FacilityType $type,
        int $planningYear,
        FacilityStorageMode $storageMode = FacilityStorageMode::Database,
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

        $this->storageMode = $storageMode;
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
        $this->carrierId = $carrierId?->toString();
        $this->touch($now);
    }

    public function getType(): FacilityType
    {
        return $this->type;
    }

    public function getPlanningYear(): int
    {
        return $this->planningYear;
    }

    public function getStorageMode(): FacilityStorageMode
    {
        return $this->storageMode;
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

    public function isTimeTrackingEnabled(): bool
    {
        return $this->timeTrackingEnabled;
    }

    public function getOvertimeCalculationSource(): OvertimeCalculationSource
    {
        return $this->overtimeCalculationSource;
    }

    public function isAutoApproveHourlyOvertimeReduction(): bool
    {
        return $this->autoApproveHourlyOvertimeReduction;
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
        FacilityType $type,
        int $planningYear,
        string $breakCalculationMode,
        int $defaultViewDetailLevel,
        ?array $keywordColorGroups = null,
        ?\DateTimeImmutable $now = null,
        bool $timeTrackingEnabled = false,
        OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::Schedule,
        bool $autoApproveHourlyOvertimeReduction = false,
    ): void {
        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 160) {
            throw new \InvalidArgumentException('Facility name must be between 1 and 160 characters.');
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

        if ($timeTrackingEnabled && $this->storageMode === FacilityStorageMode::FileZip) {
            throw new \InvalidArgumentException('Die Live-Stempeluhr erfordert den Datenbank-Modus und kann im Datei-/ZIP-Modus nicht aktiviert werden.');
        }

        if ($autoApproveHourlyOvertimeReduction && $this->storageMode === FacilityStorageMode::FileZip) {
            throw new \InvalidArgumentException('Die automatische Genehmigung fuer stundenweisen Mehrzeitabbau erfordert den Datenbank-Modus.');
        }

        $this->name = $trimmedName;
        $this->type = $type;
        $this->planningYear = $planningYear;
        $this->breakCalculationMode = $breakCalculationMode;
        $this->defaultViewDetailLevel = $defaultViewDetailLevel;
        $this->timeTrackingEnabled = $timeTrackingEnabled;
        $this->overtimeCalculationSource = $timeTrackingEnabled
            ? $overtimeCalculationSource
            : OvertimeCalculationSource::Schedule;
        $this->autoApproveHourlyOvertimeReduction = $autoApproveHourlyOvertimeReduction;

        if ($keywordColorGroups !== null) {
            $this->keywordColorGroups = KeywordColorDefaults::normalize($keywordColorGroups);
        }

        $this->touch($now);
    }

    public function switchStorageMode(FacilityStorageMode $storageMode, ?\DateTimeImmutable $now = null): void
    {
        $this->storageMode = $storageMode;
        if ($storageMode === FacilityStorageMode::FileZip) {
            $this->timeTrackingEnabled = false;
            $this->overtimeCalculationSource = OvertimeCalculationSource::Schedule;
            $this->autoApproveHourlyOvertimeReduction = false;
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
