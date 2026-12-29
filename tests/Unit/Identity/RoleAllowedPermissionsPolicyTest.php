<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\RoleAllowedPermissionsPolicy;
use PHPUnit\Framework\TestCase;

final class RoleAllowedPermissionsPolicyTest extends TestCase
{
    public function testSuperAdminAllowsAllPermissions(): void
    {
        $policy = new RoleAllowedPermissionsPolicy();

        self::assertCount(count(Permission::cases()), $policy->allowedForRole(UserRole::SuperAdmin));
        foreach (Permission::cases() as $permission) {
            self::assertTrue($policy->isAllowedForRole(UserRole::SuperAdmin, $permission));
        }
    }

    public function testAdminExcludesSuperAdminOnlySystemPermissions(): void
    {
        $policy = new RoleAllowedPermissionsPolicy();

        self::assertTrue($policy->isAllowedForRole(UserRole::Admin, Permission::CarrierManage));
        self::assertTrue($policy->isAllowedForRole(UserRole::Admin, Permission::FacilityCreate));
        self::assertFalse($policy->isAllowedForRole(UserRole::Admin, Permission::SystemManageSuperAdmins));
        self::assertFalse($policy->isAllowedForRole(UserRole::Admin, Permission::SystemManagePermissionGroups));
        self::assertFalse($policy->isAllowedForRole(UserRole::Admin, Permission::SystemViewAuditLog));
    }

    public function testCarrierAllowsDefaultsAndDelegatableWritePermissionsOnly(): void
    {
        $policy = new RoleAllowedPermissionsPolicy();

        self::assertTrue($policy->isAllowedForRole(UserRole::Carrier, Permission::FacilityView));
        self::assertTrue($policy->isAllowedForRole(UserRole::Carrier, Permission::FacilityCreate));
        self::assertTrue($policy->isAllowedForRole(UserRole::Carrier, Permission::FacilityManageSettings));
        self::assertTrue($policy->isAllowedForRole(UserRole::Carrier, Permission::ScheduleEdit));
        self::assertTrue($policy->isAllowedForRole(UserRole::Carrier, Permission::AbsenceRequestManage));
        self::assertFalse($policy->isAllowedForRole(UserRole::Carrier, Permission::CarrierManage));
        self::assertFalse($policy->isAllowedForRole(UserRole::Carrier, Permission::SystemManageSuperAdmins));
    }

    public function testRegionalLeadAllowsOperationalDefaultsAndDelegatableMailOnly(): void
    {
        $policy = new RoleAllowedPermissionsPolicy();

        self::assertTrue($policy->isAllowedForRole(UserRole::RegionalLead, Permission::FacilityCreate));
        self::assertTrue($policy->isAllowedForRole(UserRole::RegionalLead, Permission::FacilityManageSettings));
        self::assertTrue($policy->isAllowedForRole(UserRole::RegionalLead, Permission::FacilityManageMailSettings));
        self::assertTrue($policy->isAllowedForRole(UserRole::RegionalLead, Permission::FacilityExportData));
        self::assertTrue($policy->isAllowedForRole(UserRole::RegionalLead, Permission::AccountManageLeitung));
        self::assertTrue($policy->isAllowedForRole(UserRole::RegionalLead, Permission::AccountManageFacilityUsers));
        self::assertTrue($policy->isAllowedForRole(UserRole::RegionalLead, Permission::StaffDelete));
        self::assertFalse($policy->isAllowedForRole(UserRole::RegionalLead, Permission::CarrierManage));
        self::assertFalse($policy->isAllowedForRole(UserRole::RegionalLead, Permission::SystemManageSuperAdmins));
        self::assertFalse($policy->isAllowedForRole(UserRole::RegionalLead, Permission::SystemManagePermissionGroups));
        self::assertFalse($policy->isAllowedForRole(UserRole::RegionalLead, Permission::SystemViewAuditLog));
        self::assertFalse($policy->isAllowedForRole(UserRole::RegionalLead, Permission::TimeTrackingClockOwn));
    }

    public function testLeitungAllowsFacilityPermissionsButNoGlobalAdminPermissions(): void
    {
        $policy = new RoleAllowedPermissionsPolicy();

        self::assertTrue($policy->isAllowedForRole(UserRole::Leitung, Permission::FacilityManageSettings));
        self::assertTrue($policy->isAllowedForRole(UserRole::Leitung, Permission::StaffDelete));
        self::assertTrue($policy->isAllowedForRole(UserRole::Leitung, Permission::AccountManageFacilityUsers));
        self::assertFalse($policy->isAllowedForRole(UserRole::Leitung, Permission::AccountManageLeitung));
        self::assertFalse($policy->isAllowedForRole(UserRole::Leitung, Permission::CarrierManage));
        self::assertFalse($policy->isAllowedForRole(UserRole::Leitung, Permission::FacilityCreate));
    }

    public function testPlanerNeverAllowsStaffDeleteOrSettingsOrSystemAdminPermissions(): void
    {
        $policy = new RoleAllowedPermissionsPolicy();

        self::assertTrue($policy->isAllowedForRole(UserRole::Planer, Permission::ScheduleEdit));
        self::assertTrue($policy->isAllowedForRole(UserRole::Planer, Permission::StaffCreate));
        self::assertTrue($policy->isAllowedForRole(UserRole::Planer, Permission::StaffEdit));
        self::assertTrue($policy->isAllowedForRole(UserRole::Planer, Permission::TimeTrackingEditRetroactive));
        self::assertFalse($policy->isAllowedForRole(UserRole::Planer, Permission::FacilityExportData));

        self::assertFalse($policy->isAllowedForRole(UserRole::Planer, Permission::StaffDelete));
        self::assertFalse($policy->isAllowedForRole(UserRole::Planer, Permission::FacilityManageSettings));
        self::assertFalse($policy->isAllowedForRole(UserRole::Planer, Permission::SystemManageSuperAdmins));

        $this->expectException(\InvalidArgumentException::class);
        $policy->assertAllowedForRole(UserRole::Planer, [Permission::ScheduleEdit, Permission::StaffDelete]);
    }

    public function testMitarbeiterAllowsOnlyOwnAndPublicPermissions(): void
    {
        $policy = new RoleAllowedPermissionsPolicy();

        self::assertTrue($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::FacilityView));
        self::assertTrue($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::ScheduleViewPublic));
        self::assertTrue($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::EmployeeViewOwnRecords));
        self::assertTrue($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::TimeTrackingClockOwn));
        self::assertTrue($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::AbsenceRequestSubmitOwn));
        self::assertTrue($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::DayEventSubmitOwn));

        self::assertFalse($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::ScheduleEdit));
        self::assertFalse($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::StaffViewPlanningData));
        self::assertFalse($policy->isAllowedForRole(UserRole::Mitarbeiter, Permission::StaffDelete));
    }
}
