<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Persistence\Entity;

use App\Support\Domain\SupportTagNormalizer;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'support_tags')]
#[ORM\UniqueConstraint(name: 'uniq_support_tags_slug', columns: ['slug'])]
class SupportTagEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'name', type: Types::STRING, length: 50)]
    private string $name;

    #[ORM\Column(name: 'slug', type: Types::STRING, length: 60)]
    private string $slug;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        string $name,
        string $slug,
        \DateTimeImmutable $createdAt,
    ) {
        $normalizedName = SupportTagNormalizer::normalizeName($name);
        $normalizedSlug = SupportTagNormalizer::slugify($slug);
        if ($normalizedName === null || $normalizedSlug === null) {
            throw new \InvalidArgumentException('Tag-Name darf nicht leer sein.');
        }

        $this->id = $id;
        $this->name = $normalizedName;
        $this->slug = $normalizedSlug;
        $this->createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function rename(string $name, string $slug): void
    {
        $normalizedName = SupportTagNormalizer::normalizeName($name);
        $normalizedSlug = SupportTagNormalizer::slugify($slug);
        if ($normalizedName === null || $normalizedSlug === null) {
            throw new \InvalidArgumentException('Tag-Name darf nicht leer sein.');
        }

        $this->name = $normalizedName;
        $this->slug = $normalizedSlug;
    }
}
