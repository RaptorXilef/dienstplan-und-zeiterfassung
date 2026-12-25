<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\OrganizationTerminology;
use App\Contracts\Facility\TerminologyContextProviderInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Support\AssignedSupportTicketLookupInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class AppShellNavigationBuilder
{
    private const array FACILITY_ID_FROM_ID_ROUTES = [
        'app_facility_settings',
        'app_facility_settings_update',
        'app_facility_lead_approval_settings',
        'app_facility_lead_approval_settings_update',
        'app_facility_export_password_update',
        'app_facility_logo_upload',
        'app_facility_logo_delete',
        'app_facility_area_create',
        'app_facility_area_rename',
        'app_facility_area_delete',
        'app_facility_area_reorder',
        'app_facility_custom_qualification_add',
        'app_facility_custom_qualification_delete',
        'app_facility_custom_kita_role_add',
        'app_facility_custom_kita_role_delete',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private CurrentActorProviderInterface $actorProvider,
        private AuthorizationCheckerInterface $authorizationChecker,
        private UrlGeneratorInterface $urlGenerator,
        private RequestStack $requestStack,
        private ClockInterface $clock,
        private ?TerminologyContextProviderInterface $terminologyProvider = null,
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?AssignedSupportTicketLookupInterface $supportTicketLookup = null,
    ) {
    }

    public function build(?Request $requestOverride = null): AppShellNavigation
    {
        $actor = $this->actorProvider->getCurrentActor();
        if ($actor === null || !$actor->isActive()) {
            return AppShellNavigation::empty();
        }

        $request = $requestOverride ?? $this->requestStack->getCurrentRequest();
        $route = $this->extractRoute($request);
        $queryFacility = $this->extractNonEmptyQueryString($request, 'facility');
        $queryTab = $this->extractNonEmptyQueryString($request, 'tab');
        $routeStaffId = $this->extractRouteAttributeString($request, 'staffId')
            ?? $this->extractNonEmptyQueryString($request, 'staffId')
            ?? $this->extractNonEmptyQueryString($request, 'staff');

        $role = $actor->highestRole();
        $activeFacility = $this->resolveActiveFacility($actor, $request, $route, $queryFacility);
        $activeCarrierId = $this->resolveActiveCarrierId($actor, $request, $route);
        $terms = $this->resolveTerminology($activeFacility, $activeCarrierId);

        $isCarrierContextSubroute = $activeCarrierId !== null && (
            str_starts_with($route, 'app_carrier_mail_settings')
            || str_starts_with($route, 'app_carrier_schedule_codes')
            || str_starts_with($route, 'app_carrier_export_password')
            || str_starts_with($route, 'app_carrier_terminology')
            || str_starts_with($route, 'app_carrier_branding')
            || str_starts_with($route, 'app_carrier_logo')
            || str_starts_with($route, 'app_carrier_ees_settings')
            || str_starts_with($route, 'app_reporting_functions_carrier')
        );

        $groups = [];
        $hasTopLevelAccountsItem = false;

        $systemGroup = $this->buildSystemGroup($route);
        if ($systemGroup !== null) {
            $groups[] = $systemGroup;
        }

        $globalAdminGroup = $this->buildGlobalAdminGroup($role, $route, $queryFacility, $isCarrierContextSubroute);
        if ($globalAdminGroup !== null) {
            $groups[] = $globalAdminGroup;
            foreach ($globalAdminGroup->items as $item) {
                if ($item->key === 'global_users') {
                    $hasTopLevelAccountsItem = true;
                    break;
                }
            }
        }

        $carrierGroup = $this->buildCarrierGroup($actor, $role, $activeCarrierId, $route, $queryFacility, $terms);
        if ($carrierGroup !== null) {
            $groups[] = $carrierGroup;
            foreach ($carrierGroup->items as $item) {
                if ($item->key === 'carrier_users') {
                    $hasTopLevelAccountsItem = true;
                    break;
                }
            }
        }

        $regionalGroup = $this->buildRegionalLeadGroup($actor, $role, $route, $queryFacility, $terms);
        if ($regionalGroup !== null) {
            $groups[] = $regionalGroup;
            foreach ($regionalGroup->items as $item) {
                if ($item->key === 'regional_users') {
                    $hasTopLevelAccountsItem = true;
                    break;
                }
            }
        }

        if ($activeFacility !== null) {
            $facilityGroups = $this->buildFacilityGroups(
                actor: $actor,
                role: $role,
                facility: $activeFacility,
                route: $route,
                queryFacility: $queryFacility,
                queryTab: $queryTab,
                routeStaffId: $routeStaffId,
                hasTopLevelAccountsItem: $hasTopLevelAccountsItem,
                terms: $terms,
            );
            foreach ($facilityGroups as $group) {
                $groups[] = $group;
            }
        }

        $canSwitchFacilities = in_array($role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::Carrier, UserRole::RegionalLead], true);
        $switcherItems = $canSwitchFacilities
            ? $this->buildSwitcherItems($actor, $role, $activeFacility, $route)
            : [];

        $isNotificationsActive = str_starts_with($route, 'app_notifications_');
        $isSecurityActive = str_starts_with($route, 'identity_security_');
        $isSupportActive = str_starts_with($route, 'app_support_');

        $activeSectionTitle = $activeFacility->name ?? 'Dienstplan & Zeiterfassung';
        $activeGroupTitle = null;
        foreach ($groups as $group) {
            foreach ($group->items as $item) {
                foreach ($item->children as $child) {
                    if ($child->isActive) {
                        $activeSectionTitle = $child->label;
                        $activeGroupTitle = $group->label;
                        break 3;
                    }
                }

                if ($item->isActive) {
                    $activeSectionTitle = $item->label;
                    $activeGroupTitle = $group->label;
                    break 2;
                }
            }
        }

        if ($activeGroupTitle === null) {
            if ($isNotificationsActive) {
                $activeSectionTitle = 'Benachrichtigungen';
                $activeGroupTitle = 'Konto';
            } elseif ($isSecurityActive) {
                $activeSectionTitle = 'Konto & Sicherheit';
                $activeGroupTitle = 'Konto';
            } elseif ($isSupportActive) {
                $activeSectionTitle = 'Support / Fehler melden';
                $activeGroupTitle = 'Konto';
            }
        }

        return new AppShellNavigation(
            groups: $groups,
            activeFacilityId: $activeFacility?->id->toString(),
            activeFacilityName: $activeFacility?->name,
            switcherItems: $switcherItems,
            canSwitchFacilities: $canSwitchFacilities && $switcherItems !== [],
            activeSectionTitle: $activeSectionTitle,
            activeGroupTitle: $activeGroupTitle,
            hasAreaRestriction: $role === UserRole::Planer && $actor->getAllowedAreaIds() !== [],
            isScheduleRoute: in_array($route, ['app_schedule_index', 'app_schedule_week'], true),
            isNotificationsActive: $isNotificationsActive,
            isSecurityActive: $isSecurityActive,
            isSupportActive: $isSupportActive,
        );
    }

    private function buildSystemGroup(string $route): ?NavGroup
    {
        $items = [];

        if ($this->authorizationChecker->isGranted(Permission::SystemManageSuperAdmins->value)) {
            $items[] = new NavItem(
                key: 'system_maintenance',
                label: 'Systemwartung',
                href: $this->urlGenerator->generate('app_admin_system_index'),
                icon: 'wrench',
                isActive: str_starts_with($route, 'app_admin_system_'),
            );
        }

        if ($this->authorizationChecker->isGranted(UserRole::SuperAdmin->value)) {
            $items[] = new NavItem(
                key: 'security_settings',
                label: 'Sicherheitsrichtlinie',
                href: $this->urlGenerator->generate('app_admin_security_settings_index'),
                icon: 'lock',
                isActive: str_starts_with($route, 'app_admin_security_settings_'),
            );
        }

        if ($this->authorizationChecker->isGranted(Permission::SystemManagePermissionGroups->value)) {
            $items[] = new NavItem(
                key: 'permission_groups',
                label: 'Berechtigungsgruppen',
                href: $this->urlGenerator->generate('app_admin_permission_groups_index'),
                icon: 'key',
                isActive: str_starts_with($route, 'app_admin_permission_groups_'),
            );
        }

        if ($this->authorizationChecker->isGranted(UserRole::SuperAdmin->value)) {
            $items[] = new NavItem(
                key: 'system_mail',
                label: 'System-E-Mail',
                href: $this->urlGenerator->generate('app_admin_mail_settings_index'),
                icon: 'mail',
                isActive: str_starts_with($route, 'app_admin_mail_settings_'),
            );

            $items[] = new NavItem(
                key: 'legal',
                label: 'Rechtliches',
                href: $this->urlGenerator->generate('app_admin_legal_index'),
                icon: 'scale',
                isActive: str_starts_with($route, 'app_admin_legal_'),
            );

            $items[] = new NavItem(
                key: 'terminology',
                label: 'Begriffs-Katalog',
                href: $this->urlGenerator->generate('app_admin_terminology_index'),
                icon: 'tag',
                isActive: str_starts_with($route, 'app_admin_terminology_'),
            );
        }

        if ($this->authorizationChecker->isGranted(Permission::SystemViewAuditLog->value)) {
            $items[] = new NavItem(
                key: 'audit_log',
                label: 'Audit-Log',
                href: $this->urlGenerator->generate('app_admin_audit_log_index'),
                icon: 'file-text',
                isActive: str_starts_with($route, 'app_admin_audit_log_'),
            );
        }

        return $this->finalizeGroup(
            key: 'system',
            label: 'Systemkonfiguration',
            section: 'global',
            icon: 'shield',
            items: $items,
        );
    }

    private function buildGlobalAdminGroup(
        UserRole $role,
        string $route,
        ?string $queryFacility,
        bool $isCarrierContextSubroute,
    ): ?NavGroup {
        if (!$role->isGlobal()) {
            return null;
        }

        $canManageCarriers = $this->authorizationChecker->isGranted(Permission::CarrierManage->value);
        $canCreateFacility = $this->authorizationChecker->isGranted(Permission::FacilityCreate->value);

        if (!$canManageCarriers && !$canCreateFacility) {
            return null;
        }

        $items = [];

        if ($canManageCarriers) {
            $items[] = new NavItem(
                key: 'carriers',
                label: 'Traeger',
                href: $this->urlGenerator->generate('app_carrier_index'),
                icon: 'building',
                isActive: str_starts_with($route, 'app_carrier_') && !$isCarrierContextSubroute,
            );
        }

        $items[] = new NavItem(
            key: 'facilities',
            label: 'Einrichtungen',
            href: $this->urlGenerator->generate('app_facility_index'),
            icon: 'home',
            isActive: in_array($route, ['app_facility_index', 'app_facility_create'], true),
        );

        if ($canManageCarriers) {
            $items[] = new NavItem(
                key: 'facility_types',
                label: 'Einrichtungstypen',
                href: $this->urlGenerator->generate('app_admin_facility_types_index'),
                icon: 'layers',
                isActive: str_starts_with($route, 'app_admin_facility_types_'),
            );
        }

        if (
            $canManageCarriers
            || $this->authorizationChecker->isGranted(Permission::SystemManageSuperAdmins->value)
        ) {
            $items[] = new NavItem(
                key: 'global_users',
                label: 'Globale Benutzerkonten',
                href: $this->urlGenerator->generate('app_identity_users_index'),
                icon: 'users',
                isActive: str_starts_with($route, 'app_identity_users_') && $queryFacility === null,
            );
        }

        $openSupportCount = $this->supportTicketLookup?->countOpenOrInProgress() ?? 0;
        $items[] = new NavItem(
            key: 'admin_support',
            label: 'Support-Tickets',
            href: $this->urlGenerator->generate('app_admin_support_index'),
            icon: 'life-buoy',
            isActive: str_starts_with($route, 'app_admin_support_'),
            badgeCount: $openSupportCount > 0 ? $openSupportCount : null,
        );

        return $this->finalizeGroup(
            key: 'global_admin',
            label: 'Globale Verwaltung',
            section: 'global',
            icon: 'globe',
            items: $items,
        );
    }

    private function buildCarrierGroup(
        AuthenticatedActorInterface $actor,
        UserRole $role,
        ?CarrierId $activeCarrierId,
        string $route,
        ?string $queryFacility,
        OrganizationTerminology $terms,
    ): ?NavGroup {
        $isCarrierRole = $role === UserRole::Carrier;
        $canManageCarriers = $this->authorizationChecker->isGranted(Permission::CarrierManage->value);

        if (!$isCarrierRole && (!$canManageCarriers || $activeCarrierId === null)) {
            return null;
        }

        $items = [];

        if ($isCarrierRole) {
            $items[] = new NavItem(
                key: 'carrier_facilities',
                label: 'Meine '.$terms->unitPlural,
                href: $this->urlGenerator->generate('app_facility_index'),
                icon: 'home',
                isActive: in_array($route, ['app_facility_index', 'app_facility_create'], true),
            );

            if (
                $actor->hasEffectivePermission(Permission::AccountManageLeitung)
                || $actor->hasEffectivePermission(Permission::AccountManageFacilityUsers)
            ) {
                $items[] = new NavItem(
                    key: 'carrier_users',
                    label: $terms->orgSingular.'-Benutzerkonten',
                    href: $this->urlGenerator->generate('app_identity_users_index'),
                    icon: 'users',
                    isActive: str_starts_with($route, 'app_identity_users_') && $queryFacility === null,
                );
            }
        }

        if ($activeCarrierId !== null) {
            $carrierIdString = $activeCarrierId->toString();

            $items[] = new NavItem(
                key: 'carrier_mail',
                label: $terms->orgSingular.'-E-Mail',
                href: $this->urlGenerator->generate('app_carrier_mail_settings_index', [
                    'carrierId' => $carrierIdString,
                ]),
                icon: 'mail',
                isActive: str_starts_with($route, 'app_carrier_mail_settings'),
            );

            $items[] = new NavItem(
                key: 'carrier_schedule_codes',
                label: 'Notiz- & Code-Vorlagen',
                href: $this->urlGenerator->generate('app_carrier_schedule_codes_index', [
                    'carrierId' => $carrierIdString,
                ]),
                icon: 'tag',
                isActive: str_starts_with($route, 'app_carrier_schedule_codes'),
            );

            $items[] = new NavItem(
                key: 'carrier_export_password',
                label: $terms->orgSingular.'-Export-Passwort',
                href: $this->urlGenerator->generate('app_carrier_export_password_index', [
                    'id' => $carrierIdString,
                ]),
                icon: 'key',
                isActive: str_starts_with($route, 'app_carrier_export_password'),
            );

            $items[] = new NavItem(
                key: 'carrier_terminology',
                label: 'Bezeichnungen',
                href: $this->urlGenerator->generate('app_carrier_terminology_index', [
                    'id' => $carrierIdString,
                ]),
                icon: 'sliders',
                isActive: str_starts_with($route, 'app_carrier_terminology'),
            );

            $items[] = new NavItem(
                key: 'carrier_branding',
                label: 'Logo & Branding',
                href: $this->urlGenerator->generate('app_carrier_branding_index', [
                    'id' => $carrierIdString,
                ]),
                icon: 'image',
                isActive: str_starts_with($route, 'app_carrier_branding') || str_starts_with($route, 'app_carrier_logo'),
            );

            $items[] = new NavItem(
                key: 'carrier_ees_settings',
                label: 'Digitale Unterschrift (EES)',
                href: $this->urlGenerator->generate('app_carrier_ees_settings_index', [
                    'id' => $carrierIdString,
                ]),
                icon: 'check-square',
                isActive: str_starts_with($route, 'app_carrier_ees_settings'),
            );

            if ($actor->hasEffectivePermission(Permission::StaffViewPlanningData)) {
                $items[] = new NavItem(
                    key: 'carrier_functions',
                    label: 'Funktionsuebersicht',
                    href: $this->urlGenerator->generate('app_reporting_functions_carrier', [
                        'carrierId' => $carrierIdString,
                    ]),
                    icon: 'users',
                    isActive: str_starts_with($route, 'app_reporting_functions_carrier'),
                );
            }
        }

        return $this->finalizeGroup(
            key: 'carrier',
            label: $terms->isDefault() ? 'Traeger-Verwaltung' : $terms->orgSingular.'-Verwaltung',
            section: 'carrier',
            icon: 'building',
            items: $items,
            defaultExpanded: $isCarrierRole,
        );
    }

    private function buildRegionalLeadGroup(
        AuthenticatedActorInterface $actor,
        UserRole $role,
        string $route,
        ?string $queryFacility,
        OrganizationTerminology $terms,
    ): ?NavGroup {
        if ($role !== UserRole::RegionalLead) {
            return null;
        }

        $items = [
            new NavItem(
                key: 'regional_facilities',
                label: 'Meine '.$terms->unitPlural,
                href: $this->urlGenerator->generate('app_facility_index'),
                icon: 'home',
                isActive: in_array($route, ['app_facility_index', 'app_facility_create'], true),
            ),
        ];

        if (
            $actor->hasEffectivePermission(Permission::AccountManageLeitung)
            || $actor->hasEffectivePermission(Permission::AccountManageFacilityUsers)
        ) {
            $items[] = new NavItem(
                key: 'regional_users',
                label: $terms->regionSingular.'-Benutzerkonten',
                href: $this->urlGenerator->generate('app_identity_users_index'),
                icon: 'users',
                isActive: str_starts_with($route, 'app_identity_users_') && $queryFacility === null,
            );
        }

        if ($actor->hasEffectivePermission(Permission::StaffViewPlanningData)) {
            $items[] = new NavItem(
                key: 'regional_functions',
                label: 'Funktionsuebersicht',
                href: $this->urlGenerator->generate('app_reporting_functions_regional'),
                icon: 'users',
                isActive: str_starts_with($route, 'app_reporting_functions_regional'),
            );
        }

        return $this->finalizeGroup(
            key: 'regional',
            label: $terms->isDefault() ? 'Regionalleitung' : $terms->regionSingular.'-Verwaltung',
            section: 'carrier',
            icon: 'building',
            items: $items,
            defaultExpanded: true,
        );
    }

    /**
     * @return list<NavGroup>
     */
    private function buildFacilityGroups(
        AuthenticatedActorInterface $actor,
        UserRole $role,
        FacilitySummary $facility,
        string $route,
        ?string $queryFacility,
        ?string $queryTab,
        ?string $routeStaffId,
        bool $hasTopLevelAccountsItem,
        OrganizationTerminology $terms,
    ): array {
        $facilityId = $facility->id->toString();
        $subject = FacilityAccessSubject::fromSummary($facility);

        $canViewFacility = $this->authorizationChecker->isGranted(Permission::FacilityView->value, $subject);
        $canViewSensitive = $this->authorizationChecker->isGranted(Permission::ScheduleViewSensitive->value, $subject);
        $canEditSchedule = $this->authorizationChecker->isGranted(Permission::ScheduleEdit->value, $subject)
            || ($canViewFacility && $actor->hasEffectivePermission(Permission::ScheduleEdit));
        $canClockOwn = $this->authorizationChecker->isGranted(Permission::TimeTrackingClockOwn->value, $subject);
        $canViewAllTimeTracking = $this->authorizationChecker->isGranted(Permission::TimeTrackingViewAll->value, $subject);
        $canEditTimeTrackingRetroactive = $this->authorizationChecker->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject)
            || ($canViewFacility && $actor->hasEffectivePermission(Permission::TimeTrackingEditRetroactive));
        $canSubmitOwnAbsence = $this->authorizationChecker->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject);
        $canManageAbsence = $this->authorizationChecker->isGranted(Permission::AbsenceRequestManage->value, $subject);
        $canApproveLeadRequests = $this->leadApprovalPolicy?->canActorApproveFacilityLeadRequest($actor, $facility->id) ?? false;
        $canConfigureLeadApproval = $this->leadApprovalPolicy?->canConfigureFacilityLeadApproval($actor, $facility->id) ?? false;
        $canSubmitOwnDayEvent = $this->authorizationChecker->isGranted(Permission::DayEventSubmitOwn->value, $subject);

        $linkedStaffId = $actor->getLinkedStaffId();
        $canViewOwnRecords = false;
        if ($linkedStaffId !== null) {
            $ownSubject = FacilityAccessSubject::fromSummary($facility, staffId: $linkedStaffId);
            $canViewOwnRecords = $this->authorizationChecker->isGranted(Permission::EmployeeViewOwnRecords->value, $ownSubject);
        }

        if ($role === UserRole::Mitarbeiter) {
            $employeeGroup = $this->buildEmployeeSelfServiceGroup(
                facility: $facility,
                facilityId: $facilityId,
                linkedStaffIdString: $linkedStaffId?->toString(),
                route: $route,
                canViewFacility: $canViewFacility,
                canViewOwnRecords: $canViewOwnRecords,
                canClockOwn: $canClockOwn,
                canSubmitOwnAbsence: $canSubmitOwnAbsence,
                canSubmitOwnDayEvent: $canSubmitOwnDayEvent,
            );

            return $employeeGroup !== null ? [$employeeGroup] : [];
        }

        $isLinkedStaffManagerOrPlanner = $linkedStaffId !== null
            && in_array($role, [UserRole::Leitung, UserRole::Planer], true);

        $hasOwnTimeTrackingItem = $isLinkedStaffManagerOrPlanner
            && $facility->timeTrackingEnabled
            && $canClockOwn;
        $hasOwnAbsenceItem = $isLinkedStaffManagerOrPlanner && $canSubmitOwnAbsence;
        $hasOwnCalendarItem = $isLinkedStaffManagerOrPlanner && $canViewFacility;
        $hasOwnTimesheetItem = $isLinkedStaffManagerOrPlanner && $canViewOwnRecords;

        $isOwnCalendarActiveInSelfService = $hasOwnCalendarItem && (
            $route === 'app_calendar_default'
            || (
                str_starts_with($route, 'app_calendar_')
                && ($routeStaffId === null || $routeStaffId === $linkedStaffId->toString())
            )
        );

        $isOwnTimesheetActiveInSelfService = $hasOwnTimesheetItem && (
            ($route === 'app_reporting_timesheet_default' && ($routeStaffId === null || $routeStaffId === $linkedStaffId->toString()))
            || (
                str_starts_with($route, 'app_reporting_timesheet')
                && !str_starts_with($route, 'app_reporting_timesheet_bulk')
                && $routeStaffId === $linkedStaffId->toString()
            )
        );

        $groups = [];

        $managementGroup = $this->buildFacilityManagementGroup(
            role: $role,
            facility: $facility,
            facilityId: $facilityId,
            subject: $subject,
            route: $route,
            queryFacility: $queryFacility,
            queryTab: $queryTab,
            canViewFacility: $canViewFacility,
            canViewSensitive: $canViewSensitive,
            canManageAbsence: $canManageAbsence,
            canApproveLeadRequests: $canApproveLeadRequests,
            canConfigureLeadApproval: $canConfigureLeadApproval,
            canEditSchedule: $canEditSchedule,
            canViewAllTimeTracking: $canViewAllTimeTracking,
            canEditTimeTrackingRetroactive: $canEditTimeTrackingRetroactive,
            hasTopLevelAccountsItem: $hasTopLevelAccountsItem,
            hasOwnTimeTrackingItem: $hasOwnTimeTrackingItem,
            hasOwnAbsenceItem: $hasOwnAbsenceItem,
            hasOwnCalendarItem: $hasOwnCalendarItem,
            isOwnCalendarActiveInSelfService: $isOwnCalendarActiveInSelfService,
            isOwnTimesheetActiveInSelfService: $isOwnTimesheetActiveInSelfService,
            terms: $terms,
        );
        if ($managementGroup !== null) {
            $groups[] = $managementGroup;
        }

        $planningGroup = $this->buildPlanningGroup(
            facilityId: $facilityId,
            route: $route,
            canViewFacility: $canViewFacility,
            canEditSchedule: $canEditSchedule,
            canViewSensitive: $canViewSensitive,
        );
        if ($planningGroup !== null) {
            $groups[] = $planningGroup;
        }

        if ($isLinkedStaffManagerOrPlanner) {
            $linkedSelfServiceGroup = $this->buildLinkedManagerSelfServiceGroup(
                facilityId: $facilityId,
                linkedStaffIdString: $linkedStaffId->toString(),
                route: $route,
                queryTab: $queryTab,
                hasOwnTimeTrackingItem: $hasOwnTimeTrackingItem,
                hasOwnAbsenceItem: $hasOwnAbsenceItem,
                canManageAbsence: $canManageAbsence,
                canSubmitOwnDayEvent: $canSubmitOwnDayEvent,
                hasOwnCalendarItem: $hasOwnCalendarItem,
                isOwnCalendarActive: $isOwnCalendarActiveInSelfService,
                hasOwnTimesheetItem: $hasOwnTimesheetItem,
                isOwnTimesheetActive: $isOwnTimesheetActiveInSelfService,
            );
            if ($linkedSelfServiceGroup !== null) {
                $groups[] = $linkedSelfServiceGroup;
            }
        }

        return $groups;
    }

    private function buildFacilityManagementGroup(
        UserRole $role,
        FacilitySummary $facility,
        string $facilityId,
        FacilityAccessSubject $subject,
        string $route,
        ?string $queryFacility,
        ?string $queryTab,
        bool $canViewFacility,
        bool $canViewSensitive,
        bool $canManageAbsence,
        bool $canApproveLeadRequests,
        bool $canConfigureLeadApproval,
        bool $canEditSchedule,
        bool $canViewAllTimeTracking,
        bool $canEditTimeTrackingRetroactive,
        bool $hasTopLevelAccountsItem,
        bool $hasOwnTimeTrackingItem,
        bool $hasOwnAbsenceItem,
        bool $hasOwnCalendarItem,
        bool $isOwnCalendarActiveInSelfService,
        bool $isOwnTimesheetActiveInSelfService,
        OrganizationTerminology $terms,
    ): ?NavGroup {
        $items = [];

        if ($canViewFacility) {
            $items[] = new NavItem(
                key: 'facility_dashboard',
                label: $role === UserRole::Planer ? 'Planungs-Cockpit' : 'Leitungs-Cockpit',
                href: $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $facilityId]),
                icon: 'layout-dashboard',
                isActive: $route === 'app_facility_dashboard',
            );
        }

        if (
            $this->authorizationChecker->isGranted(Permission::StaffViewPlanningData->value, $subject)
            || $this->authorizationChecker->isGranted(Permission::StaffViewSensitiveData->value, $subject)
        ) {
            $items[] = new NavItem(
                key: 'staff',
                label: 'Mitarbeitende',
                href: $this->urlGenerator->generate('app_staff_index', ['id' => $facilityId]),
                icon: 'users',
                isActive: str_starts_with($route, 'app_staff_'),
            );
        }

        if (
            $this->authorizationChecker->isGranted(Permission::AccountManageFacilityUsers->value, $subject)
            || $this->authorizationChecker->isGranted(Permission::AccountManageLeitung->value, $subject)
        ) {
            $items[] = new NavItem(
                key: 'facility_accounts',
                label: $terms->isDefault() ? 'Einrichtungs-Konten' : $terms->unitSingular.'-Konten',
                href: $this->urlGenerator->generate('app_identity_users_index', ['facility' => $facilityId]),
                icon: 'user-cog',
                isActive: str_starts_with($route, 'app_identity_users_')
                    && ($queryFacility === $facilityId || !$hasTopLevelAccountsItem),
            );
        }

        if ($canManageAbsence || $canApproveLeadRequests) {
            $items[] = new NavItem(
                key: 'absence_approvals',
                label: 'Antraege & Kontingente',
                href: $this->urlGenerator->generate('app_absence_requests_hub', [
                    'facilityId' => $facilityId,
                    'tab' => 'approvals',
                ]),
                icon: 'calendar-check',
                isActive: str_starts_with($route, 'app_absence_requests_')
                    && (!$hasOwnAbsenceItem || $queryTab !== 'requests'),
            );
        }

        if ($canApproveLeadRequests && !$canEditSchedule) {
            $items[] = new NavItem(
                key: 'lead_schedule_changes',
                label: 'Tausch & Zeit anpassen',
                href: $this->urlGenerator->generate('app_schedule_changes', ['facilityId' => $facilityId]),
                icon: 'repeat',
                isActive: str_starts_with($route, 'app_schedule_changes'),
            );
        }

        if (
            $facility->timeTrackingEnabled
            && $canViewAllTimeTracking
            && ($role !== UserRole::Planer || $canEditTimeTrackingRetroactive)
        ) {
            $isTeamTimeActive = $route === 'app_time_tracking_overview'
                || str_starts_with($route, 'app_time_tracking_record_')
                || (!$hasOwnTimeTrackingItem && str_starts_with($route, 'app_time_tracking_'));

            $items[] = new NavItem(
                key: 'team_time_tracking',
                label: 'Team-Stempeluhr',
                href: $this->urlGenerator->generate('app_time_tracking_overview', ['facilityId' => $facilityId]),
                icon: 'clock',
                isActive: $isTeamTimeActive,
            );
        }

        if ($this->authorizationChecker->isGranted(Permission::OvertimeCreditManage->value, $subject)) {
            $items[] = new NavItem(
                key: 'overtime_credits',
                label: 'Mehrzeit-Gutschriften',
                href: $this->urlGenerator->generate('app_overtime_credits_index', ['facilityId' => $facilityId]),
                icon: 'plus-circle',
                isActive: str_starts_with($route, 'app_overtime_credits_'),
            );
        }

        if ($canViewFacility) {
            $today = $this->clock->today();
            $currentYear = (int) $today->format('Y');
            $currentMonth = (int) $today->format('n');
            $rolloverSourceYear = $facility->annualSummaryCutoffDate->resolvePeriodForDate($today)->endYear;

            $reportingChildren = [];

            if ($canViewSensitive) {
                $reportingChildren[] = new NavItem(
                    key: 'reporting_timesheet',
                    label: 'Monats-Zeiterfassung',
                    href: $this->urlGenerator->generate('app_reporting_timesheet_default', ['facilityId' => $facilityId]),
                    icon: 'file-text',
                    isActive: str_starts_with($route, 'app_reporting_timesheet')
                        && !str_starts_with($route, 'app_reporting_timesheet_bulk')
                        && !$isOwnTimesheetActiveInSelfService,
                );
            }

            if (
                $canViewSensitive
                && in_array($role, [UserRole::Leitung, UserRole::RegionalLead, UserRole::Carrier, UserRole::Admin, UserRole::SuperAdmin], true)
            ) {
                $reportingChildren[] = new NavItem(
                    key: 'reporting_timesheet_bulk',
                    label: 'Sammel-Zeiterfassung',
                    href: $this->urlGenerator->generate('app_reporting_timesheet_bulk', [
                        'facilityId' => $facilityId,
                        'year' => $currentYear,
                        'month' => $currentMonth,
                    ]),
                    icon: 'layers',
                    isActive: str_starts_with($route, 'app_reporting_timesheet_bulk'),
                );
            }

            $reportingChildren[] = new NavItem(
                key: 'reporting_areas',
                label: 'Bereichs- & Etagenplan',
                href: $this->urlGenerator->generate('app_reporting_areas_default', ['facilityId' => $facilityId]),
                icon: 'grid',
                isActive: str_starts_with($route, 'app_reporting_areas'),
            );

            if (
                in_array($role, [UserRole::Planer, UserRole::Leitung, UserRole::RegionalLead, UserRole::Carrier, UserRole::Admin, UserRole::SuperAdmin], true)
                && $this->authorizationChecker->isGranted(Permission::StaffViewPlanningData->value, $subject)
            ) {
                $reportingChildren[] = new NavItem(
                    key: 'reporting_functions',
                    label: 'Funktionsuebersicht',
                    href: $this->urlGenerator->generate('app_reporting_functions_facility', ['facilityId' => $facilityId]),
                    icon: 'users',
                    isActive: str_starts_with($route, 'app_reporting_functions_facility'),
                );
            }

            if ($canViewSensitive || $role === UserRole::Planer) {
                $calendarHref = $hasOwnCalendarItem
                    ? $this->urlGenerator->generate('app_reporting_index', [
                        'facilityId' => $facilityId,
                        '_fragment' => 'calendar',
                    ])
                    : $this->urlGenerator->generate('app_calendar_default', ['facilityId' => $facilityId]);

                $reportingChildren[] = new NavItem(
                    key: 'reporting_calendar',
                    label: 'Mitarbeiter-Kalender',
                    href: $calendarHref,
                    icon: 'calendar',
                    isActive: str_starts_with($route, 'app_calendar_') && !$isOwnCalendarActiveInSelfService,
                );
            }

            if ($this->authorizationChecker->isGranted(Permission::ReportViewAnnual->value, $subject)) {
                $reportingChildren[] = new NavItem(
                    key: 'reporting_annual',
                    label: 'Jahreszusammenfassung',
                    href: $this->urlGenerator->generate('app_reporting_annual_default', ['facilityId' => $facilityId]),
                    icon: 'bar-chart',
                    isActive: str_starts_with($route, 'app_reporting_annual'),
                );
            }

            if ($this->authorizationChecker->isGranted(Permission::ReportRunYearRollover->value, $subject)) {
                $reportingChildren[] = new NavItem(
                    key: 'reporting_year_rollover',
                    label: 'Jahreswechsel',
                    href: $this->urlGenerator->generate('app_reporting_year_rollover_preview', [
                        'facilityId' => $facilityId,
                        'sourceYear' => $rolloverSourceYear,
                    ]),
                    icon: 'repeat',
                    isActive: str_starts_with($route, 'app_reporting_year_rollover'),
                );
            }

            $reportingParent = new NavItem(
                key: 'reporting',
                label: $role === UserRole::Planer ? 'Team-Berichte' : 'Berichte & Jahresabschluss',
                href: $this->urlGenerator->generate('app_reporting_index', ['facilityId' => $facilityId]),
                icon: 'bar-chart',
                isActive: (
                    str_starts_with($route, 'app_reporting_')
                    && !str_starts_with($route, 'app_reporting_functions_regional')
                    && !str_starts_with($route, 'app_reporting_functions_carrier')
                    && !$isOwnTimesheetActiveInSelfService
                ) || (
                    str_starts_with($route, 'app_calendar_')
                    && !$isOwnCalendarActiveInSelfService
                ),
            );

            $items[] = $this->withChildren($reportingParent, $reportingChildren, 'reporting');
        }

        $canManageSettings = $this->authorizationChecker->isGranted(Permission::FacilityManageSettings->value, $subject);
        $canManageMailSettings = $this->authorizationChecker->isGranted(Permission::FacilityManageMailSettings->value, $subject);
        $canExportData = $this->authorizationChecker->isGranted(Permission::FacilityExportData->value, $subject);

        if ($canManageSettings) {
            $settingsChildren = [
                new NavItem(
                    key: 'facility_schedule_codes',
                    label: 'Notiz- & Code-Vorlagen',
                    href: $this->urlGenerator->generate('app_facility_schedule_codes_index', ['facilityId' => $facilityId]),
                    icon: 'tag',
                    isActive: str_starts_with($route, 'app_facility_schedule_codes_'),
                ),
            ];

            if ($canManageMailSettings) {
                $settingsChildren[] = new NavItem(
                    key: 'facility_mail_settings',
                    label: 'E-Mail-Ausgang',
                    href: $this->urlGenerator->generate('app_facility_mail_settings_index', ['facilityId' => $facilityId]),
                    icon: 'mail',
                    isActive: str_starts_with($route, 'app_facility_mail_settings_'),
                );
            }

            if ($canExportData) {
                $settingsChildren[] = new NavItem(
                    key: 'facility_export',
                    label: 'Datenexport',
                    href: $this->urlGenerator->generate('app_facility_export_index', ['facilityId' => $facilityId]),
                    icon: 'download',
                    isActive: str_starts_with($route, 'app_facility_export_'),
                );
            }

            $isSettingsActive = in_array($route, [
                'app_facility_settings',
                'app_facility_settings_update',
                'app_facility_lead_approval_settings',
                'app_facility_lead_approval_settings_update',
                'app_facility_export_password_update',
                'app_facility_logo_upload',
                'app_facility_logo_delete',
            ], true)
                || str_starts_with($route, 'app_facility_area_')
                || str_starts_with($route, 'app_facility_custom_');

            $settingsParent = new NavItem(
                key: 'facility_settings',
                label: 'Einstellungen',
                href: $this->urlGenerator->generate('app_facility_settings', ['id' => $facilityId]),
                icon: 'settings',
                isActive: $isSettingsActive,
            );

            $items[] = $this->withChildren($settingsParent, $settingsChildren, 'facility_settings');
        } else {
            if ($canConfigureLeadApproval) {
                $items[] = new NavItem(
                    key: 'facility_lead_approval',
                    label: 'Freigabekette',
                    href: $this->urlGenerator->generate('app_facility_lead_approval_settings', ['id' => $facilityId]),
                    icon: 'shield',
                    isActive: str_starts_with($route, 'app_facility_lead_approval_settings'),
                );
            }
            if ($canManageMailSettings) {
                $items[] = new NavItem(
                    key: 'facility_mail_settings',
                    label: 'E-Mail-Ausgang',
                    href: $this->urlGenerator->generate('app_facility_mail_settings_index', ['facilityId' => $facilityId]),
                    icon: 'mail',
                    isActive: str_starts_with($route, 'app_facility_mail_settings_'),
                );
            }

            if ($canExportData) {
                $items[] = new NavItem(
                    key: 'facility_export',
                    label: 'Datenexport',
                    href: $this->urlGenerator->generate('app_facility_export_index', ['facilityId' => $facilityId]),
                    icon: 'download',
                    isActive: str_starts_with($route, 'app_facility_export_'),
                );
            }
        }

        return $this->finalizeGroup(
            key: 'facility_management',
            label: $terms->isDefault() ? 'Einrichtung & Personal' : $terms->unitSingular.' & Personal',
            section: 'facility',
            icon: 'briefcase',
            items: $items,
            defaultExpanded: true,
        );
    }

    private function buildPlanningGroup(
        string $facilityId,
        string $route,
        bool $canViewFacility,
        bool $canEditSchedule,
        bool $canViewSensitive,
    ): ?NavGroup {
        if (!$canEditSchedule && !$canViewSensitive) {
            return null;
        }

        $items = [];

        if ($canViewFacility) {
            $items[] = new NavItem(
                key: 'schedule_matrix',
                label: 'Wochen-Planungsmatrix',
                href: $this->urlGenerator->generate('app_schedule_index', ['facilityId' => $facilityId]),
                icon: 'calendar',
                isActive: in_array($route, ['app_schedule_index', 'app_schedule_week'], true),
            );
        }

        if ($canViewFacility && $canEditSchedule) {
            $items[] = new NavItem(
                key: 'schedule_releases',
                label: 'Freigabe-Uebersicht',
                href: $this->urlGenerator->generate('app_schedule_releases', ['facilityId' => $facilityId]),
                icon: 'check-square',
                isActive: str_starts_with($route, 'app_schedule_releases'),
            );
        }

        if ($canViewFacility) {
            $items[] = new NavItem(
                key: 'schedule_changes',
                label: 'Tausch & Freigaben',
                href: $this->urlGenerator->generate('app_schedule_changes', ['facilityId' => $facilityId]),
                icon: 'repeat',
                isActive: str_starts_with($route, 'app_schedule_changes'),
            );
        }

        $automationChildren = [];
        if ($canViewFacility && $canEditSchedule) {
            $automationChildren[] = new NavItem(
                key: 'automation_auto_schedule',
                label: 'Auto-Planer',
                href: $this->urlGenerator->generate('app_automation_auto_schedule', ['facilityId' => $facilityId]),
                icon: 'sparkles',
                isActive: str_starts_with($route, 'app_automation_auto_schedule'),
            );
        }

        $automationParent = new NavItem(
            key: 'automation',
            label: 'Automatisierung',
            href: $this->urlGenerator->generate('app_automation_index', ['facilityId' => $facilityId]),
            icon: 'sliders',
            isActive: str_starts_with($route, 'app_automation_'),
        );

        $items[] = $this->withChildren($automationParent, $automationChildren, 'automation');

        return $this->finalizeGroup(
            key: 'planning',
            label: 'Dienstplanung',
            section: 'facility',
            icon: 'calendar',
            items: $items,
            defaultExpanded: true,
        );
    }

    private function buildEmployeeSelfServiceGroup(
        FacilitySummary $facility,
        string $facilityId,
        ?string $linkedStaffIdString,
        string $route,
        bool $canViewFacility,
        bool $canViewOwnRecords,
        bool $canClockOwn,
        bool $canSubmitOwnAbsence,
        bool $canSubmitOwnDayEvent,
    ): ?NavGroup {
        $items = [];
        $hasLinkedStaff = $linkedStaffIdString !== null;

        if ($canViewFacility) {
            $items[] = new NavItem(
                key: 'my_day',
                label: 'Mein Tag',
                href: $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $facilityId]),
                icon: 'layout-dashboard',
                isActive: $route === 'app_facility_dashboard',
            );
        }

        if ($hasLinkedStaff && $facility->timeTrackingEnabled && $canClockOwn) {
            $items[] = new NavItem(
                key: 'my_time_tracking',
                label: 'Meine Stempeluhr',
                href: $this->urlGenerator->generate('app_time_tracking_dashboard', ['facilityId' => $facilityId]),
                icon: 'clock',
                isActive: str_starts_with($route, 'app_time_tracking_'),
            );
        }

        if ($canViewFacility) {
            $scheduleChildren = [];
            if ($hasLinkedStaff) {
                $scheduleChildren[] = new NavItem(
                    key: 'my_calendar',
                    label: 'Mein Kalender',
                    href: $this->urlGenerator->generate('app_calendar_default', ['facilityId' => $facilityId]),
                    icon: 'calendar',
                    isActive: str_starts_with($route, 'app_calendar_'),
                );
                $scheduleChildren[] = new NavItem(
                    key: 'my_changes',
                    label: 'Tausch & Zeit anpassen',
                    href: $this->urlGenerator->generate('app_schedule_changes', ['facilityId' => $facilityId]),
                    icon: 'repeat',
                    isActive: str_starts_with($route, 'app_schedule_changes'),
                );

                if ($canSubmitOwnDayEvent) {
                    $scheduleChildren[] = new NavItem(
                        key: 'my_events',
                        label: 'Meine Tagesereignisse',
                        href: $this->urlGenerator->generate('app_schedule_my_events', ['facilityId' => $facilityId]),
                        icon: 'sparkles',
                        isActive: str_starts_with($route, 'app_schedule_my_events'),
                    );
                }
            }

            $scheduleParent = new NavItem(
                key: 'my_schedule',
                label: 'Mein Dienstplan',
                href: $this->urlGenerator->generate('app_schedule_index', ['facilityId' => $facilityId]),
                icon: 'calendar',
                isActive: in_array($route, ['app_schedule_index', 'app_schedule_week'], true),
            );

            $items[] = $this->withChildren($scheduleParent, $scheduleChildren, 'my_schedule');
        }

        if ($hasLinkedStaff && $canSubmitOwnAbsence) {
            $items[] = new NavItem(
                key: 'my_requests',
                label: 'Meine Antraege',
                href: $this->urlGenerator->generate('app_absence_requests_hub', [
                    'facilityId' => $facilityId,
                    'tab' => 'requests',
                ]),
                icon: 'calendar-check',
                isActive: str_starts_with($route, 'app_absence_requests_'),
            );
        }

        if ($hasLinkedStaff && $canViewFacility) {
            $reportingChildren = [
                new NavItem(
                    key: 'my_period_schedule',
                    label: 'Mein Zeitraumplan',
                    href: $this->urlGenerator->generate('app_reporting_employee_schedule', [
                        'facilityId' => $facilityId,
                        'staffId' => $linkedStaffIdString,
                        'preset' => 'month',
                    ]),
                    icon: 'calendar',
                    isActive: str_starts_with($route, 'app_reporting_employee_schedule'),
                ),
            ];

            if ($facility->employeesCanViewTeamSchedule) {
                $reportingChildren[] = new NavItem(
                    key: 'my_area_schedule',
                    label: 'Bereichsplan',
                    href: $this->urlGenerator->generate('app_reporting_areas_default', ['facilityId' => $facilityId]),
                    icon: 'grid',
                    isActive: str_starts_with($route, 'app_reporting_areas'),
                );
            }

            if ($canViewOwnRecords) {
                $reportingChildren[] = new NavItem(
                    key: 'my_reports_overview',
                    label: 'Berichte-Uebersicht',
                    href: $this->urlGenerator->generate('app_reporting_index', ['facilityId' => $facilityId]),
                    icon: 'bar-chart',
                    isActive: $route === 'app_reporting_index',
                );
            }

            $reportingParent = new NavItem(
                key: 'my_reporting',
                label: 'Meine Zeiterfassung',
                href: $canViewOwnRecords
                    ? $this->urlGenerator->generate('app_reporting_timesheet_default', [
                        'facilityId' => $facilityId,
                        'staff' => $linkedStaffIdString,
                    ])
                    : $this->urlGenerator->generate('app_reporting_index', ['facilityId' => $facilityId]),
                icon: 'file-text',
                isActive: $canViewOwnRecords
                    ? str_starts_with($route, 'app_reporting_timesheet')
                    : $route === 'app_reporting_index',
            );

            $items[] = $this->withChildren($reportingParent, $reportingChildren, 'my_reporting');
        } elseif ($facility->employeesCanViewTeamSchedule && $canViewFacility) {
            $items[] = new NavItem(
                key: 'my_area_schedule',
                label: 'Bereichsplan',
                href: $this->urlGenerator->generate('app_reporting_areas_default', ['facilityId' => $facilityId]),
                icon: 'grid',
                isActive: str_starts_with($route, 'app_reporting_areas'),
            );
        }

        return $this->finalizeGroup(
            key: 'self_service',
            label: 'Mein Bereich',
            section: 'self_service',
            icon: 'user',
            items: $items,
            defaultExpanded: true,
        );
    }

    private function buildLinkedManagerSelfServiceGroup(
        string $facilityId,
        string $linkedStaffIdString,
        string $route,
        ?string $queryTab,
        bool $hasOwnTimeTrackingItem,
        bool $hasOwnAbsenceItem,
        bool $canManageAbsence,
        bool $canSubmitOwnDayEvent,
        bool $hasOwnCalendarItem,
        bool $isOwnCalendarActive,
        bool $hasOwnTimesheetItem,
        bool $isOwnTimesheetActive,
    ): ?NavGroup {
        $items = [];

        if ($hasOwnCalendarItem) {
            $items[] = new NavItem(
                key: 'my_calendar',
                label: 'Mein Kalender',
                href: $this->urlGenerator->generate('app_calendar_default', ['facilityId' => $facilityId]),
                icon: 'calendar',
                isActive: $isOwnCalendarActive,
            );
        }

        if ($hasOwnTimeTrackingItem) {
            $items[] = new NavItem(
                key: 'my_time_tracking',
                label: 'Meine Stempeluhr',
                href: $this->urlGenerator->generate('app_time_tracking_dashboard', ['facilityId' => $facilityId]),
                icon: 'clock',
                isActive: $route === 'app_time_tracking_dashboard'
                    || (
                        str_starts_with($route, 'app_time_tracking_')
                        && $route !== 'app_time_tracking_overview'
                        && !str_starts_with($route, 'app_time_tracking_record_')
                    ),
            );
        }

        if ($hasOwnAbsenceItem) {
            $items[] = new NavItem(
                key: 'my_requests',
                label: 'Meine Antraege',
                href: $this->urlGenerator->generate('app_absence_requests_hub', [
                    'facilityId' => $facilityId,
                    'tab' => 'requests',
                ]),
                icon: 'calendar-check',
                isActive: str_starts_with($route, 'app_absence_requests_')
                    && (!$canManageAbsence || $queryTab === 'requests'),
            );
        }

        if ($canSubmitOwnDayEvent) {
            $items[] = new NavItem(
                key: 'my_events',
                label: 'Meine Tagesereignisse',
                href: $this->urlGenerator->generate('app_schedule_my_events', ['facilityId' => $facilityId]),
                icon: 'sparkles',
                isActive: str_starts_with($route, 'app_schedule_my_events'),
            );
        }

        if ($hasOwnTimesheetItem) {
            $items[] = new NavItem(
                key: 'my_reporting',
                label: 'Meine Zeiterfassung',
                href: $this->urlGenerator->generate('app_reporting_timesheet_default', [
                    'facilityId' => $facilityId,
                    'staff' => $linkedStaffIdString,
                ]),
                icon: 'file-text',
                isActive: $isOwnTimesheetActive,
            );
        }

        return $this->finalizeGroup(
            key: 'self_service',
            label: 'Mein Bereich',
            section: 'self_service',
            icon: 'user',
            items: $items,
            defaultExpanded: false,
        );
    }

    /**
     * @param list<NavItem> $children
     */
    private function withChildren(NavItem $parent, array $children, string $subKey): NavItem
    {
        if ($children === []) {
            return $parent;
        }

        $hasActiveChild = false;
        foreach ($children as $child) {
            if ($child->isActive) {
                $hasActiveChild = true;
                break;
            }
        }

        return new NavItem(
            key: $parent->key,
            label: $parent->label,
            href: $parent->href,
            icon: $parent->icon,
            isActive: $hasActiveChild ? false : $parent->isActive,
            badgeCount: $parent->badgeCount,
            children: $children,
            hasActiveChild: $hasActiveChild,
            subKey: $subKey,
        );
    }

    /**
     * @param list<NavItem> $items
     */
    private function finalizeGroup(
        string $key,
        string $label,
        string $section,
        string $icon,
        array $items,
        bool $defaultExpanded = false,
    ): ?NavGroup {
        if ($items === []) {
            return null;
        }

        $hasActiveItem = false;
        foreach ($items as $item) {
            if ($item->isActive || $item->hasActiveChild) {
                $hasActiveItem = true;
                break;
            }
        }

        return new NavGroup(
            key: $key,
            label: $label,
            section: $section,
            icon: $icon,
            items: $items,
            hasActiveItem: $hasActiveItem,
            defaultExpanded: $defaultExpanded || $hasActiveItem,
        );
    }

    /**
     * @return list<FacilitySwitcherItem>
     */
    private function buildSwitcherItems(
        AuthenticatedActorInterface $actor,
        UserRole $role,
        ?FacilitySummary $activeFacility,
        string $route,
    ): array {
        $summaries = match ($role) {
            UserRole::SuperAdmin, UserRole::Admin => $this->facilityDirectory->findAllSummaries(),
            UserRole::Carrier => $actor->carrierId() !== null
                ? $this->facilityDirectory->findSummariesByCarrierId($actor->carrierId())
                : [],
            UserRole::RegionalLead => $this->findRegionalLeadSummaries($actor),
            default => [],
        };

        $items = [];
        foreach ($summaries as $summary) {
            $idString = $summary->id->toString();
            $items[] = new FacilitySwitcherItem(
                id: $idString,
                name: $summary->name,
                href: $this->resolveFacilitySwitcherHref($summary, $route),
                isCurrent: $activeFacility !== null && $activeFacility->id->equals($summary->id),
            );
        }

        return $items;
    }

    /**
     * @return list<FacilitySummary>
     */
    private function findRegionalLeadSummaries(AuthenticatedActorInterface $actor): array
    {
        $carrierId = $actor->carrierId();
        if ($carrierId === null || $this->regionalLeadScopeLookup === null) {
            return [];
        }

        $assignedIds = $this->regionalLeadScopeLookup->findAssignedFacilityIds($actor->getActorUserId());
        if ($assignedIds === []) {
            return [];
        }

        /** @var array<string, true> $assignedMap */
        $assignedMap = [];
        foreach ($assignedIds as $assignedId) {
            $assignedMap[$assignedId->toString()] = true;
        }

        return array_values(array_filter(
            $this->facilityDirectory->findSummariesByCarrierId($carrierId),
            static fn (FacilitySummary $summary): bool => isset($assignedMap[$summary->id->toString()]),
        ));
    }

    private function resolveFacilitySwitcherHref(FacilitySummary $summary, string $route): string
    {
        $id = $summary->id->toString();

        return match (true) {
            str_starts_with($route, 'app_schedule_releases') => $this->urlGenerator->generate('app_schedule_releases', ['facilityId' => $id]),
            str_starts_with($route, 'app_schedule_changes') => $this->urlGenerator->generate('app_schedule_changes', ['facilityId' => $id]),
            str_starts_with($route, 'app_schedule_') => $this->urlGenerator->generate('app_schedule_index', ['facilityId' => $id]),
            str_starts_with($route, 'app_automation_') => $this->urlGenerator->generate('app_automation_index', ['facilityId' => $id]),
            str_starts_with($route, 'app_reporting_areas') => $this->urlGenerator->generate('app_reporting_areas_default', ['facilityId' => $id]),
            str_starts_with($route, 'app_reporting_functions_facility') => $this->urlGenerator->generate('app_reporting_functions_facility', ['facilityId' => $id]),
            str_starts_with($route, 'app_calendar_') => $this->urlGenerator->generate('app_calendar_default', ['facilityId' => $id]),
            str_starts_with($route, 'app_reporting_') => $this->urlGenerator->generate('app_reporting_index', ['facilityId' => $id]),
            str_starts_with($route, 'app_staff_') => $this->urlGenerator->generate('app_staff_index', ['id' => $id]),
            str_starts_with($route, 'app_absence_requests_') => $this->urlGenerator->generate('app_absence_requests_hub', ['facilityId' => $id, 'tab' => 'approvals']),
            str_starts_with($route, 'app_time_tracking_') && $summary->timeTrackingEnabled => $this->urlGenerator->generate('app_time_tracking_overview', ['facilityId' => $id]),
            str_starts_with($route, 'app_overtime_credits_') => $this->urlGenerator->generate('app_overtime_credits_index', ['facilityId' => $id]),
            str_starts_with($route, 'app_facility_export_') => $this->urlGenerator->generate('app_facility_export_index', ['facilityId' => $id]),
            in_array($route, self::FACILITY_ID_FROM_ID_ROUTES, true)
                || str_starts_with($route, 'app_facility_schedule_codes_')
                || str_starts_with($route, 'app_facility_mail_settings_') => $this->urlGenerator->generate('app_facility_settings', ['id' => $id]),
            str_starts_with($route, 'app_identity_users_') => $this->urlGenerator->generate('app_identity_users_index', ['facility' => $id]),
            default => $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $id]),
        };
    }

    private function resolveActiveFacility(
        AuthenticatedActorInterface $actor,
        ?Request $request,
        string $route,
        ?string $queryFacility,
    ): ?FacilitySummary {
        $candidateId = $this->extractRouteAttributeString($request, 'facilityId');

        if ($candidateId === null && (str_starts_with($route, 'app_staff_') || in_array($route, self::FACILITY_ID_FROM_ID_ROUTES, true))) {
            $candidateId = $this->extractRouteAttributeString($request, 'id');
        }

        if ($candidateId === null && str_starts_with($route, 'app_identity_users_') && $queryFacility !== null) {
            $candidateId = $queryFacility;
        }

        if ($candidateId !== null) {
            $parsed = $this->tryParseFacilityId($candidateId);
            if ($parsed !== null) {
                $summary = $this->facilityDirectory->findSummaryById($parsed);
                if ($summary !== null) {
                    return $summary;
                }
            }
        }

        $actorFacilityId = $actor->getFacilityId();
        if ($actorFacilityId !== null) {
            return $this->facilityDirectory->findSummaryById($actorFacilityId);
        }

        return null;
    }

    private function resolveActiveCarrierId(
        AuthenticatedActorInterface $actor,
        ?Request $request,
        string $route,
    ): ?CarrierId {
        if ($actor->highestRole() === UserRole::Carrier || $actor->highestRole() === UserRole::RegionalLead) {
            return $actor->carrierId();
        }

        if (
            !str_starts_with($route, 'app_carrier_')
            && !str_starts_with($route, 'app_reporting_functions_carrier')
        ) {
            return null;
        }

        $candidate = $this->extractRouteAttributeString($request, 'carrierId')
            ?? $this->extractRouteAttributeString($request, 'id');

        if ($candidate === null) {
            return null;
        }

        try {
            return CarrierId::fromString($candidate);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function resolveTerminology(?FacilitySummary $activeFacility, ?CarrierId $activeCarrierId): OrganizationTerminology
    {
        if ($this->terminologyProvider === null) {
            return OrganizationTerminology::default();
        }

        if ($activeFacility !== null) {
            return $this->terminologyProvider->forFacilityId($activeFacility->id);
        }

        if ($activeCarrierId !== null) {
            return $this->terminologyProvider->forCarrierId($activeCarrierId);
        }

        return $this->terminologyProvider->resolveCurrent();
    }

    private function tryParseFacilityId(string $raw): ?FacilityId
    {
        try {
            return FacilityId::fromString($raw);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function extractRoute(?Request $request): string
    {
        if ($request === null) {
            return '';
        }

        $raw = $request->attributes->get('_route');

        return is_string($raw) ? $raw : '';
    }

    private function extractRouteAttributeString(?Request $request, string $name): ?string
    {
        if ($request === null) {
            return null;
        }

        $raw = $request->attributes->get($name);
        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function extractNonEmptyQueryString(?Request $request, string $name): ?string
    {
        if ($request === null) {
            return null;
        }

        $raw = $request->query->get($name);
        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}
