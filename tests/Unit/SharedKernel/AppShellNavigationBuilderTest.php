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

    public function testSuperAdminSeesAdditiveBlocksAndSwitchesAllFacilities(): void
    {
        $actor = $this->makeActor(
            role: UserRole::SuperAdmin,
            permissions: Permission::cases(),
        );
        $builder = $this->createBuilder($actor, [
            $this->makeFacility(self::FACILITY_A, 'Kita A', self::CARRIER_A),
            $this->makeFacility(self::FACILITY_B, 'Kita B', self::CARRIER_B),
        ]);

        $nav = $builder->build($this->makeRequest('app_admin_system_index'));

        self::assertSame(['carrier', 'system'], $this->groupKeys($nav));
        self::assertTrue($nav->canSwitchFacilities);
        self::assertCount(2, $nav->switcherItems);
        self::assertSame(['System & Wartung'], $this->activeLabels($nav));
        self::assertContains('Terminologie-Vorlagen', $this->allLabels($nav));
        self::assertContains('Support-Postfach', $this->allLabels($nav));
        self::assertNoDuplicateHrefs($nav);
        self::assertValidSubmenuInvariants($nav);

        // Route inside Block 6 Weiteres auto-opens Weiteres and updates breadcrumb
        $permGroupNav = $builder->build($this->makeRequest('app_admin_permission_groups_index'));
        self::assertSame(['Berechtigungsgruppen'], $this->activeLabels($permGroupNav));
        self::assertTrue($this->requireGroup($permGroupNav, 'system')->hasActiveMoreItem);
        self::assertSame('Berechtigungsgruppen', $permGroupNav->activeSectionTitle);
        self::assertSame('Verwaltung & System', $permGroupNav->activeGroupTitle);
        self::assertValidSubmenuInvariants($permGroupNav);

        // On carrier subroute, carrier Weiteres auto-opens and Traeger verwalten is NOT active (still 1 active)
        $carrierMailNav = $builder->build($this->makeRequest('app_carrier_mail_settings_index', ['carrierId' => self::CARRIER_A]));
        self::assertSame(['carrier', 'system'], $this->groupKeys($carrierMailNav));
        self::assertSame(['Traeger-E-Mail'], $this->activeLabels($carrierMailNav));
        self::assertTrue($this->requireGroup($carrierMailNav, 'carrier')->hasActiveMoreItem);
        self::assertNoDuplicateHrefs($carrierMailNav);
        self::assertValidSubmenuInvariants($carrierMailNav);

        // On facility subroute, top-down order puts facility blocks BEFORE carrier & system
        $facilityNav = $builder->build($this->makeRequest('app_reporting_timesheet_bulk', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['planning', 'facility_management', 'carrier', 'system'], $this->groupKeys($facilityNav));
        self::assertSame(['Sammel-Zeiterfassung'], $this->activeLabels($facilityNav));
        self::assertSame('Sammel-Zeiterfassung', $facilityNav->activeSectionTitle);

        $reporting = $this->requireItem($facilityNav, 'reporting');
        self::assertFalse($reporting->isActive);
        self::assertTrue($reporting->hasActiveChild);
        self::assertSame('reporting', $reporting->subKey);
        self::assertSame([
            'Monats-Zeiterfassung',
            'Sammel-Zeiterfassung',
            'Jahresuebersicht',
            'Funktionsuebersicht',
            'Mitarbeiter-Kalender',
            'Jahreswechsel',
        ], $this->childLabels($reporting));

        $scheduleReleases = $this->requireItem($facilityNav, 'schedule_releases');
        self::assertSame(['Dienstplan erstellen / verwalten'], $this->childLabels($scheduleReleases));
        self::assertSame(
            ['Auto-Planer', 'Bereichsplan', 'Mehrzeit-Gutschriften', 'Diensttausch & Zeitkorrektur'],
            $this->moreLabels($this->requireGroup($facilityNav, 'planning')),
        );
        self::assertSame(
            ['Code-Vorlagen', 'Einrichtungs-Konten', 'E-Mail-Ausgang', 'Datenexport'],
            $this->moreLabels($this->requireGroup($facilityNav, 'facility_management')),
        );
        self::assertNoDuplicateHrefs($facilityNav);
        self::assertValidSubmenuInvariants($facilityNav);
    }

    public function testAdminNeverSeesSuperAdminSettingsAndNeverSeesSelfService(): void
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
        self::assertSame(['carrier', 'system'], $this->groupKeys($globalNav));
        self::assertNotContains('self_service', $this->groupKeys($globalNav));
        self::assertNotContains('Terminologie-Vorlagen', $this->allLabels($globalNav));
        self::assertNotContains('System & Wartung', $this->allLabels($globalNav));
        self::assertNotContains('Audit-Log', $this->allLabels($globalNav));
        self::assertNotContains('Berechtigungsgruppen', $this->allLabels($globalNav));
        self::assertContains('Support-Postfach', $this->allLabels($globalNav));
        self::assertContains('Einrichtungstypen', $this->allLabels($globalNav));
        self::assertSame(['Einrichtungen'], $this->activeLabels($globalNav));
        self::assertNoDuplicateHrefs($globalNav);
        self::assertValidSubmenuInvariants($globalNav);

        $supportRouteNav = $builder->build($this->makeRequest('app_support_index'));
        self::assertTrue($supportRouteNav->isSupportActive);
        self::assertSame('Support / Fehler melden', $supportRouteNav->activeSectionTitle);

        $adminSupportNav = $builder->build($this->makeRequest('app_admin_support_show', ['id' => '019b3000-0000-7000-8000-000000000055']));
        self::assertSame(['Support-Postfach'], $this->activeLabels($adminSupportNav));
        self::assertFalse($adminSupportNav->isSupportActive);

        $facilityNav = $builder->build($this->makeRequest('app_facility_settings', ['id' => self::FACILITY_A]));
        self::assertSame(['planning', 'facility_management', 'carrier', 'system'], $this->groupKeys($facilityNav));
        self::assertContains('Datenexport', $this->allLabels($facilityNav));
        self::assertNotContains('self_service', $this->groupKeys($facilityNav));
        self::assertSame(['Einrichtungs-Einstellungen'], $this->activeLabels($facilityNav));
        self::assertFalse($this->requireGroup($facilityNav, 'facility_management')->hasActiveMoreItem);
        self::assertNoDuplicateHrefs($facilityNav);
        self::assertValidSubmenuInvariants($facilityNav);

        $mailSettingsNav = $builder->build($this->makeRequest('app_facility_mail_settings_index', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['E-Mail-Ausgang'], $this->activeLabels($mailSettingsNav));
        self::assertTrue($this->requireGroup($mailSettingsNav, 'facility_management')->hasActiveMoreItem);
        self::assertSame('E-Mail-Ausgang', $mailSettingsNav->activeSectionTitle);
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
        self::assertSame('Organisations-Uebersicht', $this->primaryLabels($this->requireGroup($nav, 'carrier'))[0]);
        self::assertContains('Organisations-Funktionsuebersicht', $this->allLabels($nav));
        self::assertNotContains('Support-Postfach', $this->allLabels($nav));

        $carrierDashboardNav = $builder->build($this->makeRequest('app_carrier_dashboard', ['carrierId' => self::CARRIER_A]));
        self::assertSame(['carrier'], $this->groupKeys($carrierDashboardNav));
        self::assertSame(['Organisations-Uebersicht'], $this->activeLabels($carrierDashboardNav));
        self::assertNoDuplicateHrefs($carrierDashboardNav);
        self::assertValidSubmenuInvariants($carrierDashboardNav);

        $carrierFunctionsNav = $builder->build($this->makeRequest('app_reporting_functions_carrier', ['carrierId' => self::CARRIER_A]));
        self::assertSame(['carrier'], $this->groupKeys($carrierFunctionsNav));
        self::assertSame(['Organisations-Funktionsuebersicht'], $this->activeLabels($carrierFunctionsNav));
        self::assertNoDuplicateHrefs($carrierFunctionsNav);
        self::assertValidSubmenuInvariants($carrierFunctionsNav);

        // Carrier has FacilityManageMailSettings + FacilityExportData without FacilityManageSettings -> both live in Block 3 Weiteres
        $facilityNav = $builder->build($this->makeRequest('app_facility_export_index', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['planning', 'facility_management', 'carrier'], $this->groupKeys($facilityNav));
        self::assertContains('E-Mail-Ausgang', $this->allLabels($facilityNav));
        self::assertSame(['Datenexport'], $this->activeLabels($facilityNav));
        self::assertTrue($this->requireGroup($facilityNav, 'facility_management')->hasActiveMoreItem);
        self::assertSame('Datenexport', $facilityNav->activeSectionTitle);
        self::assertFalse($this->requireItem($facilityNav, 'schedule_matrix')->hasChildren());
        self::assertNotContains('Auto-Planer', $this->allLabels($facilityNav));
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

        self::assertSame(['planning', 'facility_management'], $this->groupKeys($unlinkedNav));
        self::assertNotContains('Datenexport', $this->allLabels($unlinkedNav));
        self::assertNotContains('E-Mail-Ausgang', $this->allLabels($unlinkedNav));
        self::assertNotContains('self_service', $this->groupKeys($unlinkedNav));
        self::assertFalse($unlinkedNav->canSwitchFacilities);
        self::assertSame(['Team-Stempelzeiten'], $this->activeLabels($unlinkedNav));
        self::assertContains('Stempeluhr-Kiosk oeffnen', $this->moreLabels($this->requireGroup($unlinkedNav, 'planning')));
        self::assertSame(['Code-Vorlagen', 'Einrichtungs-Konten'], $this->moreLabels($this->requireGroup($unlinkedNav, 'facility_management')));
        self::assertNoDuplicateHrefs($unlinkedNav);
        self::assertValidSubmenuInvariants($unlinkedNav);

        // 2. Unlinked Leitung WITH delegated FacilityExportData + FacilityManageMailSettings (in Block 3 Weiteres)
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
        self::assertSame(
            ['Code-Vorlagen', 'Einrichtungs-Konten', 'E-Mail-Ausgang', 'Datenexport'],
            $this->moreLabels($this->requireGroup($delegatedNav, 'facility_management')),
        );
        self::assertSame(['Datenexport'], $this->activeLabels($delegatedNav));
        self::assertTrue($this->requireGroup($delegatedNav, 'facility_management')->hasActiveMoreItem);
        self::assertValidSubmenuInvariants($delegatedNav);

        // 3. Linked Leitung (additive Top-Down order: self_service -> planning -> facility_management)
        $linkedLeitung = $this->makeActor(
            role: UserRole::Leitung,
            permissions: $baseLeitungPermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: StaffId::fromString(self::STAFF_OWN),
        );
        $linkedBuilder = $this->createBuilder($linkedLeitung, [$facility]);

        $approvalsNav = $linkedBuilder->build($this->makeRequest('app_absence_requests_hub', ['facilityId' => self::FACILITY_A], ['tab' => 'approvals']));
        self::assertSame(['self_service', 'planning', 'facility_management'], $this->groupKeys($approvalsNav));
        self::assertSame(['Team-Antraege & Genehmigungen'], $this->activeLabels($approvalsNav));
        self::assertSame(self::FACILITY_A, $approvalsNav->personalFacilityId);
        self::assertFalse($approvalsNav->isPersonalFacilityDifferentFromActive);
        self::assertNoDuplicateHrefs($approvalsNav);
        self::assertValidSubmenuInvariants($approvalsNav);

        $ownRequestsNav = $linkedBuilder->build($this->makeRequest('app_absence_requests_hub', ['facilityId' => self::FACILITY_A], ['tab' => 'requests']));
        self::assertSame(['Urlaub, Krank & freie Tage'], $this->activeLabels($ownRequestsNav));
        self::assertValidSubmenuInvariants($ownRequestsNav);

        // Personal vs team schedule active disambiguation
        $personalScheduleNav = $linkedBuilder->build($this->makeRequest('app_schedule_week', ['facilityId' => self::FACILITY_A], ['view' => 'personal']));
        self::assertSame(['Mein Dienstplan'], $this->activeLabels($personalScheduleNav));
        self::assertFalse($this->requireItem($personalScheduleNav, 'schedule_releases')->hasActiveChild);
        self::assertValidSubmenuInvariants($personalScheduleNav);

        $teamScheduleNav = $linkedBuilder->build($this->makeRequest('app_schedule_week', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['Dienstplan erstellen / verwalten'], $this->activeLabels($teamScheduleNav));
        self::assertTrue($this->requireItem($teamScheduleNav, 'schedule_releases')->hasActiveChild);
        self::assertValidSubmenuInvariants($teamScheduleNav);

        // Own current-month vs previous-month archive vs other staff timesheet disambiguation
        $ownCurrentTimesheetNav = $linkedBuilder->build($this->makeRequest('app_reporting_timesheet', [
            'facilityId' => self::FACILITY_A,
            'staffId' => self::STAFF_OWN,
            'year' => '2026',
            'month' => '4',
        ]));
        self::assertSame(['Meine Zeiterfassung (Monat)'], $this->activeLabels($ownCurrentTimesheetNav));
        self::assertFalse($this->requireItem($ownCurrentTimesheetNav, 'my_reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($ownCurrentTimesheetNav, 'reporting')->hasActiveChild);
        self::assertValidSubmenuInvariants($ownCurrentTimesheetNav);

        $ownArchiveTimesheetNav = $linkedBuilder->build($this->makeRequest('app_reporting_timesheet', [
            'facilityId' => self::FACILITY_A,
            'staffId' => self::STAFF_OWN,
            'year' => '2026',
            'month' => '3',
        ]));
        self::assertSame(['Archiv & unterschriebene Boegen'], $this->activeLabels($ownArchiveTimesheetNav));
        self::assertTrue($this->requireItem($ownArchiveTimesheetNav, 'my_reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($ownArchiveTimesheetNav, 'my_reporting')->isActive);
        self::assertValidSubmenuInvariants($ownArchiveTimesheetNav);

        $otherTimesheetNav = $linkedBuilder->build($this->makeRequest('app_reporting_timesheet', [
            'facilityId' => self::FACILITY_A,
            'staffId' => self::STAFF_OTHER,
            'year' => '2026',
            'month' => '4',
        ]));
        self::assertSame(['Monats-Zeiterfassung'], $this->activeLabels($otherTimesheetNav));
        self::assertTrue($this->requireItem($otherTimesheetNav, 'reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($otherTimesheetNav, 'reporting')->isActive);
        self::assertSame('Monats-Zeiterfassung', $otherTimesheetNav->activeSectionTitle);
        self::assertValidSubmenuInvariants($otherTimesheetNav);

        // Own calendar highlights primary Block 1 Mein Kalender; other staff calendar highlights Mitarbeiter-Kalender under Berichte
        $ownCalendarNav = $linkedBuilder->build($this->makeRequest('app_calendar_month', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OWN]));
        self::assertSame(['Mein Kalender'], $this->activeLabels($ownCalendarNav));
        self::assertFalse($this->requireGroup($ownCalendarNav, 'self_service')->hasActiveMoreItem);
        self::assertFalse($this->requireItem($ownCalendarNav, 'reporting')->hasActiveChild);
        self::assertValidSubmenuInvariants($ownCalendarNav);

        $otherCalendarNav = $linkedBuilder->build($this->makeRequest('app_calendar_month', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OTHER]));
        self::assertSame(['Mitarbeiter-Kalender'], $this->activeLabels($otherCalendarNav));
        self::assertTrue($this->requireItem($otherCalendarNav, 'reporting')->hasActiveChild);
        self::assertFalse($this->requireGroup($otherCalendarNav, 'self_service')->hasActiveMoreItem);
        self::assertValidSubmenuInvariants($otherCalendarNav);

        // Auto-Planer & Bereichsplan inside Block 2 Weiteres auto-open Weiteres with zero double-active
        $autoScheduleNav = $linkedBuilder->build($this->makeRequest('app_automation_auto_schedule', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['Auto-Planer'], $this->activeLabels($autoScheduleNav));
        self::assertTrue($this->requireGroup($autoScheduleNav, 'planning')->hasActiveMoreItem);
        self::assertValidSubmenuInvariants($autoScheduleNav);

        $areasNav = $linkedBuilder->build($this->makeRequest('app_reporting_areas', ['facilityId' => self::FACILITY_A]));
        self::assertSame(['Bereichsplan'], $this->activeLabels($areasNav));
        self::assertTrue($this->requireGroup($areasNav, 'planning')->hasActiveMoreItem);
        self::assertValidSubmenuInvariants($areasNav);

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

        self::assertSame(['planning', 'facility_management'], $this->groupKeys($externalNav));
        self::assertNotContains('self_service', $this->groupKeys($externalNav));
        self::assertNotContains('Team-Stempelzeiten', $this->allLabels($externalNav));
        self::assertContains('Planungs-Uebersicht', $this->allLabels($externalNav));
        self::assertContains('Dienstplan erstellen / verwalten', $this->allLabels($externalNav));
        self::assertSame(
            ['Funktionsuebersicht', 'Mitarbeiter-Kalender'],
            $this->childLabels($this->requireItem($externalNav, 'reporting')),
        );
        self::assertSame(
            '/app_calendar_default?facilityId='.self::FACILITY_A,
            $this->requireItem($externalNav, 'reporting_calendar')->href,
        );
        self::assertNotContains('Monats-Zeiterfassung', $this->allLabels($externalNav));
        self::assertNotContains('Sammel-Zeiterfassung', $this->allLabels($externalNav));
        self::assertNotContains('Jahresuebersicht', $this->allLabels($externalNav));
        self::assertNotContains('Jahreswechsel', $this->allLabels($externalNav));
        self::assertContains('Auto-Planer', $this->moreLabels($this->requireGroup($externalNav, 'planning')));
        self::assertTrue($externalNav->isScheduleRoute);
        self::assertSame(['Dienstplan erstellen / verwalten'], $this->activeLabels($externalNav));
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
        self::assertContains('Team-Stempelzeiten', $this->allLabels($delegatedNav));
        self::assertContains('Monats-Zeiterfassung', $this->allLabels($delegatedNav));
        self::assertNotContains('Sammel-Zeiterfassung', $this->allLabels($delegatedNav));
        self::assertSame(['Team-Stempelzeiten'], $this->activeLabels($delegatedNav));
        self::assertValidSubmenuInvariants($delegatedNav);

        // 3. Linked Planer sees Mein Bereich AT THE TOP + Planung & Team + Leitung & Einrichtung without duplicate URLs
        $linkedPlaner = $this->makeActor(
            role: UserRole::Planer,
            permissions: $basePlanerPermissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: StaffId::fromString(self::STAFF_OWN),
        );
        $linkedNav = $this->createBuilder($linkedPlaner, [$facility])->build(
            $this->makeRequest('app_absence_requests_hub', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['self_service', 'planning', 'facility_management'], $this->groupKeys($linkedNav));
        self::assertSame([
            'Ein- & Ausstempeln',
            'Mein Dienstplan',
            'Meine Zeiterfassung (Monat)',
            'Mein Kalender',
            'Urlaub, Krank & freie Tage',
            'Diensttausch & Zeitkorrektur',
        ], $this->primaryLabels($this->requireGroup($linkedNav, 'self_service')));
        self::assertSame(
            ['Meine Termine'],
            $this->moreLabels($this->requireGroup($linkedNav, 'self_service')),
        );
        self::assertStringContainsString('view=personal', $this->requireItem($linkedNav, 'my_schedule')->href);
        self::assertSame(['Urlaub, Krank & freie Tage'], $this->activeLabels($linkedNav));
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
            'Ein- & Ausstempeln',
            'Mein Dienstplan',
            'Meine Zeiterfassung (Monat)',
            'Mein Kalender',
            'Urlaub, Krank & freie Tage',
            'Diensttausch & Zeitkorrektur',
        ], $this->primaryLabels($this->requireGroup($navTeamOff, 'self_service')));
        self::assertSame([
            'Mein Tag (Uebersicht)',
            'Meine Termine',
            'Mein Zeitraumplan',
        ], $this->moreLabels($this->requireGroup($navTeamOff, 'self_service')));
        self::assertNotContains('Bereichsplan', $this->allLabels($navTeamOff));
        self::assertNotContains('Funktionsuebersicht', $this->allLabels($navTeamOff));
        self::assertNotContains('Stempeluhr-Kiosk oeffnen', $this->allLabels($navTeamOff));
        self::assertSame(['Mein Tag (Uebersicht)'], $this->activeLabels($navTeamOff));
        self::assertTrue($this->requireGroup($navTeamOff, 'self_service')->hasActiveMoreItem);

        // Direct timesheet href + previous-month archive child + direct calendar href
        $myReporting = $this->requireItem($navTeamOff, 'my_reporting');
        self::assertSame(
            '/app_reporting_timesheet_default?facilityId='.self::FACILITY_A.'&staff='.self::STAFF_OWN,
            $myReporting->href,
        );
        self::assertSame(['Archiv & unterschriebene Boegen'], $this->childLabels($myReporting));
        self::assertSame(
            '/app_reporting_timesheet?facilityId='.self::FACILITY_A.'&month=3&staffId='.self::STAFF_OWN.'&year=2026',
            $myReporting->children[0]->href,
        );
        self::assertSame(
            '/app_calendar_default?facilityId='.self::FACILITY_A.'&staffId='.self::STAFF_OWN,
            $this->requireItem($navTeamOff, 'my_calendar')->href,
        );
        self::assertNoDuplicateHrefs($navTeamOff);
        self::assertValidSubmenuInvariants($navTeamOff);

        // Primary item Mein Kalender highlights directly without expanding Weiteres
        $employeeCalendarNav = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_calendar_year', ['facilityId' => self::FACILITY_A, 'staffId' => self::STAFF_OWN]),
        );
        self::assertSame(['Mein Kalender'], $this->activeLabels($employeeCalendarNav));
        self::assertFalse($this->requireGroup($employeeCalendarNav, 'self_service')->hasActiveMoreItem);
        self::assertValidSubmenuInvariants($employeeCalendarNav);

        // Active parent Meine Zeiterfassung (Monat) on current-month timesheet route
        $employeeTimesheetNav = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_reporting_timesheet', [
                'facilityId' => self::FACILITY_A,
                'staffId' => self::STAFF_OWN,
                'year' => '2026',
                'month' => '4',
            ]),
        );
        self::assertSame(['Meine Zeiterfassung (Monat)'], $this->activeLabels($employeeTimesheetNav));
        self::assertFalse($this->requireItem($employeeTimesheetNav, 'my_reporting')->hasActiveChild);
        self::assertValidSubmenuInvariants($employeeTimesheetNav);

        // Active child Archiv & unterschriebene Boegen on previous-month timesheet route
        $employeeArchiveNav = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_reporting_timesheet', [
                'facilityId' => self::FACILITY_A,
                'staffId' => self::STAFF_OWN,
                'year' => '2026',
                'month' => '3',
            ]),
        );
        self::assertSame(['Archiv & unterschriebene Boegen'], $this->activeLabels($employeeArchiveNav));
        self::assertTrue($this->requireItem($employeeArchiveNav, 'my_reporting')->hasActiveChild);
        self::assertFalse($this->requireItem($employeeArchiveNav, 'my_reporting')->isActive);
        self::assertValidSubmenuInvariants($employeeArchiveNav);

        // /reports hub for Mitarbeiter highlights Meine Zeiterfassung (Monat) cleanly
        $employeeReportsHubNav = $this->createBuilder($linkedEmployee, [$facilityTeamOff])->build(
            $this->makeRequest('app_reporting_index', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['Meine Zeiterfassung (Monat)'], $this->activeLabels($employeeReportsHubNav));
        self::assertValidSubmenuInvariants($employeeReportsHubNav);

        // 2. Linked Mitarbeiter with employeesCanViewTeamSchedule = true sees Bereichsplan inside Weiteres
        $navTeamOn = $this->createBuilder($linkedEmployee, [$facilityTeamOn])->build(
            $this->makeRequest('app_reporting_areas', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['self_service'], $this->groupKeys($navTeamOn));
        self::assertSame(
            ['Mein Tag (Uebersicht)', 'Meine Termine', 'Mein Zeitraumplan', 'Bereichsplan'],
            $this->moreLabels($this->requireGroup($navTeamOn, 'self_service')),
        );
        self::assertSame(['Bereichsplan'], $this->activeLabels($navTeamOn));
        self::assertTrue($this->requireGroup($navTeamOn, 'self_service')->hasActiveMoreItem);
        self::assertNoDuplicateHrefs($navTeamOn);
        self::assertValidSubmenuInvariants($navTeamOn);

        // 3. Unlinked Mitarbeiter safety net: flat Mein Tag & Mein Dienstplan (0 chevrons, 0 Weiteres!)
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
        self::assertSame(['Mein Tag (Uebersicht)', 'Mein Dienstplan'], $this->allLabels($unlinkedNav));
        self::assertFalse($this->requireGroup($unlinkedNav, 'self_service')->hasMoreItems());
        self::assertFalse($this->requireItem($unlinkedNav, 'my_schedule')->hasChildren());
        self::assertNull($this->requireItem($unlinkedNav, 'my_schedule')->subKey);
        self::assertNotContains('Ein- & Ausstempeln', $this->allLabels($unlinkedNav));
        self::assertNotContains('Urlaub, Krank & freie Tage', $this->allLabels($unlinkedNav));
        self::assertNotContains('Meine Termine', $this->allLabels($unlinkedNav));
        self::assertNotContains('Meine Zeiterfassung (Monat)', $this->allLabels($unlinkedNav));
        self::assertSame(['Mein Dienstplan'], $this->activeLabels($unlinkedNav));
        self::assertValidSubmenuInvariants($unlinkedNav);

        // 4. Unlinked Mitarbeiter with employeesCanViewTeamSchedule = true keeps flat Bereichsplan fallback
        $unlinkedTeamOnNav = $this->createBuilder($unlinkedEmployee, [$facilityTeamOn])->build(
            $this->makeRequest('app_reporting_areas', ['facilityId' => self::FACILITY_A]),
        );
        self::assertSame(['Mein Tag (Uebersicht)', 'Mein Dienstplan', 'Bereichsplan'], $this->allLabels($unlinkedTeamOnNav));
        self::assertSame(['Bereichsplan'], $this->activeLabels($unlinkedTeamOnNav));
        self::assertValidSubmenuInvariants($unlinkedTeamOnNav);
    }

    public function testDecoupledPersonalHomeFacilityWhenLinkedManagerViewsAnotherFacility(): void
    {
        $permissions = [
            Permission::FacilityView,
            Permission::FacilityManageSettings,
            Permission::StaffViewPlanningData,
            Permission::StaffViewSensitiveData,
            Permission::ScheduleViewPublic,
            Permission::ScheduleViewSensitive,
            Permission::ScheduleEdit,
            Permission::EmployeeViewOwnRecords,
            Permission::TimeTrackingClockOwn,
            Permission::TimeTrackingViewAll,
            Permission::AbsenceRequestSubmitOwn,
            Permission::AbsenceRequestManage,
            Permission::DayEventSubmitOwn,
        ];

        $homeFacilityA = $this->makeFacility(self::FACILITY_A, 'Kita Stamm A', self::CARRIER_A, timeTrackingEnabled: true);
        $guestFacilityB = $this->makeFacility(self::FACILITY_B, 'Kita Gast B', self::CARRIER_A, timeTrackingEnabled: false);

        $linkedManager = $this->makeActor(
            role: UserRole::Leitung,
            permissions: $permissions,
            facilityId: FacilityId::fromString(self::FACILITY_A),
            linkedStaffId: StaffId::fromString(self::STAFF_OWN),
        );

        $nav = $this->createBuilder($linkedManager, [$homeFacilityA, $guestFacilityB])->build(
            $this->makeRequest('app_schedule_changes', ['facilityId' => self::FACILITY_B]),
        );

        self::assertSame(self::FACILITY_A, $nav->personalFacilityId);
        self::assertSame('Kita Stamm A', $nav->personalFacilityName);
        self::assertSame(self::FACILITY_B, $nav->activeFacilityId);
        self::assertSame('Kita Gast B', $nav->activeFacilityName);
        self::assertTrue($nav->isPersonalFacilityDifferentFromActive);
        self::assertSame(['self_service', 'planning', 'facility_management'], $this->groupKeys($nav));

        $selfService = $this->requireGroup($nav, 'self_service');
        self::assertSame('Stamm: Kita Stamm A', $selfService->contextHint);
        self::assertFalse($selfService->hasActiveItem);
        self::assertFalse($selfService->hasActiveMoreItem);

        // Block 1 checks personal facility timeTrackingEnabled (true on A) and every href targets Facility A!
        self::assertContains('Ein- & Ausstempeln', $this->primaryLabels($selfService));
        self::assertContains('Mein Tag (Uebersicht)', $this->moreLabels($selfService));
        foreach ([...$selfService->items, ...$selfService->moreItems] as $item) {
            self::assertStringContainsString(self::FACILITY_A, $item->href, sprintf('Block 1 item "%s" must target home Facility A.', $item->key));
            self::assertFalse($item->isActive);
            foreach ($item->children as $child) {
                self::assertStringContainsString(self::FACILITY_A, $child->href);
                self::assertFalse($child->isActive);
            }
        }

        // Blocks 2 & 3 target active Facility B (timeTrackingEnabled = false -> no Kiosk, no Team-Stempelzeiten)
        $planning = $this->requireGroup($nav, 'planning');
        $management = $this->requireGroup($nav, 'facility_management');
        self::assertNotContains('Stempeluhr-Kiosk oeffnen', $this->moreLabels($planning));
        self::assertNotContains('Team-Stempelzeiten', $this->primaryLabels($management));
        self::assertContains('Diensttausch & Zeitkorrektur', $this->moreLabels($planning));
        self::assertContains('Mitarbeiter-Kalender', $this->childLabels($this->requireItem($nav, 'reporting')));

        foreach ([...$planning->items, ...$planning->moreItems, ...$management->items, ...$management->moreItems] as $item) {
            self::assertStringContainsString(self::FACILITY_B, $item->href, sprintf('Operational item "%s" must target active Facility B.', $item->key));
        }

        // Active item is Block 2 Weiteres -> Diensttausch & Zeitkorrektur on Facility B (NOT Block 1 on Facility A!)
        self::assertSame(['Diensttausch & Zeitkorrektur'], $this->activeLabels($nav));
        self::assertTrue($planning->hasActiveMoreItem);
        self::assertNoDuplicateHrefs($nav);
        self::assertValidSubmenuInvariants($nav);
    }

    public function testUnlinkedManagementAndAdminRolesNeverSeeMeinBereich(): void
    {
        $facility = $this->makeFacility(self::FACILITY_A, 'Kita Test', self::CARRIER_A, timeTrackingEnabled: true);

        foreach ([UserRole::SuperAdmin, UserRole::Admin, UserRole::Carrier, UserRole::RegionalLead, UserRole::Leitung, UserRole::Planer] as $role) {
            $actor = $this->makeActor(
                role: $role,
                permissions: RoleDefaultPermissions::forRole($role),
                facilityId: $role->isFacilityScoped() ? FacilityId::fromString(self::FACILITY_A) : null,
                carrierId: in_array($role, [UserRole::Carrier, UserRole::RegionalLead], true) ? CarrierId::fromString(self::CARRIER_A) : null,
                linkedStaffId: null,
            );

            $nav = $this->createBuilder($actor, [$facility])->build(
                $this->makeRequest('app_facility_dashboard', ['facilityId' => self::FACILITY_A]),
            );

            self::assertNotContains('self_service', $this->groupKeys($nav), sprintf('Unlinked %s must never see Mein Bereich.', $role->value));
            self::assertNull($nav->personalFacilityId);
            self::assertFalse($nav->isPersonalFacilityDifferentFromActive);
            self::assertNoDuplicateHrefs($nav);
            self::assertValidSubmenuInvariants($nav);
        }
    }

    public function testCustomOrganizationTerminologyAdaptsCarrierAndFacilityNavigationLabels(): void
    {
        $carrierPermissions = [
            Permission::FacilityView,
            Permission::FacilityManageSettings,
            Permission::FacilityManageMailSettings,
            Permission::FacilityExportData,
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
        self::assertSame(['facility_management', 'carrier'], $this->groupKeys($nav));

        $groupLabels = array_map(static fn (NavGroup $group): string => $group->label, $nav->groups);
        self::assertSame(['Leitung & Standort', 'Unternehmen'], $groupLabels);
        self::assertContains('Standort-Einstellungen', $this->allLabels($nav));
        self::assertContains('Standort-Konten', $this->allLabels($nav));
        self::assertContains('Meine Standorte', $this->allLabels($nav));
        self::assertContains('Unternehmen-Benutzerkonten', $this->allLabels($nav));
        self::assertContains('Unternehmen-E-Mail', $this->allLabels($nav));
        self::assertContains('Unternehmen-Export-Passwort', $this->allLabels($nav));
        self::assertContains('Bezeichnungen', $this->allLabels($nav));
        self::assertContains('Logo & Branding', $this->allLabels($nav));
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
        self::assertSame(['planning', 'facility_management', 'regional'], $this->groupKeys($nav));
        self::assertTrue($nav->canSwitchFacilities);
        self::assertSame(['Kita Nord A', 'Kita Nord B'], array_map(static fn (FacilitySwitcherItem $item): string => $item->name, $nav->switcherItems));

        $labels = $this->allLabels($nav);
        self::assertSame('Regional-Uebersicht', $this->primaryLabels($this->requireGroup($nav, 'regional'))[0]);
        self::assertContains('Meine Einrichtungen', $labels);
        self::assertContains('Regionalbuero-Benutzerkonten', $labels);
        self::assertContains('Regionale Funktionsuebersicht', $labels);
        self::assertContains('Funktionsuebersicht', $labels);
        self::assertContains('Sammel-Zeiterfassung', $labels);
        self::assertNotContains('Traeger-E-Mail', $labels);
        self::assertNotContains('Traeger-Export-Passwort', $labels);
        self::assertNotContains('Bezeichnungen', $labels);
        self::assertNotContains('Logo & Branding', $labels);
        self::assertNotContains('E-Mail-Ausgang', $labels);
        self::assertNoDuplicateHrefs($nav);
        self::assertValidSubmenuInvariants($nav);

        $regionalDashboardNav = $builder->build($this->makeRequest('app_regional_dashboard'));
        self::assertSame(['regional'], $this->groupKeys($regionalDashboardNav));
        self::assertSame(['Regional-Uebersicht'], $this->activeLabels($regionalDashboardNav));
        self::assertNoDuplicateHrefs($regionalDashboardNav);
        self::assertValidSubmenuInvariants($regionalDashboardNav);

        $regionalFunctionsNav = $builder->build($this->makeRequest('app_reporting_functions_regional'));
        self::assertSame(['regional'], $this->groupKeys($regionalFunctionsNav));
        self::assertSame(['Regionale Funktionsuebersicht'], $this->activeLabels($regionalFunctionsNav));
        self::assertNoDuplicateHrefs($regionalFunctionsNav);
        self::assertValidSubmenuInvariants($regionalFunctionsNav);

        // With delegated FacilityManageMailSettings, E-Mail-Ausgang appears in Block 3 Weiteres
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
        self::assertContains('E-Mail-Ausgang', $this->moreLabels($this->requireGroup($delegatedNav, 'facility_management')));
        self::assertNoDuplicateHrefs($delegatedNav);
    }

    public function testFacilitySwitcherPreservesSubpagesWithRbacFallbacks(): void
    {
        $facilityA = $this->makeFacility(self::FACILITY_A, 'Kita A', self::CARRIER_A);
        $facilityB = $this->makeFacility(self::FACILITY_B, 'Kita B', self::CARRIER_A);

        $superAdmin = $this->makeActor(role: UserRole::SuperAdmin, permissions: Permission::cases());
        $superBuilder = $this->createBuilder($superAdmin, [$facilityA, $facilityB]);

        // 1. Schedule codes preserved with facilityId parameter
        $codesNav = $superBuilder->build($this->makeRequest('app_facility_schedule_codes_index', ['facilityId' => self::FACILITY_A]));
        self::assertSame(
            '/app_facility_schedule_codes_index?facilityId='.self::FACILITY_B,
            $codesNav->switcherItems[1]->href,
        );

        // 2. Mail settings preserved with facilityId parameter
        $mailNav = $superBuilder->build($this->makeRequest('app_facility_mail_settings_index', ['facilityId' => self::FACILITY_A]));
        self::assertSame(
            '/app_facility_mail_settings_index?facilityId='.self::FACILITY_B,
            $mailNav->switcherItems[1]->href,
        );

        // 3. Lead approval settings now redirect cleanly to /settings#freigabekette
        $leadNav = $superBuilder->build($this->makeRequest('app_facility_lead_approval_settings', ['id' => self::FACILITY_A]));
        self::assertSame(
            '/app_facility_settings?_fragment=freigabekette&id='.self::FACILITY_B,
            $leadNav->switcherItems[1]->href,
        );

        // 4. Annual summary preserved as app_reporting_annual_default with facilityId parameter
        $annualNav = $superBuilder->build($this->makeRequest('app_reporting_annual', ['facilityId' => self::FACILITY_A, 'year' => '2026']));
        self::assertSame(
            '/app_reporting_annual_default?facilityId='.self::FACILITY_B,
            $annualNav->switcherItems[1]->href,
        );

        // 5. Own-carrier Carrier preserves lead approval settings, but falls back when lacking settings/mail/annual permissions
        $carrierMinimal = $this->makeActor(
            role: UserRole::Carrier,
            permissions: [Permission::FacilityView],
            carrierId: CarrierId::fromString(self::CARRIER_A),
        );
        $carrierBuilder = $this->createBuilder($carrierMinimal, [$facilityA, $facilityB]);

        self::assertSame(
            '/app_facility_dashboard?facilityId='.self::FACILITY_B,
            $carrierBuilder->build($this->makeRequest('app_facility_lead_approval_settings', ['id' => self::FACILITY_A]))->switcherItems[1]->href,
        );
        self::assertSame(
            '/app_facility_dashboard?facilityId='.self::FACILITY_B,
            $carrierBuilder->build($this->makeRequest('app_facility_schedule_codes_index', ['facilityId' => self::FACILITY_A]))->switcherItems[1]->href,
        );
        self::assertSame(
            '/app_facility_dashboard?facilityId='.self::FACILITY_B,
            $carrierBuilder->build($this->makeRequest('app_facility_mail_settings_index', ['facilityId' => self::FACILITY_A]))->switcherItems[1]->href,
        );
        self::assertSame(
            '/app_reporting_index?facilityId='.self::FACILITY_B,
            $carrierBuilder->build($this->makeRequest('app_reporting_annual_default', ['facilityId' => self::FACILITY_A]))->switcherItems[1]->href,
        );

        // 6. RegionalLead has FacilityManageSettings -> redirects to /settings#freigabekette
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
        $regionalLead = $this->makeActor(
            role: UserRole::RegionalLead,
            permissions: [Permission::FacilityView, Permission::FacilityManageSettings],
            carrierId: CarrierId::fromString(self::CARRIER_A),
        );
        $regionalBuilder = $this->createBuilder($regionalLead, [$facilityA, $facilityB], regionalLeadScopeLookup: $lookup);
        self::assertSame(
            '/app_facility_settings?_fragment=freigabekette&id='.self::FACILITY_B,
            $regionalBuilder->build($this->makeRequest('app_facility_lead_approval_settings', ['id' => self::FACILITY_A]))->switcherItems[1]->href,
        );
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

    private function requireGroup(AppShellNavigation $nav, string $key): NavGroup
    {
        foreach ($nav->groups as $group) {
            if ($group->key === $key) {
                return $group;
            }
        }

        self::fail(sprintf('Expected navigation group with key "%s" to exist.', $key));
    }

    /**
     * @return list<string>
     */
    private function primaryLabels(NavGroup $group): array
    {
        return array_map(static fn (NavItem $item): string => $item->label, $group->items);
    }

    /**
     * @return list<string>
     */
    private function moreLabels(NavGroup $group): array
    {
        return array_map(static fn (NavItem $item): string => $item->label, $group->moreItems);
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
            foreach ($group->moreItems as $moreItem) {
                $labels[] = $moreItem->label;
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
            foreach ($group->moreItems as $moreItem) {
                if ($moreItem->isActive) {
                    $labels[] = $moreItem->label;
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
            foreach ($group->moreItems as $moreItem) {
                if ($moreItem->key === $key) {
                    return $moreItem;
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
            foreach ($group->moreItems as $moreItem) {
                $hrefs[] = $moreItem->href;
            }
        }

        self::assertSame(array_values(array_unique($hrefs)), $hrefs, 'Navigation must not contain duplicate href URLs.');
    }

    private static function assertValidSubmenuInvariants(AppShellNavigation $nav): void
    {
        foreach ($nav->groups as $group) {
            self::assertSame($group->moreItems !== [], $group->hasMoreItems());

            $activeInItems = false;
            foreach ($group->items as $item) {
                if ($item->children === []) {
                    self::assertNull($item->subKey, sprintf('Item "%s" without children must not set subKey.', $item->key));
                    self::assertFalse($item->hasActiveChild, sprintf('Item "%s" without children must not set hasActiveChild.', $item->key));
                } else {
                    self::assertNotNull($item->subKey, sprintf('Item "%s" with children must set subKey.', $item->key));
                    $childActiveCount = 0;
                    foreach ($item->children as $child) {
                        self::assertSame([], $child->children, 'Sub-items must stay strictly within max depth 3.');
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

                if ($item->isActive || $item->hasActiveChild) {
                    $activeInItems = true;
                }
            }

            $activeInMore = false;
            foreach ($group->moreItems as $moreItem) {
                self::assertSame([], $moreItem->children, sprintf('Weiteres item "%s" must NEVER have children (max depth 3).', $moreItem->key));
                self::assertNull($moreItem->subKey, sprintf('Weiteres item "%s" must not set subKey.', $moreItem->key));
                self::assertFalse($moreItem->hasActiveChild, sprintf('Weiteres item "%s" must not set hasActiveChild.', $moreItem->key));
                if ($moreItem->isActive) {
                    $activeInMore = true;
                }
            }

            self::assertSame($activeInMore, $group->hasActiveMoreItem, sprintf('Group "%s" hasActiveMoreItem mismatch.', $group->key));
            self::assertSame($activeInItems || $activeInMore, $group->hasActiveItem, sprintf('Group "%s" hasActiveItem mismatch.', $group->key));
        }
    }
}
