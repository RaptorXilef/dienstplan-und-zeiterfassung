<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\EffectivePermissionResolver;
use App\Identity\Domain\Security\TotpAlgorithm;
use App\Identity\Domain\Security\TotpConfig;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\ThemePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\Index(name: 'idx_app_user_facility', columns: ['facility_id'])]
#[ORM\Index(name: 'idx_app_user_facility_linked_staff', columns: ['facility_id', 'linked_staff_id'])]
#[ORM\Index(name: 'idx_app_user_carrier', columns: ['carrier_id'])]
#[ORM\Index(name: 'idx_app_user_permission_group', columns: ['permission_group_id'])]
#[ORM\Index(name: 'idx_app_user_pending_email_token', columns: ['pending_email_token_hash'])]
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
    private ?string $facilityId = null;

    #[ORM\Column(name: 'carrier_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $carrierId = null;

    #[ORM\Column(name: 'linked_staff_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $linkedStaffId = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'allowed_area_ids', type: Types::JSON)]
    private array $allowedAreaIds = [];

    #[ORM\ManyToOne(targetEntity: PermissionGroupEntity::class, fetch: 'EAGER')]
    #[ORM\JoinColumn(name: 'permission_group_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?PermissionGroupEntity $permissionGroup = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'delegated_permissions', type: Types::JSON)]
    private array $delegatedPermissions = [];

    #[ORM\Column(name: 'is_active', type: Types::BOOLEAN)]
    private bool $isActive;

    #[ORM\Column(name: 'access_end_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $accessEndDate = null;

    #[ORM\Column(name: 'deactivated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deactivatedAt = null;

    #[ORM\Column(name: 'deactivation_reason', type: Types::STRING, length: 255, nullable: true)]
    private ?string $deactivationReason = null;

    #[ORM\Column(name: 'scheduled_deletion_at', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $scheduledDeletionAt = null;

    #[ORM\Column(name: 'anonymized_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $anonymizedAt = null;

    #[ORM\Column(name: 'totp_enabled', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $totpEnabled = false;

    #[ORM\Column(name: 'totp_secret_encrypted', type: Types::TEXT, nullable: true)]
    private ?string $totpSecretEncrypted = null;

    #[ORM\Column(name: 'totp_algorithm', type: Types::STRING, length: 16, options: ['default' => 'sha1'])]
    private string $totpAlgorithm = TotpAlgorithm::Sha1->value;

    #[ORM\Column(name: 'totp_digits', type: Types::INTEGER, options: ['default' => 6])]
    private int $totpDigits = 6;

    #[ORM\Column(name: 'totp_period', type: Types::INTEGER, options: ['default' => 30])]
    private int $totpPeriod = 30;

    #[ORM\Column(name: 'last_totp_time_slice', type: Types::INTEGER, nullable: true)]
    private ?int $lastTotpTimeSlice = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'recovery_code_hashes', type: Types::JSON)]
    private array $recoveryCodeHashes = [];

    #[ORM\Column(name: 'kiosk_pin_hash', type: Types::STRING, length: 255, nullable: true)]
    private ?string $kioskPinHash = null;

    #[ORM\Column(name: 'kiosk_pin_updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $kioskPinUpdatedAt = null;

    #[ORM\Column(name: 'avatar_filename', type: Types::STRING, length: 120, nullable: true)]
    private ?string $avatarFilename = null;

    /**
     * @var array<string, bool>|null
     */
    #[ORM\Column(name: 'mail_preferences_json', type: Types::JSON, nullable: true)]
    private ?array $mailPreferencesJson = null;

    #[ORM\Column(name: 'receive_admin_facility_notifications', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $receiveAdminFacilityNotifications = false;

    #[ORM\Column(name: 'preferred_start_page', type: Types::STRING, length: 64, nullable: true)]
    private ?string $preferredStartPage = null;

    #[ORM\Column(name: 'theme_preference', type: Types::STRING, length: 16, options: ['default' => 'system'])]
    private string $themePreference = ThemePreference::System->value;

    #[ORM\Column(name: 'preferred_work_location', type: Types::STRING, length: 16, nullable: true)]
    private ?string $preferredWorkLocation = null;

    #[ORM\Column(name: 'kiosk_allow_remote_toggle', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $kioskAllowRemoteToggle = false;

    #[ORM\Column(name: 'idle_timeout_seconds', type: Types::INTEGER, nullable: true)]
    private ?int $idleTimeoutSeconds = null;

    #[ORM\Column(name: 'idle_warning_seconds', type: Types::INTEGER, nullable: true)]
    private ?int $idleWarningSeconds = null;

    #[ORM\Column(name: 'is_fictional_email', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isFictionalEmail = false;

    #[ORM\Column(name: 'pending_email', type: Types::STRING, length: 180, nullable: true)]
    private ?string $pendingEmail = null;

    #[ORM\Column(name: 'pending_email_token_hash', type: Types::STRING, length: 64, nullable: true)]
    private ?string $pendingEmailTokenHash = null;

    #[ORM\Column(name: 'pending_email_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $pendingEmailExpiresAt = null;

    #[ORM\Column(name: 'must_change_password', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $mustChangePassword = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<AreaId>     $allowedAreaIds
     * @param list<Permission> $delegatedPermissions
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
        ?CarrierId $carrierId = null,
        ?PermissionGroupEntity $permissionGroup = null,
        array $delegatedPermissions = [],
        bool $isFictionalEmail = false,
        bool $mustChangePassword = false,
    ) {
        $this->id = $id->toString();
        $this->email = self::normalizeEmail($email);
        $this->setDisplayName($displayName);
        $this->setPasswordHash($passwordHash);
        $this->assignRoleAndScope($role, $facilityId, $linkedStaffId, $allowedAreaIds, $carrierId);
        $this->assignPermissionGroup($permissionGroup);
        $this->setDelegatedPermissions($delegatedPermissions);
        $this->isActive = $isActive;
        $this->isFictionalEmail = $isFictionalEmail;
        $this->mustChangePassword = $mustChangePassword;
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

    public function isFictionalEmail(): bool
    {
        return $this->isFictionalEmail;
    }

    public function setFictionalEmail(bool $isFictionalEmail): void
    {
        $this->isFictionalEmail = $isFictionalEmail;
    }

    public function mustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    public function setMustChangePassword(bool $mustChangePassword): void
    {
        $this->mustChangePassword = $mustChangePassword;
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

    public function highestRole(): UserRole
    {
        return UserRole::highestFromStrings($this->roles);
    }

    public function getPrimaryRole(): UserRole
    {
        return $this->highestRole();
    }

    public function isSuperAdmin(): bool
    {
        return $this->highestRole() === UserRole::SuperAdmin;
    }

    public function isSystemAdmin(): bool
    {
        return $this->highestRole()->isGlobal();
    }

    public function getFacilityId(): ?FacilityId
    {
        return $this->facilityId !== null ? FacilityId::fromString($this->facilityId) : null;
    }

    public function getFacilityIdString(): ?string
    {
        return $this->facilityId;
    }

    public function carrierId(): ?CarrierId
    {
        return $this->carrierId !== null ? CarrierId::fromString($this->carrierId) : null;
    }

    public function getCarrierIdString(): ?string
    {
        return $this->carrierId;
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
            AreaId::fromString(...),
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

    public function getPermissionGroup(): ?PermissionGroupEntity
    {
        return $this->permissionGroup;
    }

    public function getPermissionGroupIdString(): ?string
    {
        return $this->permissionGroup?->getId();
    }

    /**
     * @return list<Permission>
     */
    public function getDelegatedPermissions(): array
    {
        return Permission::fromStrings($this->delegatedPermissions);
    }

    /**
     * @return list<string>
     */
    public function getDelegatedPermissionValues(): array
    {
        return $this->delegatedPermissions;
    }

    /**
     * @return list<Permission>
     */
    public function effectivePermissions(): array
    {
        $role = $this->highestRole();
        $groupPermissions = null;
        if ($this->permissionGroup !== null && $this->permissionGroup->getTargetRole() === $role) {
            $groupPermissions = $this->permissionGroup->getPermissions();
        }

        return EffectivePermissionResolver::resolve(
            role: $role,
            groupPermissions: $groupPermissions,
            delegatedPermissions: $this->getDelegatedPermissions(),
        );
    }

    public function hasEffectivePermission(Permission $permission): bool
    {
        return in_array($permission, $this->effectivePermissions(), true);
    }

    public function canAccessAccountManagement(): bool
    {
        return $this->hasEffectivePermission(Permission::SystemManageSuperAdmins)
            || $this->hasEffectivePermission(Permission::AccountManageLeitung)
            || $this->hasEffectivePermission(Permission::AccountManageFacilityUsers);
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isEffectivelyActive(\DateTimeImmutable $now): bool
    {
        return (new AccountLifecyclePolicy())->isEffectivelyActive(
            isActive: $this->isActive,
            deactivatedAt: $this->deactivatedAt,
            accessEndDate: $this->accessEndDate,
            anonymizedAt: $this->anonymizedAt,
            now: $now,
        );
    }

    public function getAccessEndDate(): ?\DateTimeImmutable
    {
        return $this->accessEndDate;
    }

    public function getAccessEndDateIso(): ?string
    {
        return $this->accessEndDate?->format('Y-m-d');
    }

    public function getDeactivatedAt(): ?\DateTimeImmutable
    {
        return $this->deactivatedAt;
    }

    public function getDeactivationReason(): ?string
    {
        return $this->deactivationReason;
    }

    public function getScheduledDeletionAt(): ?\DateTimeImmutable
    {
        return $this->scheduledDeletionAt;
    }

    public function getScheduledDeletionAtIso(): ?string
    {
        return $this->scheduledDeletionAt?->format('Y-m-d');
    }

    public function getAnonymizedAt(): ?\DateTimeImmutable
    {
        return $this->anonymizedAt;
    }

    public function isAnonymized(): bool
    {
        return $this->anonymizedAt !== null;
    }

    public function isTotpEnabled(): bool
    {
        return $this->totpEnabled;
    }

    public function getTotpSecretEncrypted(): ?string
    {
        return $this->totpSecretEncrypted;
    }

    public function getTotpConfig(): TotpConfig
    {
        $algorithm = TotpAlgorithm::tryFrom($this->totpAlgorithm) ?? TotpAlgorithm::Sha1;
        $digits = in_array($this->totpDigits, TotpConfig::ALLOWED_DIGITS, true) ? $this->totpDigits : 6;
        $period = in_array($this->totpPeriod, TotpConfig::ALLOWED_PERIODS, true) ? $this->totpPeriod : 30;

        return new TotpConfig($algorithm, $digits, $period);
    }

    public function getTotpAlgorithm(): TotpAlgorithm
    {
        return $this->getTotpConfig()->algorithm;
    }

    public function getTotpDigits(): int
    {
        return $this->getTotpConfig()->digits;
    }

    public function getTotpPeriod(): int
    {
        return $this->getTotpConfig()->period;
    }

    public function getLastTotpTimeSlice(): ?int
    {
        return $this->lastTotpTimeSlice;
    }

    /**
     * @return list<string>
     */
    public function getRecoveryCodeHashes(): array
    {
        return $this->recoveryCodeHashes;
    }

    public function remainingRecoveryCodeCount(): int
    {
        return count($this->recoveryCodeHashes);
    }

    /**
     * @param list<string> $recoveryCodeHashes
     */
    public function enableTotp(
        string $encryptedSecret,
        array $recoveryCodeHashes,
        ?int $initialTimeSlice = null,
        ?TotpConfig $config = null,
    ): void {
        if (trim($encryptedSecret) === '') {
            throw new \InvalidArgumentException('Encrypted TOTP secret must not be empty.');
        }

        $effectiveConfig = $config ?? TotpConfig::default();

        $this->totpEnabled = true;
        $this->totpSecretEncrypted = $encryptedSecret;
        $this->totpAlgorithm = $effectiveConfig->algorithm->value;
        $this->totpDigits = $effectiveConfig->digits;
        $this->totpPeriod = $effectiveConfig->period;
        $this->lastTotpTimeSlice = $initialTimeSlice;
        $this->recoveryCodeHashes = $recoveryCodeHashes;
    }

    public function replaceTotpSecretEncrypted(string $encryptedSecret): void
    {
        if (trim($encryptedSecret) === '') {
            throw new \InvalidArgumentException('Encrypted TOTP secret must not be empty.');
        }

        $this->totpSecretEncrypted = $encryptedSecret;
    }

    public function recordTotpTimeSlice(int $timeSlice): void
    {
        if ($timeSlice < 0) {
            throw new \InvalidArgumentException('Time slice must not be negative.');
        }

        $this->lastTotpTimeSlice = $timeSlice;
    }

    /**
     * @param list<string> $recoveryCodeHashes
     */
    public function replaceRecoveryCodeHashes(array $recoveryCodeHashes): void
    {
        $this->recoveryCodeHashes = $recoveryCodeHashes;
    }

    public function disableTotp(): void
    {
        $this->totpEnabled = false;
        $this->totpSecretEncrypted = null;
        $this->totpAlgorithm = TotpAlgorithm::Sha1->value;
        $this->totpDigits = 6;
        $this->totpPeriod = 30;
        $this->lastTotpTimeSlice = null;
        $this->recoveryCodeHashes = [];
    }

    public function resetMfaState(): void
    {
        $this->disableTotp();
    }

    public function hasKioskPin(): bool
    {
        return $this->kioskPinHash !== null && $this->kioskPinHash !== '';
    }

    public function getKioskPinHash(): ?string
    {
        return $this->kioskPinHash;
    }

    public function getKioskPinUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->kioskPinUpdatedAt;
    }

    public function setKioskPinHash(string $kioskPinHash, ?\DateTimeImmutable $updatedAt = null): void
    {
        if (trim($kioskPinHash) === '') {
            throw new \InvalidArgumentException('Kiosk PIN hash must not be empty.');
        }

        $this->kioskPinHash = $kioskPinHash;
        $this->kioskPinUpdatedAt = $updatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function clearKioskPin(): void
    {
        $this->kioskPinHash = null;
        $this->kioskPinUpdatedAt = null;
    }

    public function getAvatarFilename(): ?string
    {
        return $this->avatarFilename;
    }

    public function getMailPreferences(): UserMailPreferences
    {
        return UserMailPreferences::fromArray($this->mailPreferencesJson);
    }

    public function setMailPreferences(UserMailPreferences $preferences): void
    {
        $this->mailPreferencesJson = $preferences->toArray();
    }

    public function hasAvatar(): bool
    {
        return $this->avatarFilename !== null && $this->avatarFilename !== '';
    }

    public function setAvatarFilename(?string $avatarFilename): void
    {
        if ($avatarFilename === null) {
            $this->avatarFilename = null;

            return;
        }

        $trimmed = trim($avatarFilename);
        if ($trimmed === '') {
            $this->avatarFilename = null;

            return;
        }

        if (mb_strlen($trimmed) > 120 || str_contains($trimmed, '/') || str_contains($trimmed, '\\') || str_contains($trimmed, '..')) {
            throw new \InvalidArgumentException('Invalid avatar filename.');
        }

        $this->avatarFilename = $trimmed;
    }

    public function getInitials(): string
    {
        $parts = preg_split('/\s+/u', trim($this->displayName)) ?: [];
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

        if ($parts === []) {
            return '?';
        }

        if (count($parts) === 1) {
            return mb_strtoupper(mb_substr($parts[0], 0, 2));
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = mb_substr($parts[count($parts) - 1], 0, 1);

        return mb_strtoupper($first.$last);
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

    public function changeEmail(string $email): void
    {
        $this->email = self::normalizeEmail($email);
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
        ?CarrierId $carrierId = null,
    ): void {
        if ($role->isGlobal()) {
            if ($facilityId !== null || $carrierId !== null) {
                throw new \InvalidArgumentException(sprintf('Global "%s" accounts must not be bound to a facility or carrier.', $role->value));
            }
        } elseif ($role->isCarrierScoped()) {
            if ($carrierId === null) {
                throw new \InvalidArgumentException('Role "ROLE_CARRIER" requires a carrierId.');
            }
            if ($facilityId !== null) {
                throw new \InvalidArgumentException('Role "ROLE_CARRIER" must not be bound to a single facility.');
            }
        } elseif ($role->isRegionalScoped()) {
            if ($carrierId === null) {
                throw new \InvalidArgumentException('Role "ROLE_REGIONAL_LEAD" requires a carrierId.');
            }
            if ($facilityId !== null) {
                throw new \InvalidArgumentException('Role "ROLE_REGIONAL_LEAD" must not be bound to a single facility.');
            }
        } elseif ($role->isFacilityScoped()) {
            if ($facilityId === null) {
                throw new \InvalidArgumentException(sprintf('Role "%s" requires a facilityId.', $role->value));
            }
            if ($carrierId !== null) {
                throw new \InvalidArgumentException(sprintf('Facility-scoped role "%s" must not have a carrierId.', $role->value));
            }
        }

        $uniqueAreas = [];
        foreach ($allowedAreaIds as $areaId) {
            $uniqueAreas[$areaId->toString()] = $areaId->toString();
        }

        $this->roles = [$role->value];
        if (!$role->isGlobal()) {
            $this->receiveAdminFacilityNotifications = false;
        }
        $this->facilityId = $facilityId?->toString();
        $this->carrierId = $carrierId?->toString();
        $this->linkedStaffId = $linkedStaffId?->toString();
        $this->allowedAreaIds = $role === UserRole::Planer ? array_values($uniqueAreas) : [];

        if ($this->permissionGroup !== null && $this->permissionGroup->getTargetRole() !== $role) {
            $this->permissionGroup = null;
        }

        // Strip any delegated permissions that are no longer valid for the new role
        $delegatable = DelegationCeiling::delegatablePermissionsForRole($role);
        $retained = [];
        foreach ($this->getDelegatedPermissions() as $permission) {
            if (in_array($permission, $delegatable, true)) {
                $retained[] = $permission->value;
            }
        }
        $this->delegatedPermissions = $retained;
    }

    public function assignPermissionGroup(?PermissionGroupEntity $group): void
    {
        if ($group !== null && $group->getTargetRole() !== $this->highestRole()) {
            throw new \InvalidArgumentException(sprintf('Berechtigungsgruppe "%s" gilt fuer Rolle "%s", nicht fuer "%s".', $group->getName(), $group->getTargetRole()->value, $this->highestRole()->value));
        }

        $this->permissionGroup = $group;
    }

    /**
     * @param list<Permission> $permissions
     */
    public function setDelegatedPermissions(array $permissions): void
    {
        $role = $this->highestRole();
        $delegatable = DelegationCeiling::delegatablePermissionsForRole($role);
        $normalized = [];

        foreach ($permissions as $permission) {
            if (!in_array($permission, $delegatable, true)) {
                throw new \InvalidArgumentException(sprintf('Berechtigung "%s" darf fuer Rolle "%s" nicht delegiert werden.', $permission->value, $role->value));
            }

            $normalized[$permission->value] = $permission->value;
        }

        $this->delegatedPermissions = array_values($normalized);
    }

    public function activate(): void
    {
        if ($this->isAnonymized()) {
            throw new \InvalidArgumentException('Ein bereits anonymisiertes Benutzerkonto kann nicht reaktiviert werden.');
        }

        $this->isActive = true;
        $this->deactivatedAt = null;
        $this->deactivationReason = null;
        $this->scheduledDeletionAt = null;
    }

    public function deactivate(): void
    {
        $this->isActive = false;
    }

    public function configureLifecycle(
        ?\DateTimeImmutable $accessEndDate,
        ?\DateTimeImmutable $scheduledDeletionAt,
        ?string $deactivationReason = null,
    ): void {
        if ($this->isAnonymized()) {
            throw new \InvalidArgumentException('Ein bereits anonymisiertes Benutzerkonto kann nicht mehr bearbeitet werden.');
        }

        $normalizedEnd = $accessEndDate?->setTime(0, 0, 0);
        $normalizedDeletion = $scheduledDeletionAt?->setTime(0, 0, 0);

        (new AccountLifecyclePolicy())->assertValidScheduledDeletionAt($normalizedDeletion, $normalizedEnd);

        $this->accessEndDate = $normalizedEnd;
        $this->scheduledDeletionAt = $normalizedDeletion;
        $this->deactivationReason = self::normalizeDeactivationReason($deactivationReason);
    }

    public function deactivateWithLifecycle(
        \DateTimeImmutable $now,
        ?string $reason = null,
        ?\DateTimeImmutable $scheduledDeletionAt = null,
    ): void {
        if ($this->isAnonymized()) {
            throw new \InvalidArgumentException('Ein bereits anonymisiertes Benutzerkonto kann nicht erneut deaktiviert werden.');
        }

        $this->isActive = false;
        $this->deactivatedAt = $now->setTimezone(new \DateTimeZone('UTC'));

        if ($reason !== null) {
            $this->deactivationReason = self::normalizeDeactivationReason($reason);
        }

        if ($scheduledDeletionAt !== null) {
            $normalizedDeletion = $scheduledDeletionAt->setTime(0, 0, 0);
            (new AccountLifecyclePolicy())->assertValidScheduledDeletionAt($normalizedDeletion, $this->accessEndDate);
            $this->scheduledDeletionAt = $normalizedDeletion;
        }
    }

    public function reactivate(
        bool $clearAccessEndDate = false,
        ?\DateTimeImmutable $newAccessEndDate = null,
    ): void {
        if ($this->isAnonymized()) {
            throw new \InvalidArgumentException('Ein bereits anonymisiertes Benutzerkonto kann nicht reaktiviert werden.');
        }

        $this->isActive = true;
        $this->deactivatedAt = null;
        $this->deactivationReason = null;
        $this->scheduledDeletionAt = null;

        if ($newAccessEndDate !== null) {
            $this->accessEndDate = $newAccessEndDate->setTime(0, 0, 0);
        } elseif ($clearAccessEndDate) {
            $this->accessEndDate = null;
        }
    }

    public function anonymizeForRetention(
        string $anonymizedEmail,
        string $anonymizedDisplayName,
        string $unusablePasswordHash,
        \DateTimeImmutable $now,
    ): void {
        if ($this->isSuperAdmin()) {
            throw new \LogicException('Superadmin-Konten duerfen nicht automatisch anonymisiert werden.');
        }

        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));

        $this->email = self::normalizeEmail($anonymizedEmail);
        $this->isFictionalEmail = true;
        $this->clearPendingEmailChange();
        $this->mustChangePassword = false;
        $this->setDisplayName($anonymizedDisplayName);
        $this->setPasswordHash($unusablePasswordHash);
        $this->isActive = false;
        $this->deactivatedAt ??= $nowUtc;
        $this->anonymizedAt = $nowUtc;
        $this->scheduledDeletionAt = null;
        $this->disableTotp();
        $this->clearKioskPin();
        $this->setAvatarFilename(null);
        $this->mailPreferencesJson = null;
        $this->receiveAdminFacilityNotifications = false;
        $this->preferredStartPage = null;
        $this->themePreference = ThemePreference::System->value;
        $this->preferredWorkLocation = null;
        $this->kioskAllowRemoteToggle = false;
        $this->idleTimeoutSeconds = null;
        $this->idleWarningSeconds = null;
    }

    public function getPreferredStartPage(): StartPagePreference
    {
        return StartPagePreference::fromNullableString($this->preferredStartPage);
    }

    public function getThemePreference(): ThemePreference
    {
        return ThemePreference::fromNullableString($this->themePreference);
    }

    public function setThemePreference(ThemePreference $preference): void
    {
        $this->themePreference = $preference->value;
    }

    public function getIdleTimeoutSeconds(): ?int
    {
        return $this->idleTimeoutSeconds;
    }

    public function getIdleWarningSeconds(): ?int
    {
        return $this->idleWarningSeconds;
    }

    public function setIdleTimeoutPreferences(?int $timeoutSeconds, ?int $warningSeconds): void
    {
        $this->idleTimeoutSeconds = $timeoutSeconds;
        $this->idleWarningSeconds = $warningSeconds;
    }

    public function setPreferredStartPage(StartPagePreference $preference): void
    {
        $this->preferredStartPage = $preference === StartPagePreference::RoleDefault
            ? null
            : $preference->value;
    }

    public function getPreferredWorkLocation(): WorkLocation
    {
        return WorkLocation::fromStringOrDefault($this->preferredWorkLocation, WorkLocation::OnSite);
    }

    public function setPreferredWorkLocation(WorkLocation $workLocation): void
    {
        $this->preferredWorkLocation = $workLocation->value;
    }

    public function isKioskRemoteToggleAllowed(): bool
    {
        return $this->kioskAllowRemoteToggle;
    }

    public function setKioskAllowRemoteToggle(bool $allowed): void
    {
        $this->kioskAllowRemoteToggle = $allowed;
    }

    public function receivesAdminFacilityNotifications(): bool
    {
        return $this->isSystemAdmin() && $this->receiveAdminFacilityNotifications;
    }

    public function setReceiveAdminFacilityNotifications(bool $enabled): void
    {
        $this->receiveAdminFacilityNotifications = $this->isSystemAdmin() && $enabled;
    }

    private static function normalizeDeactivationReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $trimmed = trim($reason);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > 255) {
            throw new \InvalidArgumentException('Der Deaktivierungsgrund darf maximal 255 Zeichen lang sein.');
        }

        return $trimmed;
    }

    public function getPendingEmail(): ?string
    {
        return $this->pendingEmail;
    }

    public function getPendingEmailTokenHash(): ?string
    {
        return $this->pendingEmailTokenHash;
    }

    public function getPendingEmailExpiresAt(): ?\DateTimeImmutable
    {
        return $this->pendingEmailExpiresAt;
    }

    public function hasPendingEmailChange(): bool
    {
        return $this->pendingEmail !== null
            && $this->pendingEmailTokenHash !== null
            && $this->pendingEmailExpiresAt !== null;
    }

    public function requestEmailChange(
        string $normalizedPendingEmail,
        string $tokenHash,
        \DateTimeImmutable $expiresAt,
    ): void {
        $this->pendingEmail = self::normalizeEmail($normalizedPendingEmail);
        $this->pendingEmailTokenHash = trim($tokenHash);
        $this->pendingEmailExpiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function confirmPendingEmailChange(): string
    {
        if ($this->pendingEmail === null) {
            throw new \LogicException('Es liegt keine ausstehende E-Mail-Aenderung zur Bestaetigung vor.');
        }

        $confirmedEmail = self::normalizeEmail($this->pendingEmail);
        $this->email = $confirmedEmail;
        $this->isFictionalEmail = false;
        $this->clearPendingEmailChange();

        return $confirmedEmail;
    }

    public function clearPendingEmailChange(): void
    {
        $this->pendingEmail = null;
        $this->pendingEmailTokenHash = null;
        $this->pendingEmailExpiresAt = null;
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
        $data["\0".self::class."\0totpSecretEncrypted"] = null;
        $data["\0".self::class."\0recoveryCodeHashes"] = [];
        $data["\0".self::class."\0kioskPinHash"] = null;
        $data["\0".self::class."\0pendingEmailTokenHash"] = null;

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
