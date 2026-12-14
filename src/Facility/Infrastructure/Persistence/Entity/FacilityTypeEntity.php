<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'facility_types')]
#[ORM\UniqueConstraint(name: 'uniq_facility_types_code', columns: ['code'])]
#[ORM\Index(name: 'idx_facility_types_sort', columns: ['sort_order', 'name'])]
class FacilityTypeEntity
{
    public const int MAX_CODE_LENGTH = 64;
    public const int MAX_NAME_LENGTH = 120;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: self::MAX_CODE_LENGTH)]
    private string $code;

    #[ORM\Column(type: Types::STRING, length: self::MAX_NAME_LENGTH)]
    private string $name;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER)]
    private int $sortOrder;

    #[ORM\Column(name: 'is_default', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isDefault;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        string $code,
        string $name,
        int $sortOrder = 0,
        bool $isDefault = false,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->id = $id;
        $this->code = self::normalizeCode($code);
        $this->isDefault = $isDefault;
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;

        $this->updateDetails($name, $sortOrder, $timestamp);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function updateDetails(string $name, int $sortOrder, ?\DateTimeImmutable $now = null): void
    {
        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Der Name des Einrichtungstyps muss zwischen 1 und %d Zeichen lang sein.', self::MAX_NAME_LENGTH));
        }

        if ($sortOrder < 0 || $sortOrder > 9999) {
            throw new \InvalidArgumentException('Die Sortierreihenfolge muss zwischen 0 und 9999 liegen.');
        }

        $this->name = $trimmedName;
        $this->sortOrder = $sortOrder;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function markAsDefault(bool $isDefault, ?\DateTimeImmutable $now = null): void
    {
        $this->isDefault = $isDefault;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function normalizeCode(string $code): string
    {
        $normalized = strtolower(trim($code));
        if ($normalized === '' || mb_strlen($normalized) > self::MAX_CODE_LENGTH || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Der Code des Einrichtungstyps darf nur Kleinbuchstaben, Ziffern, Bindestriche und Unterstriche enthalten (max. 64 Zeichen).');
        }

        return $normalized;
    }

    public static function generateCodeFromName(string $name): string
    {
        $lower = mb_strtolower(trim($name));
        $transliterated = str_replace(
            ['ä', 'ö', 'ü', 'ß'],
            ['ae', 'oe', 'ue', 'ss'],
            $lower,
        );
        $slug = preg_replace('/[^a-z0-9]+/', '-', $transliterated) ?? '';
        $slug = trim($slug, '-_');
        if (mb_strlen($slug) > self::MAX_CODE_LENGTH) {
            $slug = rtrim(substr($slug, 0, self::MAX_CODE_LENGTH), '-_');
        }

        return self::normalizeCode($slug);
    }
}
