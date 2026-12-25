<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class RoleDefaultPermissions
{
    /**
     * Deterministic default permissions for each of the 7 role tiers when no custom permission group overrides them.
     *
     * @return list<Permission>
     */
    public static function forRole(UserRole $role): array
    {
        return match ($role) {
            UserRole::SuperAdmin => Permission::cases(),

            UserRole::Admin => [
                Permission::FacilityCreate,
                Permission::CarrierManage,
                Permission::FacilityView,
                Permission::FacilityManageSettings,
                Permission::FacilityManageMailSettings,
                Permission::FacilityExportData,
                Permission::AccountManageLeitung,
                Permission::AccountManageFacilityUsers,
                Permission::StaffViewPlanningData,
                Permission::StaffViewSensitiveData,
                Permission::StaffCreate,
                Permission::StaffEdit,
                Permission::StaffDelete,
                Permission::ScheduleViewPublic,
                Permission::ScheduleViewSensitive,
                Permission::ScheduleEdit,
                Permission::EmployeeViewOwnRecords,
                Permission::ReportViewAnnual,
                Permission::ReportRunYearRollover,
                Permission::TimeTrackingClockOwn,
                Permission::TimeTrackingViewAll,
                Permission::TimeTrackingEditRetroactive,
                Permission::OvertimeCreditManage,
                Permission::AbsenceRequestSubmitOwn,
                Permission::AbsenceRequestManage,
                Permission::DayEventSubmitOwn,
            ],

            UserRole::Carrier => [
                Permission::FacilityView,
                Permission::FacilityManageMailSettings,
                Permission::FacilityExportData,
                Permission::AccountManageLeitung,
                Permission::AccountManageFacilityUsers,
                Permission::StaffViewPlanningData,
                Permission::StaffViewSensitiveData,
                Permission::StaffCreate,
                Permission::ScheduleViewPublic,
                Permission::ScheduleViewSensitive,
                Permission::ReportViewAnnual,
                Permission::TimeTrackingViewAll,
            ],

            UserRole::RegionalLead => [
                Permission::FacilityCreate,
                Permission::FacilityView,
                Permission::FacilityManageSettings,
                Permission::FacilityExportData,
                Permission::AccountManageLeitung,
                Permission::AccountManageFacilityUsers,
                Permission::StaffViewPlanningData,
                Permission::StaffViewSensitiveData,
                Permission::StaffCreate,
                Permission::StaffEdit,
                Permission::StaffDelete,
                Permission::ScheduleViewPublic,
                Permission::ScheduleViewSensitive,
                Permission::ScheduleEdit,
                Permission::ReportViewAnnual,
                Permission::ReportRunYearRollover,
                Permission::TimeTrackingViewAll,
                Permission::TimeTrackingEditRetroactive,
                Permission::OvertimeCreditManage,
                Permission::AbsenceRequestManage,
            ],

            UserRole::Leitung => [
                Permission::FacilityView,
                Permission::FacilityManageSettings,
                Permission::AccountManageFacilityUsers,
                Permission::StaffViewPlanningData,
                Permission::StaffViewSensitiveData,
                Permission::StaffCreate,
                Permission::StaffEdit,
                Permission::StaffDelete,
                Permission::ScheduleViewPublic,
                Permission::ScheduleViewSensitive,
                Permission::ScheduleEdit,
                Permission::ReportViewAnnual,
                Permission::ReportRunYearRollover,
                Permission::TimeTrackingClockOwn,
                Permission::TimeTrackingViewAll,
                Permission::TimeTrackingEditRetroactive,
                Permission::OvertimeCreditManage,
                Permission::AbsenceRequestSubmitOwn,
                Permission::AbsenceRequestManage,
                Permission::DayEventSubmitOwn,
            ],

            UserRole::Planer => [
                Permission::FacilityView,
                Permission::StaffViewPlanningData,
                Permission::ScheduleViewPublic,
                Permission::ScheduleEdit,
                Permission::EmployeeViewOwnRecords,
                Permission::TimeTrackingClockOwn,
                Permission::TimeTrackingViewAll,
                Permission::AbsenceRequestSubmitOwn,
                Permission::DayEventSubmitOwn,
            ],

            UserRole::Mitarbeiter => [
                Permission::FacilityView,
                Permission::ScheduleViewPublic,
                Permission::EmployeeViewOwnRecords,
                Permission::TimeTrackingClockOwn,
                Permission::AbsenceRequestSubmitOwn,
                Permission::DayEventSubmitOwn,
            ],
        };
    }
}
