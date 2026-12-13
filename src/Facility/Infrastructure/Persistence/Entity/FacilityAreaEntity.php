<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\AreaId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'facility_area')]
#[ORM\Index(name: 'idx_facility_area_facility_sort', columns: ['facility_id', 'sort_order'])]
class FacilityAreaEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: FacilityEntity::class, inversedBy: 'areas')]
    #[ORM\JoinColumn(name: 'facility_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FacilityEntity $facility;

    #[ORM\Column(type: Types::STRING, length: 120)]
    private string $name;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER)]
    private int $sortOrder;

    public function __construct(
        AreaId $id,
        FacilityEntity $facility,
        string $name,
        int $sortOrder = 0,
    ) {
        $this->id = $id->toString();
        $this->facility = $facility;
        $this->rename($name);
        $this->changeSortOrder($sortOrder);
    }

    public function getId(): AreaId
    {
        return AreaId::fromString($this->id);
    }

    public function getIdString(): string
    {
        return $this->id;
    }

    public function getFacility(): FacilityEntity
    {
        return $this->facility;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function rename(string $name): void
    {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed) > 120) {
            throw new \InvalidArgumentException('Area name must be between 1 and 120 characters.');
        }

        $this->name = $trimmed;
    }

    public function changeSortOrder(int $sortOrder): void
    {
        if ($sortOrder < 0) {
            throw new \InvalidArgumentException(sprintf('Area sort order must be >= 0, got %d.', $sortOrder));
        }

        $this->sortOrder = $sortOrder;
    }
}
