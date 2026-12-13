<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\Index(name: 'idx_app_user_facility', columns: ['facility_id'])]
class UserEntity implements UserInterface, PasswordAuthenticatedUserInterface, AuthenticatedActorInterface
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    /**
     * @var non-empty-string
     */
    #[ORM\Column(type: Types::STRING, length: 180, unique: true)]
    private string $email;

    #[ORM\Column(name: 'display_name', type: Types::STRING, length: 160)]
    private string $displayName;

    #[ORM\Column(name: 'password_hash', type: Types::STRING, length: 255)]
    private string $passwordHash;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $roles;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $facilityId;

    #[ORM\Column(name: 'linked_staff_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $linkedStaffId;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'allowed_area_ids', type: Types::JSON)]
    private array $allowedAreaIds;

    #[ORM\Column(name: 'is_active', type: Types::BOOLEAN)]
    private bool $isActive;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    public function __construct(
        UserId $id,
        string $email,
        string $displayName,
        string $passwordHash,
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?StaffId $linkedStaffId = null,
        array $allowedAreaIds = [],
        bool $isActive = true,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->id = $id->toString();
        $this->email = self::normalizeEmail($email);
        $this->setDisplayName($displayName);
        $this->setPasswordHash($passwordHash);
        $this->assignRoleAndScope($role, $facilityId, $linkedStaffId, $allowedAreaIds);
        $this->isActive = $isActive;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): UserId
    {
        return UserId::fromString($this->id);
    }

    public function getIdString(): string
    {
        return $this->id;
    }

    public function getActorUserId(): UserId
    {
        return $this->getId();
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    public function getPrimaryRole(): UserRole
    {
        foreach ($this->roles as $roleValue) {
            $role = UserRole::tryFrom($roleValue);
            if ($role !== null) {
                return $role;
            }
        }

        return UserRole::Mitarbeiter;
    }

    public function isSystemAdmin(): bool
    {
        return $this->getPrimaryRole() === UserRole::Admin;
    }

    public function getFacilityId(): ?FacilityId
    {
        return $this->facilityId !== null ? FacilityId::fromString($this->facilityId) : null;
    }

    public function getFacilityIdString(): ?string
    {
        return $this->facilityId;
    }

    public function getLinkedStaffId(): ?StaffId
    {
        return $this->linkedStaffId !== null ? StaffId::fromString($this->linkedStaffId) : null;
    }

    public function getLinkedStaffIdString(): ?string
    {
        return $this->linkedStaffId;
    }

    /**
     * @return list<AreaId>
     */
    public function getAllowedAreaIds(): array
    {
        return array_map(
            static fn (string $areaId): AreaId => AreaId::fromString($areaId),
            $this->allowedAreaIds,
        );
    }

    /**
     * @return list<string>
     */
    public function getAllowedAreaIdStrings(): array
    {
        return $this->allowedAreaIds;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setDisplayName(string $displayName): void
    {
        $trimmed = trim($displayName);
        if ($trimmed === '' || mb_strlen($trimmed) > 160) {
            throw new \InvalidArgumentException('Display name must be between 1 and 160 characters.');
        }

        $this->displayName = $trimmed;
    }

    public function setPasswordHash(string $passwordHash): void
    {
        if (trim($passwordHash) === '') {
            throw new \InvalidArgumentException('Password hash must not be empty.');
        }

        $this->passwordHash = $passwordHash;
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    public function assignRoleAndScope(
        UserRole $role,
        ?FacilityId $facilityId,
        ?StaffId $linkedStaffId = null,
        array $allowedAreaIds = [],
    ): void {
        if ($role === UserRole::Admin && $facilityId !== null) {
            throw new \InvalidArgumentException('Global ROLE_ADMIN accounts must not be bound to a single facility.');
        }

        if ($role->isFacilityScoped() && $facilityId === null) {
            throw new \InvalidArgumentException(sprintf('Role "%s" requires a facilityId.', $role->value));
        }

        $uniqueAreas = [];
        foreach ($allowedAreaIds as $areaId) {
            $uniqueAreas[$areaId->toString()] = $areaId->toString();
        }

        $this->roles = [$role->value];
        $this->facilityId = $facilityId?->toString();
        $this->linkedStaffId = $role === UserRole::Admin ? null : $linkedStaffId?->toString();
        $this->allowedAreaIds = $role === UserRole::Planer ? array_values($uniqueAreas) : [];
    }

    public function activate(): void
    {
        $this->isActive = true;
    }

    public function deactivate(): void
    {
        $this->isActive = false;
    }

    public function eraseCredentials(): void
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0passwordHash"] = hash('crc32c', $this->passwordHash);

        return $data;
    }

    /**
     * @return non-empty-string
     */
    public static function normalizeEmail(string $email): string
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '' || mb_strlen($normalized) > 180 || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException(sprintf('Invalid email address "%s".', $email));
        }

        return $normalized;
    }
}
