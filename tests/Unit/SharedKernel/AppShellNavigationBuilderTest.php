<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OrganizationTerminology;
use App\Contracts\Facility\TerminologyContextProviderInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\SharedKernel\Infrastructure\Twig\Navigation\AppShellNavigation;
use App\SharedKernel\Infrastructure\Twig\Navigation\AppShellNavigationBuilder;
use App\SharedKernel\Infrastructure\Twig\Navigation\FacilitySwitcherItem;
use App\SharedKernel\Infrastructure\Twig\Navigation\NavGroup;
use App\SharedKernel\Infrastructure\Twig\Navigation\NavItem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class AppShellNavigationBuilderTest extends TestCase
{
    private const string CARRIER_A = '019b3000-0000-7000-8000-000000000001';
    private const string CARRIER_B = '019b3000-0000-7000-8000-000000000002';
    private const string FACILITY_A = '019b3000-0000-7000-8000-000000000011';
    private const string FACILITY_B = '019b3000-0000-7000-8000-000000000012';
    private const string STAFF_OWN = '019b3000-0000-7000-8000-000000000021';
    private const string STAFF_OTHER = '019b3000-0000-7000-8000-000000000022';

    public function testSuperAdminSeesSystemAndGlobalAdminAndSwitchesAllFacilities(): void
    {
        $actor = $this->makeActor(
            role: UserRole::SuperAdmin,
            permissions: Permission::cases(),
        );
        $builder = $this->createBuilder($actor, [$this->makeFacility(self::FACILITY_A, 'Kita A', self::CARRIER_A), $this->makeFacility(self::FACILITY_B, 'Kita B', self::CARRIER_B)]);

        $nav = $builder->build($this->makeRequest('app_admin_system_index'));

        self::assertSame(['system', 'global_admin'], $this->groupKeys($nav));
        self::assertTrue($nav->canSwitchFacilities);
        self::assertCount(2, $nav->switcherItems);
        self::assertSame(['Systemwartung'], $this->activeLabels($nav));
        self::assertContains('Begriffs-Katalog', $this->allLabels($nav));
        self::assertContains('Support-Tickets', $this->allLabels($nav));
        self::assertNoDuplicateHrefs($nav);

        // On carrier subroute, carrier context group appears and Traeger in global_admin is NOT active (still 1 active)
        $carrierMailNav = $builder->build($this->makeRequest('app_carrier_mail_settings_index', ['carrierId' => self::CARRIER_A]));
        self::assertSame(['system', 'global_admin', 'carrier'], $this->groupKeys($carrierMailNav));
        self::assertSame(['Traeger-E-Mail'], $this->activeLabels($carrierMailNav));
        self::assertNoDuplicateHrefs($carrierMailNav);
        self::assertValidSubmenuInvariants($carrierMailNav);

        // On facility subroute, SuperAdmin sees full expandable Reporting, Settings & Automation sub-items
        $facilityNav = $builder->build($this->makeRequest('app_reporting_timesheet_bulk', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['system', 'global_admin', 'facility_management', 'planning'], $this->groupKeys($facilityNav));
        self::assertSame(['Sammel-Zeiterfassung'], $this->activeLabels($facilityNav));
        self::assertSame('Sammel-Zeiterfassung', $facilityNav->activeSectionTitle);

        $reporting = $this->requireItem($facilityNav, 'reporting');
        self::assertFalse($reporting->isActive);
        self::assertTrue($reporting->hasActiveChild);
        self::assertSame('reporting', $reporting->subKey);
        self::assertSame([
            'Monats-Zeiterfassung',
            'Sammel-Zeiterfassung',
            'Bereichs- & Etagenplan',
            'Funktionsuebersicht',
            'Mitarbeiter-Kalender',
            'Jahreszusammenfassung',
            'Jahreswechsel',
        ], $this->childLabels($reporting));

        $settings = $this->requireItem($facilityNav, 'facility_settings');
        self::assertSame([
            'Notiz- & Code-Vorlagen',
            'E-Mail-Ausgang',
            'Datenexport',
        ], $this->childLabels($settings));

        $automation = $this->requireItem($facilityNav, 'automation');
        self::assertSame(['Auto-Planer'], $this->childLabels($automation));
        self::assertNoDuplicateHrefs($facilityNav);
        self::assertValidSubmenuInvariants($facilityNav);
    }

    public function testAdminNeverSeesSystemkonfigurationAndNeverSeesSelfService(): void
    {
        $adminPermissions = [
            Permission::CarrierManage,
            Permission::FacilityCreate,
            Permission::FacilityView,
            Permission::FacilityManageSettings,
            Permission::FacilityManageMailSettings,
            Permission::FacilityExportData,
            Permission::AccountManageLeitung,
            Permission::AccountManageFacilityUsers,
            Permission::StaffViewPlanningData,
            Permission::StaffViewSensitiveData,
            Permission::ScheduleViewPublic,
            Permission::ScheduleViewSensitive,
            Permission::ScheduleEdit,
            Permission::ReportViewAnnual,
            Permission::ReportRunYearRollover,
            Permission::TimeTrackingViewAll,
            Permission::AbsenceRequestManage,
            Permission::OvertimeCreditManage,
        ];
        $actor = $this->makeActor(role: UserRole::Admin, permissions: $adminPermissions);
        $builder = $this->createBuilder($actor, [$this->makeFacility(self::FACILITY_A, 'Kita A', self::CARRIER_A, timeTrackingEnabled: true)]);

        $globalNav = $builder->build($this->makeRequest('app_facility_index'));
        self::assertSame(['global_admin'], $this->groupKeys($globalNav));
        self::assertNotContains('system', $this->groupKeys($globalNav));
        self::assertNotContains('Begriffs-Katalog', $this->allLabels($globalNav));
        self::assertContains('Support-Tickets', $this->allLabels($globalNav));
        self::assertSame(['Einrichtungen'], $this->activeLabels($globalNav));

        $supportRouteNav = $builder->build($this->makeRequest('app_support_index'));
        self::assertTrue($supportRouteNav->isSupportActive);
        self::assertSame('Support / Fehler melden', $supportRouteNav->activeSectionTitle);

        $adminSupportNav = $builder->build($this->makeRequest('app_admin_support_show', ['id' => '019b3000-0000-7000-8000-000000000055']));
        self::assertSame(['Support-Tickets'], $this->activeLabels($adminSupportNav));
        self::assertFalse($adminSupportNav->isSupportActive);

        $facilityNav = $builder->build($this->makeRequest('app_facility_settings', ['id' => self::FACILITY_A]));
        self::assertSame(['global_admin', 'facility_management', 'planning'], $this->groupKeys($facilityNav));
        self::assertContains('Datenexport', $this->allLabels($facilityNav));
        self::assertNotContains('self_service', $this->groupKeys($facilityNav));
        self::assertSame(['Einstellungen'], $this->activeLabels($facilityNav));
        self::assertFalse($this->requireItem($facilityNav, 'facility_settings')->hasActiveChild);
        self::assertNoDuplicateHrefs($facilityNav);
        self::assertValidSubmenuInvariants($facilityNav);

        $mailSettingsNav = $builder->build($this->makeRequest('app_facility_mail_settings_index', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['E-Mail-Ausgang'], $this->activeLabels($mailSettingsNav));
        self::assertTrue($this->requireItem($mailSettingsNav, 'facility_settings')->hasActiveChild);
        self::assertFalse($this->requireItem($mailSettingsNav, 'facility_settings')->isActive);
        self::assertValidSubmenuInvariants($mailSettingsNav);
    }

    public function testCarrierSeesCarrierWorkspaceAndOnlyOwnCarrierFacilitiesInSwitcher(): void
    {
        $carrierPermissions = [
            Permission::FacilityView,
            Permission::FacilityManageMailSettings,
            Permission::FacilityExportData,
            Permission::AccountManageLeitung,
            Permission::AccountManageFacilityUsers,
            Permission::StaffViewPlanningData,
            Permission::StaffViewSensitiveData,
            Permission::ScheduleViewPublic,
            Permission::ScheduleViewSensitive,
            Permission::ReportViewAnnual,
        ];
        $actor = $this->makeActor(
            role: UserRole::Carrier,
            permissions: $carrierPermissions,
            carrierId: CarrierId::fromString(self::CARRIER_A),
        );
        $builder = $this->createBuilder($actor, [
            $this->makeFacility(self::FACILITY_A, 'Kita Traeger A', self::CARRIER_A),
            $this->makeFacility(self::FACILITY_B, 'Kita Traeger B', self::CARRIER_B),
        ]);

        $nav = $builder->build($this->makeRequest('app_facility_index'));
        self::assertSame(['carrier'], $this->groupKeys($nav));
        self::assertTrue($nav->canSwitchFacilities);
        self::assertCount(1, $nav->switcherItems);
        self::assertSame('Kita Traeger A', $nav->switcherItems[0]->name);
        self::assertSame(['Meine Einrichtungen'], $this->activeLabels($nav));
        self::assertContains('Funktionsuebersicht', $this->allLabels($nav));
        self::assertNotContains('Support-Tickets', $this->allLabels($nav));

        $carrierFunctionsNav = $builder->build($this->makeRequest('app_reporting_functions_carrier', ['carrierId' => self::CARRIER_A]));
        self::assertSame(['carrier'], $this->groupKeys($carrierFunctionsNav));
        self::assertSame(['Funktionsuebersicht'], $this->activeLabels($carrierFunctionsNav));
        self::assertNoDuplicateHrefs($carrierFunctionsNav);
        self::assertValidSubmenuInvariants($carrierFunctionsNav);

        // Carrier has FacilityManageMailSettings + FacilityExportData without FacilityManageSettings -> both stay flat top-level fallback
        $facilityNav = $builder->build($this->makeRequest('app_facility_export_index', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['carrier', 'facility_management', 'planning'], $this->groupKeys($facilityNav));
        self::assertContains('E-Mail-Ausgang', $this->allLabels($facilityNav));
        self::assertSame(['Datenexport'], $this->activeLabels($facilityNav));
        self::assertSame('Datenexport', $facilityNav->activeSectionTitle);
        self::assertFalse($this->requireItem($facilityNav, 'automation')->hasChildren());
        self::assertNotContains('Jahreswechsel', $this->allLabels($facilityNav));
        self::assertNoDuplicateHrefs($facilityNav);
        self::assertValidSubmenuInvariants($facilityNav);
    }

    public function testLeitungExportVisibilityDependsStrictlyOnDelegationAndLinkedSelfService(): void
    {
        $baseLeitungPermissions = [
            Permission::FacilityView,
            Permission::FacilityManageSettings,
            Permission::AccountManageFacilityUsers,
            Permission::StaffViewPlanningData,
            Permission::StaffViewSensitiveData,
            Permission::ScheduleViewPublic,
            Permission::ScheduleViewSensitive,
            Permission::ScheduleEdit,
            Permission::ReportViewAnnual,
            Permission::ReportRunYearRollover,
            Permission::EmployeeViewOwnRecords,
            Permission::TimeTrackingClockOwn,
            Permission::TimeTrackingViewAll,
            Permission::TimeTrackingEditRetroactive,
            Permission::OvertimeCreditManage,
            Permission::AbsenceRequestSubmitOwn,
            Permission::AbsenceRequestManage,
            Permission::DayEventSubmitOwn,
        ];

        $facility = $this->makeFacility(self::FACILITY_A, 'Kita Leitung', self::CARRIER_A, timeTrackingEnabled: true);

        // 1. Unlinked Leitung without FacilityExportData
        $unlinkedLeitung = $this->makeActor(
            role: UserRole::Leitung,
            permissions: $baseLeitungPermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: null,
        );
        $unlinkedNav = $this->createBuilder($unlinkedLeitung, [$facility])->build(
            $this->makeRequest('app_time_tracking_dashboard', ['facilityId' => self::FACILITY_A]),
        );

        self::assertSame(['facility_management', 'planning'], $this->groupKeys($unlinkedNav));
        self::assertNotContains('Datenexport', $this->allLabels($unlinkedNav));
        self::assertNotContains('E-Mail-Ausgang', $this->allLabels($unlinkedNav));
        self::assertNotContains('self_service', $this->groupKeys($unlinkedNav));
        self::assertFalse($unlinkedNav->canSwitchFacilities);
        self::assertSame(['Team-Stempeluhr'], $this->activeLabels($unlinkedNav));
        self::assertSame(['Notiz- & Code-Vorlagen'], $this->childLabels($this->requireItem($unlinkedNav, 'facility_settings')));
        self::assertNoDuplicateHrefs($unlinkedNav);
        self::assertValidSubmenuInvariants($unlinkedNav);

        // 2. Unlinked Leitung WITH delegated FacilityExportData + FacilityManageMailSettings (nested under Einstellungen)
        $delegatedLeitung = $this->makeActor(
            role: UserRole::Leitung,
            permissions: [...$baseLeitungPermissions, Permission::FacilityManageMailSettings, Permission::FacilityExportData],
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: null,
        );
        $delegatedNav = $this->createBuilder($delegatedLeitung, [$facility])->build(
            $this->makeRequest('app_facility_export_index', ['facilityId' => self::FACILITY_A]),
        );
        self::assertContains('Datenexport', $this->allLabels($delegatedNav));
        self::assertContains('E-Mail-Ausgang', $this->allLabels($delegatedNav));
        self::assertSame(['Notiz- & Code-Vorlagen', 'E-Mail-Ausgang', 'Datenexport'], $this->childLabels($this->requireItem($delegatedNav, 'facility_settings')));
        self::assertSame(['Datenexport'], $this->activeLabels($delegatedNav));
        self::assertTrue($this->requireItem($delegatedNav, 'facility_settings')->hasActiveChild);
        self::assertFalse($this->requireItem($delegatedNav, 'facility_settings')->isActive);
        self::assertValidSubmenuInvariants($delegatedNav);

        // 3. Linked Leitung (sees Mein Bereich, zero duplicate URLs, exact active child resolution)
        $linkedLeitung = $this->makeActor(
            role: UserRole::Leitung,
            permissions: $baseLeitungPermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: StaffId::fromString(self::STAFF_OWN),
        );
        $linkedBuilder = $this->createBuilder($linkedLeitung, [$facility]);

        $approvalsNav = $linkedBuilder->build($this->makeRequest('app_absence_requests_hub', ['facilityId' => self::FACILITY_A], ['tab' => 'approvals']));
        self::assertSame(['facility_management', 'planning', 'self_service'], $this->groupKeys($approvalsNav));
        self::assertSame(['Antraege & Kontingente'], $this->activeLabels($approvalsNav));
        self::assertNoDuplicateHrefs($approvalsNav);
        self::assertValidSubmenuInvariants($approvalsNav);

        $ownRequestsNav = $linkedBuilder->build($this->makeRequest('app_absence_requests_hub', ['facilityId' => self::FACILITY_A], ['tab' => 'requests']));
        self::assertSame(['Meine Antraege'], $this->activeLabels($ownRequestsNav));
        self::assertValidSubmenuInvariants($ownRequestsNav);

        $ownTimesheetNav = $linkedBuilder->build($this->makeRequest('app_reporting_timesheet', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OWN]));
        self::assertSame(['Meine Zeiterfassung'], $this->activeLabels($ownTimesheetNav));
        self::assertFalse($this->requireItem($ownTimesheetNav, 'reporting')->hasActiveChild);
        self::assertValidSubmenuInvariants($ownTimesheetNav);

        $otherTimesheetNav = $linkedBuilder->build($this->makeRequest('app_reporting_timesheet', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OTHER]));
        self::assertSame(['Monats-Zeiterfassung'], $this->activeLabels($otherTimesheetNav));
        self::assertTrue($this->requireItem($otherTimesheetNav, 'reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($otherTimesheetNav, 'reporting')->isActive);
        self::assertSame('Monats-Zeiterfassung', $otherTimesheetNav->activeSectionTitle);
        self::assertValidSubmenuInvariants($otherTimesheetNav);

        $ownCalendarNav = $linkedBuilder->build($this->makeRequest('app_calendar_month', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OWN]));
        self::assertSame(['Mein Kalender'], $this->activeLabels($ownCalendarNav));
        self::assertFalse($this->requireItem($ownCalendarNav, 'reporting')->hasActiveChild);
        self::assertValidSubmenuInvariants($ownCalendarNav);

        $otherCalendarNav = $linkedBuilder->build($this->makeRequest('app_calendar_month', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OTHER]));
        self::assertSame(['Mitarbeiter-Kalender'], $this->activeLabels($otherCalendarNav));
        self::assertTrue($this->requireItem($otherCalendarNav, 'reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($otherCalendarNav, 'reporting')->isActive);
        self::assertValidSubmenuInvariants($otherCalendarNav);

        $rolloverNav = $linkedBuilder->build($this->makeRequest('app_reporting_year_rollover_preview', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['Jahreswechsel'], $this->activeLabels($rolloverNav));
        self::assertTrue($this->requireItem($rolloverNav, 'reporting')->hasActiveChild);
        self::assertValidSubmenuInvariants($rolloverNav);
    }

    public function testPlanerExternalVsLinkedAndTeamTimeTrackingDelegation(): void
    {
        $basePlanerPermissions = [
            Permission::FacilityView,
            Permission::StaffViewPlanningData,
            Permission::ScheduleViewPublic,
            Permission::ScheduleEdit,
            Permission::EmployeeViewOwnRecords,
            Permission::TimeTrackingClockOwn,
            Permission::TimeTrackingViewAll,
            Permission::AbsenceRequestSubmitOwn,
            Permission::DayEventSubmitOwn,
        ];
        $facility = $this->makeFacility(self::FACILITY_A, 'Kita Planer', self::CARRIER_A, timeTrackingEnabled: true);

        // 1. External Planer (linkedStaffId = null) without TimeTrackingEditRetroactive or ScheduleViewSensitive
        $externalPlaner = $this->makeActor(
            role: UserRole::Planer,
            permissions: $basePlanerPermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: null,
        );
        $externalNav = $this->createBuilder($externalPlaner, [$facility])->build(
            $this->makeRequest('app_schedule_week', ['facilityId' => self::FACILITY_A]),
        );

        self::assertSame(['facility_management', 'planning'], $this->groupKeys($externalNav));
        self::assertNotContains('self_service', $this->groupKeys($externalNav));
        self::assertNotContains('Team-Stempeluhr', $this->allLabels($externalNav));
        self::assertContains('Planungs-Cockpit', $this->allLabels($externalNav));
        self::assertContains('Wochen-Planungsmatrix', $this->allLabels($externalNav));
        self::assertSame(
            ['Bereichs- & Etagenplan', 'Funktionsuebersicht', 'Mitarbeiter-Kalender'],
            $this->childLabels($this->requireItem($externalNav, 'reporting')),
        );
        self::assertNotContains('Monats-Zeiterfassung', $this->allLabels($externalNav));
        self::assertNotContains('Sammel-Zeiterfassung', $this->allLabels($externalNav));
        self::assertNotContains('Jahreszusammenfassung', $this->allLabels($externalNav));
        self::assertNotContains('Jahreswechsel', $this->allLabels($externalNav));
        self::assertSame(['Auto-Planer'], $this->childLabels($this->requireItem($externalNav, 'automation')));
        self::assertTrue($externalNav->isScheduleRoute);
        self::assertSame(['Wochen-Planungsmatrix'], $this->activeLabels($externalNav));
        self::assertNoDuplicateHrefs($externalNav);
        self::assertValidSubmenuInvariants($externalNav);

        // 2. Planer WITH delegated ScheduleViewSensitive still NEVER sees Sammel-Zeiterfassung
        $sensitivePlaner = $this->makeActor(
            role: UserRole::Planer,
            permissions: [...$basePlanerPermissions, Permission::ScheduleViewSensitive, Permission::TimeTrackingEditRetroactive],
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: null,
        );
        $delegatedNav = $this->createBuilder($sensitivePlaner, [$facility])->build(
            $this->makeRequest('app_time_tracking_overview', ['facilityId' => self::FACILITY_A]),
        );
        self::assertContains('Team-Stempeluhr', $this->allLabels($delegatedNav));
        self::assertContains('Monats-Zeiterfassung', $this->allLabels($delegatedNav));
        self::assertNotContains('Sammel-Zeiterfassung', $this->allLabels($delegatedNav));
        self::assertSame(['Team-Stempeluhr'], $this->activeLabels($delegatedNav));
        self::assertValidSubmenuInvariants($delegatedNav);

        // 3. Linked Planer sees Mein Bereich without duplicate URLs
        $linkedPlaner = $this->makeActor(
            role: UserRole::Planer,
            permissions: $basePlanerPermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: StaffId::fromString(self::STAFF_OWN),
        );
        $linkedNav = $this->createBuilder($linkedPlaner, [$facility])->build(
            $this->makeRequest('app_absence_requests_hub', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['facility_management', 'planning', 'self_service'], $this->groupKeys($linkedNav));
        self::assertContains('Mein Kalender', $this->allLabels($linkedNav));
        self::assertContains('Meine Stempeluhr', $this->allLabels($linkedNav));
        self::assertContains('Meine Antraege', $this->allLabels($linkedNav));
        self::assertContains('Meine Tagesereignisse', $this->allLabels($linkedNav));
        self::assertContains('Meine Zeiterfassung', $this->allLabels($linkedNav));
        self::assertSame(['Meine Antraege'], $this->activeLabels($linkedNav));
        self::assertNoDuplicateHrefs($linkedNav);
        self::assertValidSubmenuInvariants($linkedNav);
    }

    public function testMitarbeiterSeesOnlyMeinBereichTeamScheduleToggleAndUnlinkedSafetyNet(): void
    {
        $employeePermissions = [
            Permission::FacilityView,
            Permission::ScheduleViewPublic,
            Permission::EmployeeViewOwnRecords,
            Permission::TimeTrackingClockOwn,
            Permission::AbsenceRequestSubmitOwn,
            Permission::DayEventSubmitOwn,
        ];

        $facilityTeamOff = $this->makeFacility(
            self::FACILITY_A,
            'Kita MA Privat',
            self::CARRIER_A,
            timeTrackingEnabled: true,
            employeesCanViewTeamSchedule: false,
        );
        $facilityTeamOn = $this->makeFacility(
            self::FACILITY_A,
            'Kita MA Offen',
            self::CARRIER_A,
            timeTrackingEnabled: true,
            employeesCanViewTeamSchedule: true,
        );

        // 1. Linked Mitarbeiter with employeesCanViewTeamSchedule = false
        $linkedEmployee = $this->makeActor(
            role: UserRole::Mitarbeiter,
            permissions: $employeePermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: StaffId::fromString(self::STAFF_OWN),
        );
        $navTeamOff = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_facility_dashboard', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['self_service'], $this->groupKeys($navTeamOff));
        self::assertSame([
            'Mein Tag',
            'Meine Stempeluhr',
            'Mein Dienstplan',
            'Mein Kalender',
            'Tausch & Zeit anpassen',
            'Meine Tagesereignisse',
            'Meine Antraege',
            'Meine Zeiterfassung',
            'Mein Zeitraumplan',
            'Berichte-Uebersicht',
        ], $this->allLabels($navTeamOff));
        self::assertNotContains('Bereichsplan', $this->allLabels($navTeamOff));
        self::assertNotContains('Funktionsuebersicht', $this->allLabels($navTeamOff));
        self::assertSame(['Mein Tag'], $this->activeLabels($navTeamOff));

        // Direct timesheet href promise: Meine Zeiterfassung lands directly on own timesheet, never /reports
        $myReporting = $this->requireItem($navTeamOff, 'my_reporting');
        self::assertSame(
            '/app_reporting_timesheet_default?facilityId='.self::FACILITY_A.'&staff='.self::STAFF_OWN,
            $myReporting->href,
        );
        self::assertSame(['Mein Zeitraumplan', 'Berichte-Uebersicht'], $this->childLabels($myReporting));
        self::assertNoDuplicateHrefs($navTeamOff);
        self::assertValidSubmenuInvariants($navTeamOff);

        // Active child under Mein Dienstplan sets hasActiveChild and clears parent isActive
        $employeeCalendarNav = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_calendar_year', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OWN]),
        );
        self::assertSame(['Mein Kalender'], $this->activeLabels($employeeCalendarNav));
        self::assertTrue($this->requireItem($employeeCalendarNav, 'my_schedule')->hasActiveChild);
        self::assertFalse($this->requireItem($employeeCalendarNav, 'my_schedule')->isActive);
        self::assertValidSubmenuInvariants($employeeCalendarNav);

        // Active parent Meine Zeiterfassung on own timesheet route
        $employeeTimesheetNav = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_reporting_timesheet', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OWN]),
        );
        self::assertSame(['Meine Zeiterfassung'], $this->activeLabels($employeeTimesheetNav));
        self::assertFalse($this->requireItem($employeeTimesheetNav, 'my_reporting')->hasActiveChild);
        self::assertValidSubmenuInvariants($employeeTimesheetNav);

        // Active child Berichte-Uebersicht on /reports hub
        $employeeReportsHubNav = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_reporting_index', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['Berichte-Uebersicht'], $this->activeLabels($employeeReportsHubNav));
        self::assertTrue($this->requireItem($employeeReportsHubNav, 'my_reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($employeeReportsHubNav, 'my_reporting')->isActive);
        self::assertValidSubmenuInvariants($employeeReportsHubNav);

        // 2. Linked Mitarbeiter with employeesCanViewTeamSchedule = true sees Bereichsplan under Meine Zeiterfassung
        $navTeamOn = $this->createBuilder($linkedEmployee, [$facilityTeamOn])->build(
            $this->makeRequest('app_reporting_areas', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['self_service'], $this->groupKeys($navTeamOn));
        self::assertSame(['Mein Zeitraumplan', 'Bereichsplan', 'Berichte-Uebersicht'], $this->childLabels($this->requireItem($navTeamOn, 'my_reporting')));
        self::assertSame(['Bereichsplan'], $this->activeLabels($navTeamOn));
        self::assertTrue($this->requireItem($navTeamOn, 'my_reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($navTeamOn, 'my_reporting')->isActive);
        self::assertNoDuplicateHrefs($navTeamOn);
        self::assertValidSubmenuInvariants($navTeamOn);

        // 3. Unlinked Mitarbeiter safety net: Mein Bereich stays visible with flat Mein Tag & Mein Dienstplan (0 chevrons!)
        $unlinkedEmployee = $this->makeActor(
            role: UserRole::Mitarbeiter,
            permissions: $employeePermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: null,
        );
        $unlinkedNav = $this->createBuilder($unlinkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_schedule_index', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['self_service'], $this->groupKeys($unlinkedNav));
        self::assertSame(['Mein Tag', 'Mein Dienstplan'], $this->allLabels($unlinkedNav));
        self::assertFalse($this->requireItem($unlinkedNav, 'my_schedule')->hasChildren());
        self::assertNull($this->requireItem($unlinkedNav, 'my_schedule')->subKey);
        self::assertNotContains('Meine Stempeluhr', $this->allLabels($unlinkedNav));
        self::assertNotContains('Meine Antraege', $this->allLabels($unlinkedNav));
        self::assertNotContains('Meine Tagesereignisse', $this->allLabels($unlinkedNav));
        self::assertNotContains('Meine Zeiterfassung', $this->allLabels($unlinkedNav));
        self::assertSame(['Mein Dienstplan'], $this->activeLabels($unlinkedNav));
        self::assertValidSubmenuInvariants($unlinkedNav);

        // 4. Unlinked Mitarbeiter with employeesCanViewTeamSchedule = true keeps flat Bereichsplan fallback
        $unlinkedTeamOnNav = $this->createBuilder($unlinkedEmployee, [$facilityTeamOn])->build(
            $this->makeRequest('app_reporting_areas', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['Mein Tag', 'Mein Dienstplan', 'Bereichsplan'], $this->allLabels($unlinkedTeamOnNav));
        self::assertSame(['Bereichsplan'], $this->activeLabels($unlinkedTeamOnNav));
        self::assertValidSubmenuInvariants($unlinkedTeamOnNav);
    }

    public function testCustomOrganizationTerminologyAdaptsCarrierAndFacilityNavigationLabels(): void
    {
        $carrierPermissions = [
            Permission::FacilityView,
            Permission::FacilityManageSettings,
            Permission::AccountManageLeitung,
            Permission::AccountManageFacilityUsers,
        ];
        $actor = $this->makeActor(
            role: UserRole::Carrier,
            permissions: $carrierPermissions,
            carrierId: CarrierId::fromString(self::CARRIER_A),
        );

        $customTerms = new OrganizationTerminology(
            orgSingular: 'Unternehmen',
            orgPlural: 'Unternehmen',
            regionSingular: 'Region',
            regionPlural: 'Regionen',
            unitSingular: 'Standort',
            unitPlural: 'Standorte',
        );
        $provider = new readonly class($customTerms) implements TerminologyContextProviderInterface {
            public function __construct(private OrganizationTerminology $terms)
            {
            }

            public function resolveCurrent(): OrganizationTerminology
            {
                return $this->terms;
            }

            public function forCarrierId(CarrierId $carrierId): OrganizationTerminology
            {
                return $this->terms;
            }

            public function forFacilityId(FacilityId $facilityId): OrganizationTerminology
            {
                return $this->terms;
            }

            public function forCarrierSummary(CarrierSummary $carrier): OrganizationTerminology
            {
                return $this->terms;
            }

            public function carrierNameForFacilityId(FacilityId $facilityId): string
            {
                return 'Muster Unternehmen';
            }
        };

        $builder = $this->createBuilder(
            $actor,
            [$this->makeFacility(self::FACILITY_A, 'Standort Nord', self::CARRIER_A)],
            $provider,
        );

        $nav = $builder->build($this->makeRequest('app_facility_dashboard', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['carrier', 'facility_management'], $this->groupKeys($nav));

        $groupLabels = array_map(static fn (NavGroup $group): string => $group->label, $nav->groups);
        self::assertSame(['Unternehmen-Verwaltung', 'Standort & Personal'], $groupLabels);
        self::assertContains('Meine Standorte', $this->allLabels($nav));
        self::assertContains('Unternehmen-Benutzerkonten', $this->allLabels($nav));
        self::assertContains('Unternehmen-E-Mail', $this->allLabels($nav));
        self::assertContains('Unternehmen-Export-Passwort', $this->allLabels($nav));
        self::assertContains('Bezeichnungen', $this->allLabels($nav));
        self::assertContains('Logo & Branding', $this->allLabels($nav));
        self::assertContains('Standort-Konten', $this->allLabels($nav));
        self::assertNoDuplicateHrefs($nav);
        self::assertValidSubmenuInvariants($nav);
    }

    public function testRegionalLeadNavigationShowsOnlyAssignedFacilitiesAndNoCarrierGlobalLinks(): void
    {
        $actor = $this->makeActor(
            role: UserRole::RegionalLead,
            permissions: RoleDefaultPermissions::forRole(UserRole::RegionalLead),
            carrierId: CarrierId::fromString(self::CARRIER_A),
        );

        $facilityA = $this->makeFacility(self::FACILITY_A, 'Kita Nord A', self::CARRIER_A);
        $facilityB = $this->makeFacility(self::FACILITY_B, 'Kita Nord B', self::CARRIER_A);
        $facilityUnassigned = $this->makeFacility('019b3000-0000-7000-8000-000000000003', 'Kita Nord C (Unassigned)', self::CARRIER_A);

        $lookup = new readonly class($facilityA->id, $facilityB->id) implements RegionalLeadScopeLookupInterface {
            public function __construct(private FacilityId $facA, private FacilityId $facB)
            {
            }

            public function findAssignedFacilityIds(UserId $userId): array
            {
                return [$this->facA, $this->facB];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                return $facilityId->equals($this->facA) || $facilityId->equals($this->facB);
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                return [];
            }
        };

        $builder = $this->createBuilder(
            $actor,
            [$facilityA, $facilityB, $facilityUnassigned],
            regionalLeadScopeLookup: $lookup,
        );

        $nav = $builder->build($this->makeRequest('app_facility_dashboard', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['regional', 'facility_management', 'planning'], $this->groupKeys($nav));
        self::assertTrue($nav->canSwitchFacilities);
        self::assertSame(['Kita Nord A', 'Kita Nord B'], array_map(static fn (FacilitySwitcherItem $item): string => $item->name, $nav->switcherItems));

        $labels = $this->allLabels($nav);
        self::assertContains('Meine Einrichtungen', $labels);
        self::assertContains('Regionalbuero-Benutzerkonten', $labels);
        self::assertContains('Funktionsuebersicht', $labels);
        self::assertContains('Sammel-Zeiterfassung', $labels);
        self::assertNotContains('Traeger-E-Mail', $labels);
        self::assertNotContains('Traeger-Export-Passwort', $labels);
        self::assertNotContains('Bezeichnungen', $labels);
        self::assertNotContains('Logo & Branding', $labels);
        self::assertNotContains('E-Mail-Ausgang', $labels);
        self::assertNoDuplicateHrefs($nav);
        self::assertValidSubmenuInvariants($nav);

        $regionalFunctionsNav = $builder->build($this->makeRequest('app_reporting_functions_regional'));
        self::assertSame(['regional'], $this->groupKeys($regionalFunctionsNav));
        self::assertSame(['Funktionsuebersicht'], $this->activeLabels($regionalFunctionsNav));
        self::assertNoDuplicateHrefs($regionalFunctionsNav);
        self::assertValidSubmenuInvariants($regionalFunctionsNav);

        // With delegated FacilityManageMailSettings, E-Mail-Ausgang appears under Settings
        $delegatedActor = $this->makeActor(
            role: UserRole::RegionalLead,
            permissions: [...RoleDefaultPermissions::forRole(UserRole::RegionalLead), Permission::FacilityManageMailSettings],
            carrierId: CarrierId::fromString(self::CARRIER_A),
        );
        $delegatedBuilder = $this->createBuilder(
            $delegatedActor,
            [$facilityA, $facilityB, $facilityUnassigned],
            regionalLeadScopeLookup: $lookup,
        );
        $delegatedNav = $delegatedBuilder->build($this->makeRequest('app_facility_dashboard', ['facilityId' => self::FACILITY_A]));
        self::assertContains('E-Mail-Ausgang', $this->allLabels($delegatedNav));
        self::assertNoDuplicateHrefs($delegatedNav);
    }

    /**
     * @param list<FacilitySummary> $facilities
     */
    private function createBuilder(
        AuthenticatedActorInterface $actor,
        array $facilities,
        ?TerminologyContextProviderInterface $terminologyProvider = null,
        ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
    ): AppShellNavigationBuilder {
        $directory = new readonly class($facilities) implements FacilityDirectoryInterface {
            /**
             * @param list<FacilitySummary> $facilities
             */
            public function __construct(private array $facilities)
            {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                foreach ($this->facilities as $facility) {
                    if ($facility->id->equals($facilityId)) {
                        return $facility;
                    }
                }

                return null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return null;
            }

            public function findAllSummaries(): array
            {
                return $this->facilities;
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return array_values(array_filter(
                    $this->facilities,
                    static fn (FacilitySummary $f): bool => $f->carrierId !== null && $f->carrierId->equals($carrierId),
                ));
            }

            /**
             * @return list<FacilityAreaSummary>
             */
            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };

        $actorProvider = new readonly class($actor) implements CurrentActorProviderInterface {
            public function __construct(private AuthenticatedActorInterface $actor)
            {
            }

            public function getCurrentActor(): AuthenticatedActorInterface
            {
                return $this->actor;
            }

            public function requireCurrentActor(): AuthenticatedActorInterface
            {
                return $this->actor;
            }
        };

        $authChecker = new readonly class($actor) implements AuthorizationCheckerInterface {
            public function __construct(private AuthenticatedActorInterface $actor)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                if (!is_string($attribute)) {
                    return false;
                }

                if ($attribute === UserRole::SuperAdmin->value) {
                    return $this->actor->highestRole() === UserRole::SuperAdmin;
                }

                $permission = Permission::tryFrom($attribute);
                if ($permission === null) {
                    return false;
                }

                if (!$this->actor->hasEffectivePermission($permission)) {
                    return false;
                }

                if (
                    in_array($permission, [
                        Permission::TimeTrackingClockOwn,
                        Permission::AbsenceRequestSubmitOwn,
                        Permission::DayEventSubmitOwn,
                    ], true)
                ) {
                    return $this->actor->getLinkedStaffId() !== null;
                }

                if ($permission === Permission::EmployeeViewOwnRecords) {
                    if (!$subject instanceof FacilityAccessSubject || $subject->staffId === null) {
                        return false;
                    }

                    $linked = $this->actor->getLinkedStaffId();

                    return $this->actor->hasEffectivePermission(Permission::ScheduleViewSensitive)
                        || ($linked !== null && $linked->equals($subject->staffId));
                }

                return true;
            }
        };

        $urlGenerator = new class implements UrlGeneratorInterface {
            private RequestContext $context;

            public function __construct()
            {
                $this->context = new RequestContext();
            }

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->context;
            }

            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                ksort($parameters);
                $query = http_build_query($parameters);

                return '/'.$name.($query !== '' ? '?'.$query : '');
            }
        };

        $clock = new readonly class implements ClockInterface {
            public function today(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-04-15');
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-04-15 10:00:00');
            }
        };

        return new AppShellNavigationBuilder(
            facilityDirectory: $directory,
            actorProvider: $actorProvider,
            authorizationChecker: $authChecker,
            urlGenerator: $urlGenerator,
            requestStack: new RequestStack(),
            clock: $clock,
            terminologyProvider: $terminologyProvider,
            regionalLeadScopeLookup: $regionalLeadScopeLookup,
        );
    }

    /**
     * @param list<Permission> $permissions
     * @param list<AreaId>     $allowedAreaIds
     */
    private function makeActor(
        UserRole $role,
        array $permissions,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        ?StaffId $linkedStaffId = null,
        array $allowedAreaIds = [],
    ): AuthenticatedActorInterface {
        return new readonly class($role, $permissions, $facilityId, $carrierId, $linkedStaffId, $allowedAreaIds) implements AuthenticatedActorInterface {
            /**
             * @param list<Permission> $permissions
             * @param list<AreaId>     $allowedAreaIds
             */
            public function __construct(
                private UserRole $role,
                private array $permissions,
                private ?FacilityId $facilityId,
                private ?CarrierId $carrierId,
                private ?StaffId $linkedStaffId,
                private array $allowedAreaIds,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('019b3000-0000-7000-8000-000000000099');
            }

            public function getEmail(): string
            {
                return 'actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Test Actor';
            }

            public function getPrimaryRole(): UserRole
            {
                return $this->role;
            }

            public function highestRole(): UserRole
            {
                return $this->role;
            }

            public function getFacilityId(): ?FacilityId
            {
                return $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return $this->carrierId;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return $this->linkedStaffId;
            }

            public function getAllowedAreaIds(): array
            {
                return $this->allowedAreaIds;
            }

            public function effectivePermissions(): array
            {
                return $this->permissions;
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->permissions, true);
            }

            public function isActive(): bool
            {
                return true;
            }

            public function isSuperAdmin(): bool
            {
                return $this->role === UserRole::SuperAdmin;
            }

            public function isSystemAdmin(): bool
            {
                return in_array($this->role, [UserRole::SuperAdmin, UserRole::Admin], true);
            }

            public function getPreferredStartPage(): StartPagePreference
            {
                return StartPagePreference::RoleDefault;
            }

            public function getPreferredWorkLocation(): WorkLocation
            {
                return WorkLocation::OnSite;
            }

            public function isKioskRemoteToggleAllowed(): bool
            {
                return false;
            }
        };
    }

    private function makeFacility(
        string $id,
        string $name,
        string $carrierId,
        bool $timeTrackingEnabled = false,
        bool $employeesCanViewTeamSchedule = true,
    ): FacilitySummary {
        return new FacilitySummary(
            id: FacilityId::fromString($id),
            name: $name,
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: CarrierId::fromString($carrierId),
            timeTrackingEnabled: $timeTrackingEnabled,
            employeesCanViewTeamSchedule: $employeesCanViewTeamSchedule,
        );
    }

    /**
     * @param array<string, string> $routeParams
     * @param array<string, string> $query
     */
    private function makeRequest(string $route, array $routeParams = [], array $query = []): Request
    {
        $request = new Request(query: $query);
        $request->attributes->set('_route', $route);
        foreach ($routeParams as $key => $value) {
            $request->attributes->set($key, $value);
        }

        return $request;
    }

    /**
     * @return list<string>
     */
    private function groupKeys(AppShellNavigation $nav): array
    {
        return array_map(static fn (NavGroup $group): string => $group->key, $nav->groups);
    }

    /**
     * @return list<string>
     */
    private function allLabels(AppShellNavigation $nav): array
    {
        $labels = [];
        foreach ($nav->groups as $group) {
            foreach ($group->items as $item) {
                $labels[] = $item->label;
                foreach ($item->children as $child) {
                    $labels[] = $child->label;
                }
            }
        }

        return $labels;
    }

    /**
     * @return list<string>
     */
    private function activeLabels(AppShellNavigation $nav): array
    {
        $labels = [];
        foreach ($nav->groups as $group) {
            foreach ($group->items as $item) {
                if ($item->isActive) {
                    $labels[] = $item->label;
                }
                foreach ($item->children as $child) {
                    if ($child->isActive) {
                        $labels[] = $child->label;
                    }
                }
            }
        }

        return $labels;
    }

    /**
     * @return list<string>
     */
    private function childLabels(NavItem $item): array
    {
        return array_map(static fn (NavItem $child): string => $child->label, $item->children);
    }

    private function requireItem(AppShellNavigation $nav, string $key): NavItem
    {
        foreach ($nav->groups as $group) {
            foreach ($group->items as $item) {
                if ($item->key === $key) {
                    return $item;
                }
                foreach ($item->children as $child) {
                    if ($child->key === $key) {
                        return $child;
                    }
                }
            }
        }

        self::fail(sprintf('Expected navigation item with key "%s" to exist.', $key));
    }

    private static function assertNoDuplicateHrefs(AppShellNavigation $nav): void
    {
        $hrefs = [];
        foreach ($nav->groups as $group) {
            foreach ($group->items as $item) {
                $hrefs[] = $item->href;
                foreach ($item->children as $child) {
                    $hrefs[] = $child->href;
                }
            }
        }

        self::assertSame(array_values(array_unique($hrefs)), $hrefs, 'Navigation must not contain duplicate href URLs.');
    }

    private static function assertValidSubmenuInvariants(AppShellNavigation $nav): void
    {
        foreach ($nav->groups as $group) {
            foreach ($group->items as $item) {
                if ($item->children === []) {
                    self::assertNull($item->subKey, sprintf('Item "%s" without children must not set subKey.', $item->key));
                    self::assertFalse($item->hasActiveChild, sprintf('Item "%s" without children must not set hasActiveChild.', $item->key));
                } else {
                    self::assertNotNull($item->subKey, sprintf('Item "%s" with children must set subKey.', $item->key));
                    $childActiveCount = 0;
                    foreach ($item->children as $child) {
                        self::assertSame([], $child->children, 'Sub-items must stay strictly 2-level.');
                        if ($child->isActive) {
                            ++$childActiveCount;
                        }
                    }

                    if ($childActiveCount > 0) {
                        self::assertTrue($item->hasActiveChild, sprintf('Parent "%s" must set hasActiveChild when a child is active.', $item->key));
                        self::assertFalse($item->isActive, sprintf('Parent "%s" must not set isActive when a child is active.', $item->key));
                    } else {
                        self::assertFalse($item->hasActiveChild, sprintf('Parent "%s" must not set hasActiveChild when no child is active.', $item->key));
                    }
                }
            }
        }
    }
}
