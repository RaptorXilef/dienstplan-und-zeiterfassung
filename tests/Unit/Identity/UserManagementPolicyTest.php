<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\LastSuperAdminProtectionException;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class UserManagementPolicyTest extends TestCase
{
    private UserManagementPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new UserManagementPolicy();
    }

    public function testAdminCannotCreateModifyDeactivateOrDeleteSuperAdmin(): void
    {
        $admin = $this->makeUser('01950000-0000-7000-8000-000000000001', 'admin@example.test', UserRole::Admin);
        $superAdmin = $this->makeUser('01950000-0000-7000-8000-000000000002', 'super@example.test', UserRole::SuperAdmin);

        self::assertFalse($this->policy->canManageTargetRole($admin, UserRole::SuperAdmin));
        self::assertFalse($this->policy->canManageUser($admin, $superAdmin));

        try {
            $this->policy->assertCanCreateUser($admin, UserRole::SuperAdmin, null, null);
            self::fail('Admin must not create SuperAdmin.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->policy->assertCanModifyUser($admin, $superAdmin, null, UserRole::Admin, null, null, [], null, 2);
            self::fail('Admin must not modify SuperAdmin.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->policy->assertCanToggleActive($admin, $superAdmin, null, false, 2);
            self::fail('Admin must not deactivate SuperAdmin.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->policy->assertCanDeleteUser($admin, $superAdmin, null, 2);
            self::fail('Admin must not delete SuperAdmin.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }
    }

    public function testSuperAdminCanManageAnotherSuperAdminWhenMoreThanOneActiveExists(): void
    {
        $super1 = $this->makeUser('01950000-0000-7000-8000-000000000010', 'super1@example.test', UserRole::SuperAdmin);
        $super2 = $this->makeUser('01950000-0000-7000-8000-000000000011', 'super2@example.test', UserRole::SuperAdmin);

        self::assertTrue($this->policy->canManageTargetRole($super1, UserRole::SuperAdmin));
        self::assertTrue($this->policy->canManageUser($super1, $super2));

        $this->policy->assertCanCreateUser($super1, UserRole::SuperAdmin, null, null);
        $this->policy->assertCanModifyUser($super1, $super2, null, UserRole::SuperAdmin, null, null, [], null, 2);
        $this->policy->assertCanToggleActive($super1, $super2, null, false, 2);
        $this->policy->assertCanDeleteUser($super1, $super2, null, 2);
        self::addToAssertionCount(4);
    }

    public function testLastSuperAdminGuardBlocksDeactivatingDeletingAndDemoting(): void
    {
        $super1 = $this->makeUser('01950000-0000-7000-8000-000000000020', 'super1@example.test', UserRole::SuperAdmin);
        $super2 = $this->makeUser('01950000-0000-7000-8000-000000000021', 'super2@example.test', UserRole::SuperAdmin);

        // Deactivate last active SuperAdmin
        try {
            $this->policy->assertCanToggleActive($super1, $super2, null, false, 1);
            self::fail('Last active SuperAdmin must not be deactivated.');
        } catch (LastSuperAdminProtectionException) {
            self::addToAssertionCount(1);
        }

        // Delete last active SuperAdmin
        try {
            $this->policy->assertCanDeleteUser($super1, $super2, null, 1);
            self::fail('Last active SuperAdmin must not be deleted.');
        } catch (LastSuperAdminProtectionException) {
            self::addToAssertionCount(1);
        }

        // Demote last active SuperAdmin
        try {
            $this->policy->assertCanModifyUser($super1, $super2, null, UserRole::Admin, null, null, [], null, 1);
            self::fail('Last active SuperAdmin must not be demoted.');
        } catch (LastSuperAdminProtectionException) {
            self::addToAssertionCount(1);
        }
    }

    public function testCarrierCannotSelfGrantWritePermissionsOrManageForeignFacility(): void
    {
        $carrierA = CarrierId::fromString('01950000-0000-7000-8000-00000000c001');
        $carrierB = CarrierId::fromString('01950000-0000-7000-8000-00000000c002');
        $facilityA = new FacilitySummary(FacilityId::fromString('01950000-0000-7000-8000-00000000f001'), 'Kita A', FacilityType::Kita, 2026, FacilityStorageMode::Database, carrierId: $carrierA);
        $facilityB = new FacilitySummary(FacilityId::fromString('01950000-0000-7000-8000-00000000f002'), 'Kita B', FacilityType::Kita, 2026, FacilityStorageMode::Database, carrierId: $carrierB);

        $carrierUser = $this->makeUser('01950000-0000-7000-8000-000000000030', 'carrier-a@example.test', UserRole::Carrier, carrierId: $carrierA);

        // Carrier CAN create Leitung in own carrier facility
        $this->policy->assertCanCreateUser($carrierUser, UserRole::Leitung, null, $facilityA);
        self::addToAssertionCount(1);

        // Carrier CANNOT create Leitung in foreign carrier facility
        try {
            $this->policy->assertCanCreateUser($carrierUser, UserRole::Leitung, null, $facilityB);
            self::fail('Carrier A must not manage Carrier B facility.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // Carrier CANNOT self-grant Carrier write permissions
        try {
            $this->policy->assertCanGrantDelegatedPermissions($carrierUser, UserRole::Carrier, [Permission::ScheduleEdit]);
            self::fail('Carrier must not grant write permissions to Carrier.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // Read-only Carrier CANNOT delegate StaffEdit to Planer because Carrier itself lacks StaffEdit
        try {
            $this->policy->assertCanCreateUser($carrierUser, UserRole::Planer, null, $facilityA, [Permission::StaffEdit]);
            self::fail('Read-only Carrier must not grant StaffEdit it does not possess.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }
    }

    public function testLeitungCanDelegateStaffCreateAndEditToPlanerButNeverStaffDelete(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-00000000f010');
        $facility = new FacilitySummary($facilityId, 'Kita Leitung', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $leitung = $this->makeUser('01950000-0000-7000-8000-000000000040', 'leitung@example.test', UserRole::Leitung, facilityId: $facilityId);

        // Allowed: StaffCreate + StaffEdit for Planer
        $this->policy->assertCanCreateUser($leitung, UserRole::Planer, null, $facility, [Permission::StaffCreate, Permission::StaffEdit]);
        self::addToAssertionCount(1);

        // Forbidden: StaffDelete for Planer
        try {
            $this->policy->assertCanCreateUser($leitung, UserRole::Planer, null, $facility, [Permission::StaffDelete]);
            self::fail('Leitung must never delegate StaffDelete to Planer.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // Forbidden: Leitung cannot create another Leitung
        self::assertFalse($this->policy->canManageTargetRole($leitung, UserRole::Leitung));
    }

    private function makeUser(
        string $id,
        string $email,
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
    ): UserEntity {
        return new UserEntity(
            id: UserId::fromString($id),
            email: $email,
            displayName: $role->label(),
            passwordHash: 'hash',
            role: $role,
            facilityId: $facilityId,
            carrierId: $carrierId,
        );
    }
}
