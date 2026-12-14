<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'permission_groups')]
#[ORM\UniqueConstraint(name: 'uniq_permission_groups_code', columns: ['code'])]
class PermissionGroupEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: 80)]
    private string $code;

    #[ORM\Column(type: Types::STRING, length: 160)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 500, nullable: true)]
    private ?string $description;

    #[ORM\Column(name: 'target_role', type: Types::STRING, length: 32, enumType: UserRole::class)]
    private UserRole $targetRole;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $permissions;

    #[ORM\Column(name: 'is_system_default', type: Types::BOOLEAN)]
    private bool $isSystemDefault;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<Permission> $permissions
     */
    public function __construct(
        string $id,
        string $code,
        string $name,
        ?string $description,
        UserRole $targetRole,
        array $permissions,
        bool $isSystemDefault = false,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->id = $id;
        $this->code = self::normalizeCode($code);
        $this->targetRole = $targetRole;
        $this->isSystemDefault = $isSystemDefault;
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;

        $this->update($name, $description, $permissions, $timestamp);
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

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getTargetRole(): UserRole
    {
        return $this->targetRole;
    }

    /**
     * @return list<Permission>
     */
    public function getPermissions(): array
    {
        return Permission::fromStrings($this->permissions);
    }

    /**
     * @return list<string>
     */
    public function getPermissionValues(): array
    {
        return $this->permissions;
    }

    public function hasPermission(Permission $permission): bool
    {
        return in_array($permission->value, $this->permissions, true);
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

    /**
     * @param list<Permission> $permissions
     */
    public function update(
        string $name,
        ?string $description,
        array $permissions,
        ?\DateTimeImmutable $now = null,
    ): void {
        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 160) {
            throw new \InvalidArgumentException('Name der Berechtigungsgruppe muss zwischen 1 und 160 Zeichen lang sein.');
        }

        $trimmedDescription = $description !== null ? trim($description) : null;
        if ($trimmedDescription === '') {
            $trimmedDescription = null;
        }
        if ($trimmedDescription !== null && mb_strlen($trimmedDescription) > 500) {
            throw new \InvalidArgumentException('Beschreibung darf hoechstens 500 Zeichen lang sein.');
        }

        $allowedForRole = DelegationCeiling::maxAllowedPermissionsForRole($this->targetRole);
        $normalized = [];
        foreach ($permissions as $permission) {
            if (!in_array($permission, $allowedForRole, true)) {
                throw new \InvalidArgumentException(sprintf('Berechtigung "%s" ist fuer die Zielrolle "%s" nicht zulaessig.', $permission->value, $this->targetRole->value));
            }

            $normalized[$permission->value] = $permission->value;
        }

        $this->name = $trimmedName;
        $this->description = $trimmedDescription;
        $this->permissions = array_values($normalized);
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function normalizeCode(string $code): string
    {
        $normalized = strtolower(trim($code));
        if ($normalized === '' || mb_strlen($normalized) > 80 || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Code der Berechtigungsgruppe darf nur Kleinbuchstaben, Ziffern, Bindestriche und Unterstriche enthalten.');
        }

        return $normalized;
    }
}
