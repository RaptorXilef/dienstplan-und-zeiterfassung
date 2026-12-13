<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class MfaEnforcementPolicyTest extends TestCase
{
    public function testMandatoryMfaAppliesOnlyToSuperAdminAndAdmin(): void
    {
        $policy = new MfaEnforcementPolicy();

        self::assertTrue($policy->isMfaMandatory(UserRole::SuperAdmin));
        self::assertTrue($policy->isMfaMandatory(UserRole::Admin));
        self::assertFalse($policy->isMfaMandatory(UserRole::Carrier));
        self::assertFalse($policy->isMfaMandatory(UserRole::Leitung));
        self::assertFalse($policy->isMfaMandatory(UserRole::Planer));
        self::assertFalse($policy->isMfaMandatory(UserRole::Mitarbeiter));
    }

    public function testSelfLockoutGuardsForLastTotpAndLastPasskey(): void
    {
        $policy = new MfaEnforcementPolicy();

        // Mandatory roles cannot disable TOTP without at least 1 passkey
        self::assertFalse($policy->canDisableTotp(UserRole::SuperAdmin, 0));
        self::assertTrue($policy->canDisableTotp(UserRole::SuperAdmin, 1));
        self::assertFalse($policy->canDisableTotp(UserRole::Admin, 0));
        self::assertTrue($policy->canDisableTotp(UserRole::Admin, 2));

        // Mandatory roles cannot delete last passkey when TOTP is disabled
        self::assertFalse($policy->canDeletePasskey(UserRole::SuperAdmin, false, 0));
        self::assertTrue($policy->canDeletePasskey(UserRole::SuperAdmin, true, 0));
        self::assertTrue($policy->canDeletePasskey(UserRole::SuperAdmin, false, 1));

        self::assertFalse($policy->canDeletePasskey(UserRole::Admin, false, 0));
        self::assertTrue($policy->canDeletePasskey(UserRole::Admin, true, 0));
        self::assertTrue($policy->canDeletePasskey(UserRole::Admin, false, 1));

        // Optional roles can disable TOTP and delete their last passkey freely
        foreach ([UserRole::Carrier, UserRole::Leitung, UserRole::Planer, UserRole::Mitarbeiter] as $role) {
            self::assertTrue($policy->canDisableTotp($role, 0));
            self::assertTrue($policy->canDeletePasskey($role, false, 0));
        }
    }

    public function testAdminVsSuperAdminMfaResetGovernance(): void
    {
        $policy = new MfaEnforcementPolicy();

        $superAdmin = new UserEntity(
            id: UserId::fromString('0195a000-0000-7000-8000-000000000001'),
            email: 'super@example.test',
            displayName: 'Superadmin',
            passwordHash: 'hash',
            role: UserRole::SuperAdmin,
        );
        $admin = new UserEntity(
            id: UserId::fromString('0195a000-0000-7000-8000-000000000002'),
            email: 'admin@example.test',
            displayName: 'Admin',
            passwordHash: 'hash',
            role: UserRole::Admin,
        );
        $leitung = new UserEntity(
            id: UserId::fromString('0195a000-0000-7000-8000-000000000003'),
            email: 'leitung@example.test',
            displayName: 'Leitung',
            passwordHash: 'hash',
            role: UserRole::Leitung,
            facilityId: FacilityId::fromString('0195a000-0000-7000-8000-000000000100'),
        );
        $carrier = new UserEntity(
            id: UserId::fromString('0195a000-0000-7000-8000-000000000004'),
            email: 'carrier@example.test',
            displayName: 'Carrier',
            passwordHash: 'hash',
            role: UserRole::Carrier,
            carrierId: CarrierId::fromString('0195a000-0000-7000-8000-000000000200'),
        );

        // SuperAdmin can reset MFA for every role (except self via target check)
        foreach (UserRole::cases() as $targetRole) {
            self::assertTrue($policy->canResetUserMfa($superAdmin, $targetRole));
        }
        self::assertFalse($policy->canResetTargetUserMfa($superAdmin, $superAdmin->getId(), UserRole::SuperAdmin));
        self::assertTrue($policy->canResetTargetUserMfa($superAdmin, $admin->getId(), UserRole::Admin));

        // Admin can NEVER reset SuperAdmin (or peer Admin per UserManagementPolicy), but CAN reset lower roles
        self::assertFalse($policy->canResetUserMfa($admin, UserRole::SuperAdmin));
        self::assertFalse($policy->canResetUserMfa($admin, UserRole::Admin));
        self::assertTrue($policy->canResetUserMfa($admin, UserRole::Carrier));
        self::assertTrue($policy->canResetUserMfa($admin, UserRole::Leitung));
        self::assertTrue($policy->canResetUserMfa($admin, UserRole::Planer));
        self::assertTrue($policy->canResetUserMfa($admin, UserRole::Mitarbeiter));

        // Carrier & Leitung cannot perform administrative MFA resets
        self::assertFalse($policy->canResetUserMfa($carrier, UserRole::Leitung));
        self::assertFalse($policy->canResetUserMfa($leitung, UserRole::Mitarbeiter));
    }
}
