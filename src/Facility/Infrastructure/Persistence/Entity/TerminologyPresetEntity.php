<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\Contracts\Facility\OrganizationTerminology;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'terminology_presets')]
#[ORM\UniqueConstraint(name: 'uniq_terminology_presets_code', columns: ['code'])]
#[ORM\Index(name: 'idx_terminology_presets_sort', columns: ['sort_order', 'label'])]
class TerminologyPresetEntity
{
    public const int MAX_CODE_LENGTH = 64;
    public const int MAX_LABEL_LENGTH = 120;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: self::MAX_CODE_LENGTH)]
    private string $code;

    #[ORM\Column(type: Types::STRING, length: self::MAX_LABEL_LENGTH)]
    private string $label;

    #[ORM\Column(name: 'org_singular', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $orgSingular;

    #[ORM\Column(name: 'org_plural', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $orgPlural;

    #[ORM\Column(name: 'region_singular', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $regionSingular;

    #[ORM\Column(name: 'region_plural', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $regionPlural;

    #[ORM\Column(name: 'unit_singular', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $unitSingular;

    #[ORM\Column(name: 'unit_plural', type: Types::STRING, length: OrganizationTerminology::MAX_TERM_LENGTH)]
    private string $unitPlural;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER, options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(name: 'is_system_default', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isSystemDefault = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        string $code,
        string $label,
        string $orgSingular,
        string $orgPlural,
        string $regionSingular,
        string $regionPlural,
        string $unitSingular,
        string $unitPlural,
        int $sortOrder = 0,
        bool $isSystemDefault = false,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->id = $id;
        $this->code = self::normalizeCode($code);
        $this->isSystemDefault = $isSystemDefault;
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;

        $this->updateDetails(
            label: $label,
            orgSingular: $orgSingular,
            orgPlural: $orgPlural,
            regionSingular: $regionSingular,
            regionPlural: $regionPlural,
            unitSingular: $unitSingular,
            unitPlural: $unitPlural,
            sortOrder: $sortOrder,
            now: $timestamp,
        );
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getOrgSingular(): string
    {
        return $this->orgSingular;
    }

    public function getOrgPlural(): string
    {
        return $this->orgPlural;
    }

    public function getRegionSingular(): string
    {
        return $this->regionSingular;
    }

    public function getRegionPlural(): string
    {
        return $this->regionPlural;
    }

    public function getUnitSingular(): string
    {
        return $this->unitSingular;
    }

    public function getUnitPlural(): string
    {
        return $this->unitPlural;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function isSystemDefault(): bool
    {
        return $this->isSystemDefault;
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
        string $label,
        string $orgSingular,
        string $orgPlural,
        string $regionSingular,
        string $regionPlural,
        string $unitSingular,
        string $unitPlural,
        int $sortOrder = 0,
        ?\DateTimeImmutable $now = null,
    ): void {
        $normalizedLabel = self::normalizeLabel($label);
        if ($sortOrder < 0 || $sortOrder > 9999) {
            throw new \InvalidArgumentException('Die Sortierreihenfolge muss zwischen 0 und 9999 liegen.');
        }

        $this->label = $normalizedLabel;
        $this->orgSingular = OrganizationTerminology::requireTerm($orgSingular, 'Ebene 1 (Singular)');
        $this->orgPlural = OrganizationTerminology::requireTerm($orgPlural, 'Ebene 1 (Plural)');
        $this->regionSingular = OrganizationTerminology::requireTerm($regionSingular, 'Ebene 2 (Singular)');
        $this->regionPlural = OrganizationTerminology::requireTerm($regionPlural, 'Ebene 2 (Plural)');
        $this->unitSingular = OrganizationTerminology::requireTerm($unitSingular, 'Ebene 3 (Singular)');
        $this->unitPlural = OrganizationTerminology::requireTerm($unitPlural, 'Ebene 3 (Plural)');
        $this->sortOrder = $sortOrder;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function normalizeLabel(string $label): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
            throw new \InvalidArgumentException('Der Name der Vorlage darf keine Steuerzeichen enthalten.');
        }

        $trimmed = trim($label);
        if ($trimmed === '' || mb_strlen($trimmed) > self::MAX_LABEL_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Der Name der Vorlage muss zwischen 1 und %d Zeichen lang sein.', self::MAX_LABEL_LENGTH));
        }

        if (str_contains($trimmed, '<') || str_contains($trimmed, '>')) {
            throw new \InvalidArgumentException('Der Name der Vorlage darf keine spitzen Klammern (< oder >) enthalten.');
        }

        return $trimmed;
    }

    public static function normalizeCode(string $code): string
    {
        $normalized = strtolower(trim($code));
        if ($normalized === '' || mb_strlen($normalized) > self::MAX_CODE_LENGTH || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Der technische Code der Vorlage darf nur Kleinbuchstaben, Ziffern, Bindestriche und Unterstriche enthalten (max. 64 Zeichen).');
        }

        return $normalized;
    }

    public static function generateCodeFromLabel(string $label): string
    {
        $lower = mb_strtolower(trim($label));
        $transliterated = str_replace(
            ['ä', 'ö', 'ü', 'ß'],
            ['ae', 'oe', 'ue', 'ss'],
            $lower,
        );
        $slug = preg_replace('/[^a-z0-9]+/', '_', $transliterated) ?? '';
        $slug = trim($slug, '-_');
        if (mb_strlen($slug) > self::MAX_CODE_LENGTH) {
            $slug = rtrim(substr($slug, 0, self::MAX_CODE_LENGTH), '-_');
        }

        return self::normalizeCode($slug);
    }
}
