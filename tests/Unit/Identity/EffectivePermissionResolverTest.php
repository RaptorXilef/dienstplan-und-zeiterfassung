<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\EffectivePermissionResolver;
use PHPUnit\Framework\TestCase;

final class EffectivePermissionResolverTest extends TestCase
{
    public function testSuperAdminHasAllPermissionsWhileAdminExcludesSuperAdminControls(): void
    {
        $superPerms = EffectivePermissionResolver::resolve(UserRole::SuperAdmin);
        self::assertCount(count(Permission::cases()), $superPerms);

        $adminPerms = EffectivePermissionResolver::resolve(UserRole::Admin);
        self::assertNotContains(Permission::SystemManageSuperAdmins, $adminPerms);
        self::assertNotContains(Permission::SystemManagePermissionGroups, $adminPerms);
        self::assertNotContains(Permission::SystemViewAuditLog, $adminPerms);
        self::assertContains(Permission::FacilityCreate, $adminPerms);
        self::assertContains(Permission::CarrierManage, $adminPerms);
        self::assertContains(Permission::StaffDelete, $adminPerms);
    }

    public function testCarrierDefaultIsReadOnlyPlusAccountAndStaffCreateUntilWriteDelegated(): void
    {
        $defaultCarrier = EffectivePermissionResolver::resolve(UserRole::Carrier);

        self::assertContains(Permission::FacilityView, $defaultCarrier);
        self::assertContains(Permission::FacilityManageMailSettings, $defaultCarrier);
        self::assertContains(Permission::FacilityExportData, $defaultCarrier);
        self::assertContains(Permission::StaffViewSensitiveData, $defaultCarrier);
        self::assertContains(Permission::ScheduleViewSensitive, $defaultCarrier);
        self::assertContains(Permission::ReportViewAnnual, $defaultCarrier);
        self::assertContains(Permission::AccountManageLeitung, $defaultCarrier);
        self::assertContains(Permission::AccountManageFacilityUsers, $defaultCarrier);
        self::assertContains(Permission::StaffCreate, $defaultCarrier);
        self::assertContains(Permission::TimeTrackingViewAll, $defaultCarrier);

        // Write permissions MUST NOT be active by default
        self::assertNotContains(Permission::FacilityManageSettings, $defaultCarrier);
        self::assertNotContains(Permission::StaffEdit, $defaultCarrier);
        self::assertNotContains(Permission::StaffDelete, $defaultCarrier);
        self::assertNotContains(Permission::ScheduleEdit, $defaultCarrier);
        self::assertNotContains(Permission::ReportRunYearRollover, $defaultCarrier);
        self::assertNotContains(Permission::TimeTrackingEditRetroactive, $defaultCarrier);

        // With explicit delegation by Admin/Superadmin
        $writeCarrier = EffectivePermissionResolver::resolve(
            role: UserRole::Carrier,
            groupPermissions: null,
            delegatedPermissions: [
                Permission::FacilityManageSettings,
                Permission::ScheduleEdit,
                Permission::TimeTrackingEditRetroactive,
                Permission::SystemManageSuperAdmins, // must be clamped out!
                Permission::CarrierManage, // must be clamped out!
            ],
        );

        self::assertContains(Permission::FacilityManageSettings, $writeCarrier);
        self::assertContains(Permission::ScheduleEdit, $writeCarrier);
        self::assertContains(Permission::TimeTrackingEditRetroactive, $writeCarrier);
        self::assertNotContains(Permission::SystemManageSuperAdmins, $writeCarrier);
        self::assertNotContains(Permission::CarrierManage, $writeCarrier);
    }

    public function testPlanerDefaultAndDelegatedPermissionsStrictlyClampStaffDelete(): void
    {
        $defaultPlaner = EffectivePermissionResolver::resolve(UserRole::Planer);

        self::assertContains(Permission::FacilityView, $defaultPlaner);
        self::assertContains(Permission::StaffViewPlanningData, $defaultPlaner);
        self::assertContains(Permission::ScheduleViewPublic, $defaultPlaner);
        self::assertContains(Permission::ScheduleEdit, $defaultPlaner);
        self::assertContains(Permission::TimeTrackingClockOwn, $defaultPlaner);
        self::assertContains(Permission::TimeTrackingViewAll, $defaultPlaner);
        self::assertNotContains(Permission::StaffCreate, $defaultPlaner);
        self::assertNotContains(Permission::StaffEdit, $defaultPlaner);
        self::assertNotContains(Permission::StaffDelete, $defaultPlaner);
        self::assertNotContains(Permission::TimeTrackingEditRetroactive, $defaultPlaner);

        $delegatedPlaner = EffectivePermissionResolver::resolve(
            role: UserRole::Planer,
            groupPermissions: null,
            delegatedPermissions: [
                Permission::StaffCreate,
                Permission::StaffEdit,
                Permission::TimeTrackingEditRetroactive,
                Permission::StaffDelete, // strictly forbidden for Planer!
                Permission::StaffViewSensitiveData, // strictly forbidden for Planer!
            ],
        );

        self::assertContains(Permission::StaffCreate, $delegatedPlaner);
        self::assertContains(Permission::StaffEdit, $delegatedPlaner);
        self::assertContains(Permission::TimeTrackingEditRetroactive, $delegatedPlaner);
        self::assertNotContains(Permission::StaffDelete, $delegatedPlaner);
        self::assertNotContains(Permission::StaffViewSensitiveData, $delegatedPlaner);
    }

    public function testCustomPermissionGroupOverridesDefaultsWithinRoleCeiling(): void
    {
        $customLeitung = EffectivePermissionResolver::resolve(
            role: UserRole::Leitung,
            groupPermissions: [
                Permission::FacilityView,
                Permission::ScheduleViewPublic,
                Permission::SystemManageSuperAdmins, // exceeds ceiling -> clamped
            ],
        );

        self::assertSame([Permission::FacilityView, Permission::ScheduleViewPublic], $customLeitung);
    }

    public function testRegionalLeadDefaultsAndDelegatableFacilityMailSettings(): void
    {
        $defaultRegional = EffectivePermissionResolver::resolve(UserRole::RegionalLead);

        self::assertContains(Permission::FacilityCreate, $defaultRegional);
        self::assertContains(Permission::FacilityView, $defaultRegional);
        self::assertContains(Permission::FacilityManageSettings, $defaultRegional);
        self::assertContains(Permission::FacilityExportData, $defaultRegional);
        self::assertContains(Permission::AccountManageLeitung, $defaultRegional);
        self::assertContains(Permission::AccountManageFacilityUsers, $defaultRegional);
        self::assertContains(Permission::StaffDelete, $defaultRegional);
        self::assertContains(Permission::ScheduleEdit, $defaultRegional);
        self::assertContains(Permission::AbsenceRequestManage, $defaultRegional);
        self::assertNotContains(Permission::FacilityManageMailSettings, $defaultRegional);
        self::assertNotContains(Permission::CarrierManage, $defaultRegional);
        self::assertNotContains(Permission::SystemManageSuperAdmins, $defaultRegional);

        $delegatedRegional = EffectivePermissionResolver::resolve(
            role: UserRole::RegionalLead,
            groupPermissions: null,
            delegatedPermissions: [
                Permission::FacilityManageMailSettings,
                Permission::CarrierManage, // clamped out!
                Permission::SystemManageSuperAdmins, // clamped out!
            ],
        );

        self::assertContains(Permission::FacilityManageMailSettings, $delegatedRegional);
        self::assertNotContains(Permission::CarrierManage, $delegatedRegional);
        self::assertNotContains(Permission::SystemManageSuperAdmins, $delegatedRegional);
    }
}
