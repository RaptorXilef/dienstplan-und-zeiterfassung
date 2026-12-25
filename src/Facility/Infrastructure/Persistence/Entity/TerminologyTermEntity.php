<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\Contracts\Facility\OrganizationTerminology;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'terminology_terms')]
#[ORM\UniqueConstraint(name: 'uniq_terminology_terms_level_singular', columns: ['level', 'singular'])]
#[ORM\Index(name: 'idx_terminology_terms_level_sort', columns: ['level', 'sort_order', 'singular'])]
class TerminologyTermEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $level;

    #[ORM\Column(type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $singular;

    #[ORM\Column(type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $plural;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER, options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(name: 'is_protected', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isProtected = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        int $level,
        string $singular,
        string $plural,
        int $sortOrder = 0,
        bool $isProtected = false,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->id = $id;
        $this->level = self::validateLevel($level);
        $this->isProtected = $isProtected;
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;

        $this->updateDetails($singular, $plural, $sortOrder, $timestamp);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getLevel(): int
    {
        return $this->level;
    }

    public function getSingular(): string
    {
        return $this->singular;
    }

    public function getPlural(): string
    {
        return $this->plural;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function isProtected(): bool
    {
        return $this->isProtected;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function updateDetails(
        string $singular,
        string $plural,
        int $sortOrder = 0,
        ?\DateTimeImmutable $now = null,
    ): void {
        if ($sortOrder < 0 || $sortOrder > 9999) {
            throw new \InvalidArgumentException('Die Sortierreihenfolge muss zwischen 0 und 9999 liegen.');
        }

        $this->singular = OrganizationTerminology::requireTerm($singular, 'Singular-Begriff');
        $this->plural = OrganizationTerminology::requireTerm($plural, 'Plural-Begriff');
        $this->sortOrder = $sortOrder;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function validateLevel(int $level): int
    {
        if (!in_array($level, [OrganizationTerminology::LEVEL_ORG, OrganizationTerminology::LEVEL_REGION, OrganizationTerminology::LEVEL_UNIT], true)) {
            throw new \InvalidArgumentException('Die Ebene muss 1 (Organisation), 2 (Region) oder 3 (Einheit/Standort) sein.');
        }

        return $level;
    }
}
