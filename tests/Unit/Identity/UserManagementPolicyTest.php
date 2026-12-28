<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\LastSuperAdminProtectionException;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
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
        $facilityA = new FacilitySummary(FacilityId::fromString('01950000-0000-7000-8000-00000000f001'), 'Kita A', FacilityType::Kita, 2026, carrierId: $carrierA);
        $facilityB = new FacilitySummary(FacilityId::fromString('01950000-0000-7000-8000-00000000f002'), 'Kita B', FacilityType::Kita, 2026, carrierId: $carrierB);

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
        $facility = new FacilitySummary($facilityId, 'Kita Leitung', FacilityType::Kita, 2026);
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
        self::assertFalse($this->policy->canManageTargetRole($leitung, UserRole::RegionalLead));
    }

    public function testCarrierAndRegionalLeadAccountHierarchyAndDelegation(): void
    {
        $carrierA = CarrierId::fromString('01950000-0000-7000-8000-00000000c001');
        $carrierB = CarrierId::fromString('01950000-0000-7000-8000-00000000c002');
        $facilityA1 = new FacilitySummary(FacilityId::fromString('01950000-0000-7000-8000-00000000f101'), 'Kita A1', FacilityType::Kita, 2026, carrierId: $carrierA);
        $facilityA2 = new FacilitySummary(FacilityId::fromString('01950000-0000-7000-8000-00000000f102'), 'Kita A2', FacilityType::Kita, 2026, carrierId: $carrierA);
        $facilityB1 = new FacilitySummary(FacilityId::fromString('01950000-0000-7000-8000-00000000f201'), 'Kita B1', FacilityType::Kita, 2026, carrierId: $carrierB);

        $carrierUser = $this->makeUser('01950000-0000-7000-8000-000000000050', 'carrier@example.test', UserRole::Carrier, carrierId: $carrierA);
        $regionalLead = $this->makeUser('01950000-0000-7000-8000-000000000051', 'regional@example.test', UserRole::RegionalLead, carrierId: $carrierA);
        $regionalLeadForeign = $this->makeUser('01950000-0000-7000-8000-000000000052', 'regional-b@example.test', UserRole::RegionalLead, carrierId: $carrierB);
        $leitungA1 = $this->makeUser('01950000-0000-7000-8000-000000000053', 'leitung-a1@example.test', UserRole::Leitung, facilityId: $facilityA1->id);
        $leitungA2 = $this->makeUser('01950000-0000-7000-8000-000000000054', 'leitung-a2@example.test', UserRole::Leitung, facilityId: $facilityA2->id);

        $lookup = new readonly class($facilityA1->id) implements RegionalLeadScopeLookupInterface {
            public function __construct(private FacilityId $assigned)
            {
            }

            public function findAssignedFacilityIds(UserId $userId): array
            {
                return [$this->assigned];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                return $facilityId->equals($this->assigned);
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                return [];
            }
        };

        $policy = new UserManagementPolicy($lookup);

        // Carrier can create/manage RegionalLead in own carrier + delegate FacilityManageMailSettings
        self::assertTrue($policy->canManageTargetRole($carrierUser, UserRole::RegionalLead));
        self::assertTrue($policy->canManageUser($carrierUser, $regionalLead));
        self::assertFalse($policy->canManageUser($carrierUser, $regionalLeadForeign));
        $policy->assertCanCreateUser($carrierUser, UserRole::RegionalLead, $carrierA, null, [Permission::FacilityManageMailSettings]);
        self::addToAssertionCount(1);

        // Carrier cannot create RegionalLead for foreign carrier
        try {
            $policy->assertCanCreateUser($carrierUser, UserRole::RegionalLead, $carrierB, null);
            self::fail('Carrier A must not create RegionalLead for Carrier B.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // RegionalLead can create/manage Leitung/Planer/Mitarbeiter ONLY in assigned facility A1
        self::assertSame(
            [UserRole::Leitung, UserRole::Planer, UserRole::Mitarbeiter],
            $policy->creatableRolesFor($regionalLead),
        );
        self::assertTrue($policy->canManageUser($regionalLead, $leitungA1, $facilityA1));
        self::assertFalse($policy->canManageUser($regionalLead, $leitungA2, $facilityA2));
        self::assertFalse($policy->canManageUser($regionalLead, $carrierUser));
        self::assertFalse($policy->canManageTargetRole($regionalLead, UserRole::RegionalLead));
        self::assertFalse($policy->canManageTargetRole($regionalLead, UserRole::Carrier));

        $policy->assertCanCreateUser($regionalLead, UserRole::Leitung, null, $facilityA1);
        self::addToAssertionCount(1);

        // RegionalLead without FacilityManageMailSettings cannot delegate it to Leitung
        try {
            $policy->assertCanCreateUser($regionalLead, UserRole::Leitung, null, $facilityA1, [Permission::FacilityManageMailSettings]);
            self::fail('RegionalLead without FacilityManageMailSettings must not delegate it.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // RegionalLead cannot create user in unassigned same-carrier facility A2 or foreign carrier B1
        foreach ([$facilityA2, $facilityB1] as $forbiddenFacility) {
            try {
                $policy->assertCanCreateUser($regionalLead, UserRole::Mitarbeiter, null, $forbiddenFacility);
                self::fail('RegionalLead must not manage unassigned facility.');
            } catch (PrivilegeEscalationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testNonSystemAdminCanModifyUserWithUnchangedPermissionGroupAndRoleOnly(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-00000000f099');
        $facility = new FacilitySummary($facilityId, 'Kita Gruppe', FacilityType::Kita, 2026);
        $leitung = $this->makeUser('01950000-0000-7000-8000-000000000090', 'leitung-grp@example.test', UserRole::Leitung, facilityId: $facilityId);
        $admin = $this->makeUser('01950000-0000-7000-8000-000000000091', 'admin-grp@example.test', UserRole::Admin);
        $mitarbeiter = $this->makeUser('01950000-0000-7000-8000-000000000092', 'ma-grp@example.test', UserRole::Mitarbeiter, facilityId: $facilityId);

        $groupA = new PermissionGroupEntity('01950000-0000-7000-8000-000000000901', 'ma_custom_a', 'MA Gruppe A', null, UserRole::Mitarbeiter, [Permission::ScheduleViewPublic]);
        $groupB = new PermissionGroupEntity('01950000-0000-7000-8000-000000000902', 'ma_custom_b', 'MA Gruppe B', null, UserRole::Mitarbeiter, [Permission::ScheduleViewPublic]);
        $mitarbeiter->assignPermissionGroup($groupA);

        // Unchanged permission group + unchanged role -> allowed for Leitung
        $this->policy->assertCanModifyUser($leitung, $mitarbeiter, $facility, UserRole::Mitarbeiter, null, $facility, [], $groupA, 2);
        self::addToAssertionCount(1);

        // Different permission group with same role -> blocked for Leitung
        try {
            $this->policy->assertCanModifyUser($leitung, $mitarbeiter, $facility, UserRole::Mitarbeiter, null, $facility, [], $groupB, 2);
            self::fail('Leitung must not change an existing permission group.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // Role change while keeping the same permission group -> blocked for Leitung
        try {
            $this->policy->assertCanModifyUser($leitung, $mitarbeiter, $facility, UserRole::Planer, null, $facility, [], $groupA, 2);
            self::fail('Leitung must not change role on a user carrying a permission group.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // Admin changing role while passing mismatched group -> InvalidArgumentException
        try {
            $this->policy->assertCanModifyUser($admin, $mitarbeiter, $facility, UserRole::Planer, null, $facility, [], $groupA, 2);
            self::fail('Admin must not keep a Mitarbeiter permission group when changing role to Planer.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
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
