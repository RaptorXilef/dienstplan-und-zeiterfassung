<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\OrganizationTerminology;
use App\Contracts\Facility\TerminologyContextProviderInterface;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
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
use App\SharedKernel\Domain\IsoWeek;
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
        private ?StaffHomeFacilityLookupInterface $staffHomeFacilityLookup = null,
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
        $queryView = $this->extractNonEmptyQueryString($request, 'view');
        $routeStaffId = $this->extractRouteAttributeString($request, 'staffId')
            ?? $this->extractNonEmptyQueryString($request, 'staffId')
            ?? $this->extractNonEmptyQueryString($request, 'staff');
        $routeYear = $this->extractRouteAttributeInt($request, 'year')
            ?? $this->extractQueryInt($request, 'year');
        $routeMonth = $this->extractRouteAttributeInt($request, 'month')
            ?? $this->extractQueryInt($request, 'month');

        $role = $actor->highestRole();
        $linkedStaffId = $actor->getLinkedStaffId();
        $activeFacility = $this->resolveActiveFacility($actor, $request, $route, $queryFacility);
        $personalHomeContext = $this->resolvePersonalHomeFacility($actor, $activeFacility);
        $personalFacility = $personalHomeContext['facility'] ?? null;
        $isLinkedStaffScheduledInRoster = $personalHomeContext['isScheduledInRoster'] ?? true;
        $activeCarrierId = $this->resolveActiveCarrierId($actor, $request, $route);
        $terms = $this->resolveTerminology($activeFacility, $activeCarrierId);

        $isPersonalFacilityDifferentFromActive = $personalFacility !== null
            && ($activeFacility === null || !$personalFacility->id->equals($activeFacility->id));
        $sameFacility = $personalFacility !== null
            && $activeFacility !== null
            && $personalFacility->id->equals($activeFacility->id);
        $isOnPersonalFacility = $sameFacility;

        $isCarrierContextSubroute = $activeCarrierId !== null && (
            str_starts_with($route, 'app_carrier_dashboard')
            || str_starts_with($route, 'app_carrier_mail_settings')
            || str_starts_with($route, 'app_carrier_schedule_codes')
            || str_starts_with($route, 'app_carrier_export_password')
            || str_starts_with($route, 'app_carrier_terminology')
            || str_starts_with($route, 'app_carrier_branding')
            || str_starts_with($route, 'app_carrier_logo')
            || str_starts_with($route, 'app_carrier_ees_settings')
            || str_starts_with($route, 'app_reporting_functions_carrier')
        );

        $canManageCarriers = $this->authorizationChecker->isGranted(Permission::CarrierManage->value);
        $canManageSuperAdmins = $this->authorizationChecker->isGranted(Permission::SystemManageSuperAdmins->value);
        $hasTopLevelAccountsItem = (
            $role->isGlobal() && ($canManageCarriers || $canManageSuperAdmins)
        ) || (
            in_array($role, [UserRole::Carrier, UserRole::RegionalLead], true)
            && (
                $actor->hasEffectivePermission(Permission::AccountManageLeitung)
                || $actor->hasEffectivePermission(Permission::AccountManageFacilityUsers)
            )
        );

        // Precompute active-facility operational permissions once (only for non-employee operational blocks)
        $activeSubject = $activeFacility !== null ? FacilityAccessSubject::fromSummary($activeFacility) : null;
        $canViewActiveFacility = $activeSubject !== null
            && $this->authorizationChecker->isGranted(Permission::FacilityView->value, $activeSubject);
        $canViewActiveSensitive = $activeSubject !== null
            && $this->authorizationChecker->isGranted(Permission::ScheduleViewSensitive->value, $activeSubject);
        $canEditActiveSchedule = $activeSubject !== null && (
            $this->authorizationChecker->isGranted(Permission::ScheduleEdit->value, $activeSubject)
            || ($canViewActiveFacility && $actor->hasEffectivePermission(Permission::ScheduleEdit))
        );
        $canManageActiveAbsence = $activeSubject !== null
            && $this->authorizationChecker->isGranted(Permission::AbsenceRequestManage->value, $activeSubject);
        $canApproveActiveLeadRequests = $activeFacility !== null
            && ($this->leadApprovalPolicy?->canActorApproveFacilityLeadRequest($actor, $activeFacility->id) ?? false);

        // Precompute personal home-facility permissions (reuses active-facility checks on same facility)
        $canViewHomeFacility = false;
        $canClockOwn = false;
        $canSubmitOwnAbsence = false;
        $canSubmitOwnDayEvent = false;
        $canViewOwnRecords = false;

        if ($personalFacility !== null && $linkedStaffId !== null) {
            $homeSubject = $sameFacility
                ? $activeSubject
                : FacilityAccessSubject::fromSummary($personalFacility);

            $canViewHomeFacility = $sameFacility
                ? $canViewActiveFacility
                : $this->authorizationChecker->isGranted(Permission::FacilityView->value, $homeSubject);
            $canClockOwn = $this->authorizationChecker->isGranted(Permission::TimeTrackingClockOwn->value, $homeSubject);
            $canSubmitOwnAbsence = $this->authorizationChecker->isGranted(Permission::AbsenceRequestSubmitOwn->value, $homeSubject);
            $canSubmitOwnDayEvent = $this->authorizationChecker->isGranted(Permission::DayEventSubmitOwn->value, $homeSubject);

            $ownSubject = FacilityAccessSubject::fromSummary($personalFacility, staffId: $linkedStaffId);
            $canViewOwnRecords = $this->authorizationChecker->isGranted(Permission::EmployeeViewOwnRecords->value, $ownSubject);

            if (!$canViewHomeFacility && ($canClockOwn || $canSubmitOwnAbsence || $canSubmitOwnDayEvent || $canViewOwnRecords)) {
                $canViewHomeFacility = true;
            }
        }

        // Cross-block deduplication & active-state disambiguation flags (D1-D4)
        $hasBlock3DashboardOnSameFacility = $sameFacility
            && $role !== UserRole::Mitarbeiter
            && $canViewActiveFacility;
        $hasAbsenceApprovalsOnSameFacility = $sameFacility
            && $role !== UserRole::Mitarbeiter
            && ($canManageActiveAbsence || $canApproveActiveLeadRequests);
        $hasPlanningScheduleMatrixOnSameFacility = $sameFacility
            && $role !== UserRole::Mitarbeiter
            && $canViewActiveFacility
            && ($canEditActiveSchedule || $canViewActiveSensitive);

        $hasOwnTimeTrackingOnSameFacility = $sameFacility
            && $personalFacility->timeTrackingEnabled
            && $canClockOwn;
        $hasMyChangesOnSameFacility = $sameFacility && $canViewHomeFacility;
        $hasOwnCalendarOnSameFacility = $sameFacility && $canViewHomeFacility;

        $linkedStaffIdString = $linkedStaffId?->toString();

        $isPersonalScheduleActiveInSelfService = $isOnPersonalFacility
            && $canViewHomeFacility
            && (
                $role === UserRole::Mitarbeiter
                    ? in_array($route, ['app_schedule_index', 'app_schedule_week'], true)
                    : (
                        ($route === 'app_schedule_week' && $queryView === 'personal')
                        || (!$hasPlanningScheduleMatrixOnSameFacility && in_array($route, ['app_schedule_index', 'app_schedule_week'], true))
                    )
            );

        $isOwnAbsenceActiveInSelfService = $isOnPersonalFacility
            && $canSubmitOwnAbsence
            && str_starts_with($route, 'app_absence_requests_')
            && (!$hasAbsenceApprovalsOnSameFacility || $queryTab === 'requests');

        $isOwnCalendarActiveInSelfService = $isOnPersonalFacility
            && $canViewHomeFacility
            && (
                $route === 'app_calendar_default'
                || (
                    str_starts_with($route, 'app_calendar_')
                    && ($routeStaffId === null || $routeStaffId === $linkedStaffIdString)
                )
            );

        $isOwnTimesheetActiveInSelfService = $isOnPersonalFacility
            && $canViewOwnRecords
            && (
                ($route === 'app_reporting_timesheet_default' && ($routeStaffId === null || $routeStaffId === $linkedStaffIdString))
                || (
                    str_starts_with($route, 'app_reporting_timesheet')
                    && !str_starts_with($route, 'app_reporting_timesheet_bulk')
                    && ($routeStaffId === $linkedStaffIdString || ($role === UserRole::Mitarbeiter && $routeStaffId === null))
                )
            );

        $groups = [];

        // Block 1: Mein Bereich (Top-Down "Ich -> System")
        if ($personalFacility !== null && $linkedStaffIdString !== null) {
            $selfServiceGroup = $this->buildSelfServiceGroup(
                role: $role,
                personalFacility: $personalFacility,
                linkedStaffIdString: $linkedStaffIdString,
                route: $route,
                routeYear: $routeYear,
                routeMonth: $routeMonth,
                isOnPersonalFacility: $isOnPersonalFacility,
                isPersonalFacilityDifferentFromActive: $isPersonalFacilityDifferentFromActive,
                canViewHomeFacility: $canViewHomeFacility,
                canClockOwn: $canClockOwn,
                canSubmitOwnAbsence: $canSubmitOwnAbsence,
                canSubmitOwnDayEvent: $canSubmitOwnDayEvent,
                canViewOwnRecords: $canViewOwnRecords,
                hasBlock3DashboardOnSameFacility: $hasBlock3DashboardOnSameFacility,
                isPersonalScheduleActive: $isPersonalScheduleActiveInSelfService,
                isOwnAbsenceActive: $isOwnAbsenceActiveInSelfService,
                isOwnCalendarActive: $isOwnCalendarActiveInSelfService,
                isOwnTimesheetActive: $isOwnTimesheetActiveInSelfService,
                isScheduledInRoster: $isLinkedStaffScheduledInRoster,
            );
            if ($selfServiceGroup !== null) {
                $groups[] = $selfServiceGroup;
            }
        } elseif ($role === UserRole::Mitarbeiter && $activeFacility !== null) {
            $unlinkedEmployeeGroup = $this->buildUnlinkedEmployeeSelfServiceGroup(
                facility: $activeFacility,
                route: $route,
                canViewFacility: $canViewActiveFacility,
            );
            if ($unlinkedEmployeeGroup !== null) {
                $groups[] = $unlinkedEmployeeGroup;
            }
        }

        // Block 2 & Block 3: Facility Operational Blocks (non-Mitarbeiter only)
        if ($activeFacility !== null && $role !== UserRole::Mitarbeiter) {
            $planningGroup = $this->buildPlanningGroup(
                facility: $activeFacility,
                subject: $activeSubject,
                route: $route,
                canViewFacility: $canViewActiveFacility,
                canEditSchedule: $canEditActiveSchedule,
                canViewSensitive: $canViewActiveSensitive,
                canManageAbsence: $canManageActiveAbsence,
                canApproveLeadRequests: $canApproveActiveLeadRequests,
                hasMyChangesOnSameFacility: $hasMyChangesOnSameFacility,
                isPersonalScheduleActiveInSelfService: $isPersonalScheduleActiveInSelfService,
                isOwnAbsenceActiveInSelfService: $isOwnAbsenceActiveInSelfService,
            );
            if ($planningGroup !== null) {
                $groups[] = $planningGroup;
            }

            $managementGroup = $this->buildFacilityManagementGroup(
                actor: $actor,
                role: $role,
                facility: $activeFacility,
                subject: $activeSubject,
                route: $route,
                queryFacility: $queryFacility,
                canViewFacility: $canViewActiveFacility,
                canViewSensitive: $canViewActiveSensitive,
                hasTopLevelAccountsItem: $hasTopLevelAccountsItem,
                hasOwnTimeTrackingOnSameFacility: $hasOwnTimeTrackingOnSameFacility,
                hasOwnCalendarOnSameFacility: $hasOwnCalendarOnSameFacility,
                isOwnCalendarActiveInSelfService: $isOwnCalendarActiveInSelfService,
                isOwnTimesheetActiveInSelfService: $isOwnTimesheetActiveInSelfService,
                terms: $terms,
            );
            if ($managementGroup !== null) {
                $groups[] = $managementGroup;
            }
        }

        // Block 4: Region
        $regionalGroup = $this->buildRegionalLeadGroup($actor, $role, $route, $queryFacility, $terms);
        if ($regionalGroup !== null) {
            $groups[] = $regionalGroup;
        }

        // Block 5: Organisation / Traeger
        $carrierGroup = $this->buildCarrierGroup(
            actor: $actor,
            role: $role,
            activeFacility: $activeFacility,
            activeCarrierId: $activeCarrierId,
            route: $route,
            queryFacility: $queryFacility,
            isCarrierContextSubroute: $isCarrierContextSubroute,
            terms: $terms,
        );
        if ($carrierGroup !== null) {
            $groups[] = $carrierGroup;
        }

        // Block 6: Verwaltung & System
        $systemGroup = $this->buildSystemGroup(
            role: $role,
            activeFacility: $activeFacility,
            route: $route,
            queryFacility: $queryFacility,
        );
        if ($systemGroup !== null) {
            $groups[] = $systemGroup;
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

            foreach ($group->moreItems as $moreItem) {
                if ($moreItem->isActive) {
                    $activeSectionTitle = $moreItem->label;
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
            personalFacilityId: $personalFacility?->id->toString(),
            personalFacilityName: $personalFacility?->name,
            isPersonalFacilityDifferentFromActive: $isPersonalFacilityDifferentFromActive,
        );
    }

    /**
     * @return array{facility: FacilitySummary, isScheduledInRoster: bool}|null
     */
    private function resolvePersonalHomeFacility(
        AuthenticatedActorInterface $actor,
        ?FacilitySummary $activeFacility,
    ): ?array {
        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            return null;
        }

        $isScheduledInRoster = true;
        $homeFacilityId = null;
        if ($this->staffHomeFacilityLookup !== null) {
            $homeInfo = $this->staffHomeFacilityLookup->findByStaffId($linkedStaffId);
            if ($homeInfo !== null) {
                $homeFacilityId = $homeInfo->facilityId;
                $isScheduledInRoster = $homeInfo->isScheduledInRoster;
            }
        }

        $homeFacilityId ??= $actor->getFacilityId();
        if ($homeFacilityId === null) {
            return null;
        }

        // Fast path: reuse already-loaded activeFacility summary (+0 SQL queries)
        if ($activeFacility !== null && $activeFacility->id->equals($homeFacilityId)) {
            return [
                'facility' => $activeFacility,
                'isScheduledInRoster' => $isScheduledInRoster,
            ];
        }

        $summary = $this->facilityDirectory->findSummaryById($homeFacilityId);
        if ($summary === null) {
            return null;
        }

        return [
            'facility' => $summary,
            'isScheduledInRoster' => $isScheduledInRoster,
        ];
    }

    private function buildSelfServiceGroup(
        UserRole $role,
        FacilitySummary $personalFacility,
        string $linkedStaffIdString,
        string $route,
        ?int $routeYear,
        ?int $routeMonth,
        bool $isOnPersonalFacility,
        bool $isPersonalFacilityDifferentFromActive,
        bool $canViewHomeFacility,
        bool $canClockOwn,
        bool $canSubmitOwnAbsence,
        bool $canSubmitOwnDayEvent,
        bool $canViewOwnRecords,
        bool $hasBlock3DashboardOnSameFacility,
        bool $isPersonalScheduleActive,
        bool $isOwnAbsenceActive,
        bool $isOwnCalendarActive,
        bool $isOwnTimesheetActive,
        bool $isScheduledInRoster = true,
    ): ?NavGroup {
        $homeId = $personalFacility->id->toString();
        $today = $this->clock->today();
        $currentIsoWeek = IsoWeek::fromDate($today);
        $currentYear = (int) $today->format('Y');
        $currentMonth = (int) $today->format('n');
        $previousMonthDate = $today->modify('first day of previous month');
        $prevYear = (int) $previousMonthDate->format('Y');
        $prevMonth = (int) $previousMonthDate->format('n');

        $items = [];

        // L2 #1: Ein- & Ausstempeln
        if ($personalFacility->timeTrackingEnabled && $canClockOwn) {
            $items[] = new NavItem(
                key: 'my_time_tracking',
                label: 'Ein- & Ausstempeln',
                href: $this->urlGenerator->generate('app_time_tracking_dashboard', ['facilityId' => $homeId]),
                icon: 'clock',
                isActive: $isOnPersonalFacility && (
                    $route === 'app_time_tracking_dashboard'
                    || (
                        str_starts_with($route, 'app_time_tracking_')
                        && $route !== 'app_time_tracking_overview'
                        && !str_starts_with($route, 'app_time_tracking_record_')
                    )
                ),
            );
        }

        // L2 #2: Mein Dienstplan
        if ($canViewHomeFacility && $isScheduledInRoster) {
            $myScheduleHref = $role === UserRole::Mitarbeiter
                ? $this->urlGenerator->generate('app_schedule_index', ['facilityId' => $homeId])
                : $this->urlGenerator->generate('app_schedule_week', [
                    'facilityId' => $homeId,
                    'year' => $currentIsoWeek->year,
                    'week' => $currentIsoWeek->week,
                    'view' => 'personal',
                    'staff' => $linkedStaffIdString,
                ]);

            $items[] = new NavItem(
                key: 'my_schedule',
                label: 'Mein Dienstplan',
                href: $myScheduleHref,
                icon: 'calendar',
                isActive: $isPersonalScheduleActive,
            );
        }

        // L2 #3: Meine Zeiterfassung (Monat) + L3 child Archiv & unterschriebene Boegen
        if ($canViewOwnRecords) {
            $isArchiveActive = $isOwnTimesheetActive
                && $route === 'app_reporting_timesheet'
                && $routeYear !== null
                && $routeMonth !== null
                && ($routeYear !== $currentYear || $routeMonth !== $currentMonth);

            $archiveChild = new NavItem(
                key: 'my_reporting_archive',
                label: 'Archiv & unterschriebene Boegen',
                href: $this->urlGenerator->generate('app_reporting_timesheet', [
                    'facilityId' => $homeId,
                    'staffId' => $linkedStaffIdString,
                    'year' => $prevYear,
                    'month' => $prevMonth,
                ]),
                icon: 'file-text',
                isActive: $isArchiveActive,
            );

            $reportingParent = new NavItem(
                key: 'my_reporting',
                label: 'Meine Zeiterfassung (Monat)',
                href: $this->urlGenerator->generate('app_reporting_timesheet_default', [
                    'facilityId' => $homeId,
                    'staff' => $linkedStaffIdString,
                ]),
                icon: 'file-text',
                isActive: $isOwnTimesheetActive
                    || ($isOnPersonalFacility && $role === UserRole::Mitarbeiter && $route === 'app_reporting_index'),
            );

            $items[] = $this->withChildren($reportingParent, [$archiveChild], 'my_reporting');
        }

        // L2 #4: Urlaub, Krank & freie Tage
        if ($canSubmitOwnAbsence) {
            $items[] = new NavItem(
                key: 'my_requests',
                label: 'Urlaub, Krank & freie Tage',
                href: $this->urlGenerator->generate('app_absence_requests_hub', [
                    'facilityId' => $homeId,
                    'tab' => 'requests',
                ]),
                icon: 'calendar-check',
                isActive: $isOwnAbsenceActive,
            );
        }

        // L2 #5: Diensttausch & Zeitkorrektur
        if ($canViewHomeFacility) {
            $items[] = new NavItem(
                key: 'my_changes',
                label: 'Diensttausch & Zeitkorrektur',
                href: $this->urlGenerator->generate('app_schedule_changes', ['facilityId' => $homeId]),
                icon: 'repeat',
                isActive: $isOnPersonalFacility && str_starts_with($route, 'app_schedule_changes'),
            );
        }

        // L3 Weiteres (flat only, no children)
        $moreItems = [];

        if ($canViewHomeFacility && !$hasBlock3DashboardOnSameFacility) {
            $moreItems[] = new NavItem(
                key: 'my_day',
                label: 'Mein Tag (Uebersicht)',
                href: $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $homeId]),
                icon: 'layout-dashboard',
                isActive: $isOnPersonalFacility && $route === 'app_facility_dashboard',
            );
        }

        if ($canSubmitOwnDayEvent) {
            $moreItems[] = new NavItem(
                key: 'my_events',
                label: 'Meine Termine',
                href: $this->urlGenerator->generate('app_schedule_my_events', ['facilityId' => $homeId]),
                icon: 'sparkles',
                isActive: $isOnPersonalFacility && str_starts_with($route, 'app_schedule_my_events'),
            );
        }

        if ($canViewHomeFacility) {
            $moreItems[] = new NavItem(
                key: 'my_calendar',
                label: 'Mein Kalender',
                href: $this->urlGenerator->generate('app_calendar_default', ['facilityId' => $homeId]),
                icon: 'calendar',
                isActive: $isOwnCalendarActive,
            );
        }

        if ($role === UserRole::Mitarbeiter && $canViewHomeFacility && $isScheduledInRoster) {
            $moreItems[] = new NavItem(
                key: 'my_period_schedule',
                label: 'Mein Zeitraumplan',
                href: $this->urlGenerator->generate('app_reporting_employee_schedule', [
                    'facilityId' => $homeId,
                    'staffId' => $linkedStaffIdString,
                    'preset' => 'month',
                ]),
                icon: 'calendar',
                isActive: $isOnPersonalFacility && str_starts_with($route, 'app_reporting_employee_schedule'),
            );

            if ($personalFacility->employeesCanViewTeamSchedule) {
                $moreItems[] = new NavItem(
                    key: 'my_area_schedule',
                    label: 'Bereichsplan',
                    href: $this->urlGenerator->generate('app_reporting_areas_default', ['facilityId' => $homeId]),
                    icon: 'grid',
                    isActive: $isOnPersonalFacility && str_starts_with($route, 'app_reporting_areas'),
                );
            }
        }

        return $this->finalizeGroup(
            key: 'self_service',
            label: 'Mein Bereich',
            section: 'self_service',
            icon: 'user',
            items: $items,
            defaultExpanded: true,
            moreItems: $moreItems,
            contextHint: $isPersonalFacilityDifferentFromActive ? 'Stamm: '.$personalFacility->name : null,
        );
    }

    private function buildUnlinkedEmployeeSelfServiceGroup(
        FacilitySummary $facility,
        string $route,
        bool $canViewFacility,
    ): ?NavGroup {
        if (!$canViewFacility) {
            return null;
        }

        $facilityId = $facility->id->toString();
        $items = [
            new NavItem(
                key: 'my_day',
                label: 'Mein Tag (Uebersicht)',
                href: $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $facilityId]),
                icon: 'layout-dashboard',
                isActive: $route === 'app_facility_dashboard',
            ),
            new NavItem(
                key: 'my_schedule',
                label: 'Mein Dienstplan',
                href: $this->urlGenerator->generate('app_schedule_index', ['facilityId' => $facilityId]),
                icon: 'calendar',
                isActive: in_array($route, ['app_schedule_index', 'app_schedule_week'], true),
            ),
        ];

        if ($facility->employeesCanViewTeamSchedule) {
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

    private function buildPlanningGroup(
        FacilitySummary $facility,
        FacilityAccessSubject $subject,
        string $route,
        bool $canViewFacility,
        bool $canEditSchedule,
        bool $canViewSensitive,
        bool $canManageAbsence,
        bool $canApproveLeadRequests,
        bool $hasMyChangesOnSameFacility,
        bool $isPersonalScheduleActiveInSelfService,
        bool $isOwnAbsenceActiveInSelfService,
    ): ?NavGroup {
        $canViewStaff = $this->authorizationChecker->isGranted(Permission::StaffViewPlanningData->value, $subject)
            || $this->authorizationChecker->isGranted(Permission::StaffViewSensitiveData->value, $subject);

        if (!$canEditSchedule && !$canViewSensitive && !$canManageAbsence && !$canApproveLeadRequests && !$canViewStaff) {
            return null;
        }

        $facilityId = $facility->id->toString();
        $items = [];

        // L2 #1: Dienstplan-Freigabe-Uebersicht (+ L3 child Dienstplan erstellen / verwalten)
        $isScheduleMatrixActive = in_array($route, ['app_schedule_index', 'app_schedule_week'], true)
            && !$isPersonalScheduleActiveInSelfService;

        if ($canViewFacility && $canEditSchedule) {
            $matrixChild = new NavItem(
                key: 'schedule_matrix',
                label: 'Dienstplan erstellen / verwalten',
                href: $this->urlGenerator->generate('app_schedule_index', ['facilityId' => $facilityId]),
                icon: 'calendar',
                isActive: $isScheduleMatrixActive,
            );

            $releasesParent = new NavItem(
                key: 'schedule_releases',
                label: 'Dienstplan-Freigabe-Uebersicht',
                href: $this->urlGenerator->generate('app_schedule_releases', ['facilityId' => $facilityId]),
                icon: 'check-square',
                isActive: str_starts_with($route, 'app_schedule_releases'),
            );

            $items[] = $this->withChildren($releasesParent, [$matrixChild], 'schedule_releases');
        } elseif ($canViewFacility && $canViewSensitive) {
            $items[] = new NavItem(
                key: 'schedule_matrix',
                label: 'Dienstplan erstellen / verwalten',
                href: $this->urlGenerator->generate('app_schedule_index', ['facilityId' => $facilityId]),
                icon: 'calendar',
                isActive: $isScheduleMatrixActive,
            );
        }

        // L2 #2: Team-Antraege & Genehmigungen
        if ($canManageAbsence || $canApproveLeadRequests) {
            $items[] = new NavItem(
                key: 'absence_approvals',
                label: 'Team-Antraege & Genehmigungen',
                href: $this->urlGenerator->generate('app_absence_requests_hub', [
                    'facilityId' => $facilityId,
                    'tab' => 'approvals',
                ]),
                icon: 'calendar-check',
                isActive: str_starts_with($route, 'app_absence_requests_') && !$isOwnAbsenceActiveInSelfService,
            );
        }

        // L2 #3: Regel-Studio & Automatisierung
        if ($canEditSchedule || $canViewSensitive) {
            $hasAutoScheduleItem = $canViewFacility && $canEditSchedule;
            $items[] = new NavItem(
                key: 'automation',
                label: 'Regel-Studio & Automatisierung',
                href: $this->urlGenerator->generate('app_automation_index', ['facilityId' => $facilityId]),
                icon: 'sliders',
                isActive: str_starts_with($route, 'app_automation_')
                    && (!$hasAutoScheduleItem || !str_starts_with($route, 'app_automation_auto_schedule')),
            );
        }

        // L2 #4: Mitarbeitende
        if ($canViewStaff) {
            $items[] = new NavItem(
                key: 'staff',
                label: 'Mitarbeitende',
                href: $this->urlGenerator->generate('app_staff_index', ['id' => $facilityId]),
                icon: 'users',
                isActive: str_starts_with($route, 'app_staff_'),
            );
        }

        // L3 Weiteres (flat only, no children)
        $moreItems = [];

        if ($canViewFacility && $canEditSchedule) {
            $moreItems[] = new NavItem(
                key: 'automation_auto_schedule',
                label: 'Auto-Planer',
                href: $this->urlGenerator->generate('app_automation_auto_schedule', ['facilityId' => $facilityId]),
                icon: 'sparkles',
                isActive: str_starts_with($route, 'app_automation_auto_schedule'),
            );
        }

        if ($canViewFacility) {
            $moreItems[] = new NavItem(
                key: 'reporting_areas',
                label: 'Bereichsplan',
                href: $this->urlGenerator->generate('app_reporting_areas_default', ['facilityId' => $facilityId]),
                icon: 'grid',
                isActive: str_starts_with($route, 'app_reporting_areas'),
            );
        }

        if ($this->authorizationChecker->isGranted(Permission::OvertimeCreditManage->value, $subject)) {
            $moreItems[] = new NavItem(
                key: 'overtime_credits',
                label: 'Mehrzeit-Gutschriften',
                href: $this->urlGenerator->generate('app_overtime_credits_index', ['facilityId' => $facilityId]),
                icon: 'plus-circle',
                isActive: str_starts_with($route, 'app_overtime_credits_'),
            );
        }

        if ($facility->timeTrackingEnabled && $canViewFacility) {
            $moreItems[] = new NavItem(
                key: 'kiosk_open',
                label: 'Stempeluhr-Kiosk oeffnen',
                href: $this->urlGenerator->generate('app_kiosk_login', ['facilityId' => $facilityId]),
                icon: 'monitor',
                isActive: false,
            );
        }

        if (
            $canViewFacility
            && ($canEditSchedule || $canViewSensitive || $canApproveLeadRequests)
            && !$hasMyChangesOnSameFacility
        ) {
            $moreItems[] = new NavItem(
                key: 'schedule_changes_team',
                label: 'Diensttausch & Zeitkorrektur',
                href: $this->urlGenerator->generate('app_schedule_changes', ['facilityId' => $facilityId]),
                icon: 'repeat',
                isActive: str_starts_with($route, 'app_schedule_changes'),
            );
        }

        return $this->finalizeGroup(
            key: 'planning',
            label: 'Planung & Team',
            section: 'planning',
            icon: 'calendar',
            items: $items,
            defaultExpanded: true,
            moreItems: $moreItems,
        );
    }

    private function buildFacilityManagementGroup(
        AuthenticatedActorInterface $actor,
        UserRole $role,
        FacilitySummary $facility,
        FacilityAccessSubject $subject,
        string $route,
        ?string $queryFacility,
        bool $canViewFacility,
        bool $canViewSensitive,
        bool $hasTopLevelAccountsItem,
        bool $hasOwnTimeTrackingOnSameFacility,
        bool $hasOwnCalendarOnSameFacility,
        bool $isOwnCalendarActiveInSelfService,
        bool $isOwnTimesheetActiveInSelfService,
        OrganizationTerminology $terms,
    ): ?NavGroup {
        $facilityId = $facility->id->toString();
        $canViewAllTimeTracking = $this->authorizationChecker->isGranted(Permission::TimeTrackingViewAll->value, $subject);
        $canEditTimeTrackingRetroactive = $this->authorizationChecker->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject)
            || ($canViewFacility && $actor->hasEffectivePermission(Permission::TimeTrackingEditRetroactive));
        $canManageSettings = $this->authorizationChecker->isGranted(Permission::FacilityManageSettings->value, $subject);
        $canConfigureLeadApproval = $this->leadApprovalPolicy?->canConfigureFacilityLeadApproval($actor, $facility->id) ?? false;
        $canManageMailSettings = $this->authorizationChecker->isGranted(Permission::FacilityManageMailSettings->value, $subject);
        $canExportData = $this->authorizationChecker->isGranted(Permission::FacilityExportData->value, $subject);
        $canManageFacilityAccounts = $this->authorizationChecker->isGranted(Permission::AccountManageFacilityUsers->value, $subject)
            || $this->authorizationChecker->isGranted(Permission::AccountManageLeitung->value, $subject);

        $items = [];

        // L2 #1: Leitungs-Uebersicht / Planungs-Uebersicht
        if ($canViewFacility) {
            $items[] = new NavItem(
                key: 'facility_dashboard',
                label: $role === UserRole::Planer ? 'Planungs-Uebersicht' : 'Leitungs-Uebersicht',
                href: $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $facilityId]),
                icon: 'layout-dashboard',
                isActive: $route === 'app_facility_dashboard',
            );
        }

        // L2 #2: Team-Stempelzeiten
        if (
            $facility->timeTrackingEnabled
            && $canViewAllTimeTracking
            && ($role !== UserRole::Planer || $canEditTimeTrackingRetroactive)
        ) {
            $isTeamTimeActive = $route === 'app_time_tracking_overview'
                || str_starts_with($route, 'app_time_tracking_record_')
                || (!$hasOwnTimeTrackingOnSameFacility && str_starts_with($route, 'app_time_tracking_'));

            $items[] = new NavItem(
                key: 'team_time_tracking',
                label: 'Team-Stempelzeiten',
                href: $this->urlGenerator->generate('app_time_tracking_overview', ['facilityId' => $facilityId]),
                icon: 'clock',
                isActive: $isTeamTimeActive,
            );
        }

        // L2 #3: Berichte & Auswertungen (+ Level 3 direct children)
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

            if ($this->authorizationChecker->isGranted(Permission::ReportViewAnnual->value, $subject)) {
                $reportingChildren[] = new NavItem(
                    key: 'reporting_annual',
                    label: 'Jahresuebersicht',
                    href: $this->urlGenerator->generate('app_reporting_annual_default', ['facilityId' => $facilityId]),
                    icon: 'bar-chart',
                    isActive: str_starts_with($route, 'app_reporting_annual'),
                );
            }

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

            if (($canViewSensitive || $role === UserRole::Planer) && !$hasOwnCalendarOnSameFacility) {
                $reportingChildren[] = new NavItem(
                    key: 'reporting_calendar',
                    label: 'Mitarbeiter-Kalender',
                    href: $this->urlGenerator->generate('app_calendar_default', ['facilityId' => $facilityId]),
                    icon: 'calendar',
                    isActive: str_starts_with($route, 'app_calendar_') && !$isOwnCalendarActiveInSelfService,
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
                label: $role === UserRole::Planer ? 'Team-Berichte' : 'Berichte & Auswertungen',
                href: $this->urlGenerator->generate('app_reporting_index', ['facilityId' => $facilityId]),
                icon: 'bar-chart',
                isActive: (
                    str_starts_with($route, 'app_reporting_')
                    && !str_starts_with($route, 'app_reporting_areas')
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

        // L2 #4: Einrichtungs-Einstellungen
        if ($canManageSettings) {
            $isSettingsActive = in_array($route, [
                'app_facility_settings',
                'app_facility_settings_update',
                'app_facility_export_password_update',
                'app_facility_logo_upload',
                'app_facility_logo_delete',
            ], true)
                || str_starts_with($route, 'app_facility_area_')
                || str_starts_with($route, 'app_facility_custom_')
                || (!$canConfigureLeadApproval && str_starts_with($route, 'app_facility_lead_approval_settings'));

            $items[] = new NavItem(
                key: 'facility_settings',
                label: $terms->isDefault() ? 'Einrichtungs-Einstellungen' : $terms->unitSingular.'-Einstellungen',
                href: $this->urlGenerator->generate('app_facility_settings', ['id' => $facilityId]),
                icon: 'settings',
                isActive: $isSettingsActive,
            );
        }

        // L3 Weiteres (flat only, no children)
        $moreItems = [];

        if ($canManageSettings) {
            $moreItems[] = new NavItem(
                key: 'facility_schedule_codes',
                label: 'Code-Vorlagen',
                href: $this->urlGenerator->generate('app_facility_schedule_codes_index', ['facilityId' => $facilityId]),
                icon: 'tag',
                isActive: str_starts_with($route, 'app_facility_schedule_codes_'),
            );
        }

        if ($canConfigureLeadApproval) {
            $moreItems[] = new NavItem(
                key: 'facility_lead_approval',
                label: 'Freigabekette',
                href: $this->urlGenerator->generate('app_facility_lead_approval_settings', ['id' => $facilityId]),
                icon: 'shield',
                isActive: str_starts_with($route, 'app_facility_lead_approval_settings'),
            );
        }

        if ($canManageFacilityAccounts) {
            $moreItems[] = new NavItem(
                key: 'facility_accounts',
                label: $terms->isDefault() ? 'Einrichtungs-Konten' : $terms->unitSingular.'-Konten',
                href: $this->urlGenerator->generate('app_identity_users_index', ['facility' => $facilityId]),
                icon: 'user-cog',
                isActive: str_starts_with($route, 'app_identity_users_')
                    && ($queryFacility === $facilityId || !$hasTopLevelAccountsItem),
            );
        }

        if ($canManageMailSettings) {
            $moreItems[] = new NavItem(
                key: 'facility_mail_settings',
                label: 'E-Mail-Ausgang',
                href: $this->urlGenerator->generate('app_facility_mail_settings_index', ['facilityId' => $facilityId]),
                icon: 'mail',
                isActive: str_starts_with($route, 'app_facility_mail_settings_'),
            );
        }

        if ($canExportData) {
            $moreItems[] = new NavItem(
                key: 'facility_export',
                label: 'Datenexport',
                href: $this->urlGenerator->generate('app_facility_export_index', ['facilityId' => $facilityId]),
                icon: 'download',
                isActive: str_starts_with($route, 'app_facility_export_'),
            );
        }

        return $this->finalizeGroup(
            key: 'facility_management',
            label: $terms->isDefault() ? 'Leitung & Einrichtung' : 'Leitung & '.$terms->unitSingular,
            section: 'management',
            icon: 'briefcase',
            items: $items,
            defaultExpanded: true,
            moreItems: $moreItems,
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
                key: 'regional_dashboard',
                label: 'Regional-Uebersicht',
                href: $this->urlGenerator->generate('app_regional_dashboard'),
                icon: 'layout-dashboard',
                isActive: $route === 'app_regional_dashboard',
            ),
            new NavItem(
                key: 'regional_facilities',
                label: 'Meine '.$terms->unitPlural,
                href: $this->urlGenerator->generate('app_facility_index'),
                icon: 'home',
                isActive: in_array($route, ['app_facility_index', 'app_facility_create'], true),
            ),
        ];

        if ($actor->hasEffectivePermission(Permission::StaffViewPlanningData)) {
            $items[] = new NavItem(
                key: 'regional_functions',
                label: 'Regionale Funktionsuebersicht',
                href: $this->urlGenerator->generate('app_reporting_functions_regional'),
                icon: 'users',
                isActive: str_starts_with($route, 'app_reporting_functions_regional'),
            );
        }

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

        return $this->finalizeGroup(
            key: 'regional',
            label: $terms->isDefault() ? 'Region' : $terms->regionSingular,
            section: 'region',
            icon: 'building',
            items: $items,
            defaultExpanded: true,
        );
    }

    private function buildCarrierGroup(
        AuthenticatedActorInterface $actor,
        UserRole $role,
        ?FacilitySummary $activeFacility,
        ?CarrierId $activeCarrierId,
        string $route,
        ?string $queryFacility,
        bool $isCarrierContextSubroute,
        OrganizationTerminology $terms,
    ): ?NavGroup {
        $isCarrierRole = $role === UserRole::Carrier;
        $canManageCarriers = $this->authorizationChecker->isGranted(Permission::CarrierManage->value);
        $canCreateFacility = $this->authorizationChecker->isGranted(Permission::FacilityCreate->value);
        $isGlobalWithOrgScope = $role->isGlobal() && ($canManageCarriers || $canCreateFacility);

        if (!$isCarrierRole && !$isGlobalWithOrgScope && (!$canManageCarriers || $activeCarrierId === null)) {
            return null;
        }

        $items = [];

        if ($activeCarrierId !== null) {
            $items[] = new NavItem(
                key: 'carrier_dashboard',
                label: 'Organisations-Uebersicht',
                href: $this->urlGenerator->generate('app_carrier_dashboard', [
                    'carrierId' => $activeCarrierId->toString(),
                ]),
                icon: 'layout-dashboard',
                isActive: $route === 'app_carrier_dashboard',
            );
        }

        if ($isCarrierRole) {
            $items[] = new NavItem(
                key: 'carrier_facilities',
                label: 'Meine '.$terms->unitPlural,
                href: $this->urlGenerator->generate('app_facility_index'),
                icon: 'home',
                isActive: in_array($route, ['app_facility_index', 'app_facility_create'], true),
            );
        } elseif ($isGlobalWithOrgScope) {
            $items[] = new NavItem(
                key: 'facilities',
                label: $terms->isDefault() ? 'Einrichtungen' : $terms->unitPlural,
                href: $this->urlGenerator->generate('app_facility_index'),
                icon: 'home',
                isActive: in_array($route, ['app_facility_index', 'app_facility_create'], true),
            );
        }

        if ($canManageCarriers) {
            $items[] = new NavItem(
                key: 'carriers',
                label: $terms->isDefault() ? 'Traeger verwalten' : $terms->orgPlural.' verwalten',
                href: $this->urlGenerator->generate('app_carrier_index'),
                icon: 'building',
                isActive: str_starts_with($route, 'app_carrier_') && !$isCarrierContextSubroute,
            );
        }

        if ($activeCarrierId !== null && $actor->hasEffectivePermission(Permission::StaffViewPlanningData)) {
            $items[] = new NavItem(
                key: 'carrier_functions',
                label: 'Organisations-Funktionsuebersicht',
                href: $this->urlGenerator->generate('app_reporting_functions_carrier', [
                    'carrierId' => $activeCarrierId->toString(),
                ]),
                icon: 'users',
                isActive: str_starts_with($route, 'app_reporting_functions_carrier'),
            );
        }

        if (
            $isCarrierRole
            && (
                $actor->hasEffectivePermission(Permission::AccountManageLeitung)
                || $actor->hasEffectivePermission(Permission::AccountManageFacilityUsers)
            )
        ) {
            $items[] = new NavItem(
                key: 'carrier_users',
                label: $terms->orgSingular.'-Benutzerkonten',
                href: $this->urlGenerator->generate('app_identity_users_index'),
                icon: 'users',
                isActive: str_starts_with($route, 'app_identity_users_') && $queryFacility === null,
            );
        }

        // L3 Weiteres (when activeCarrierId is available)
        $moreItems = [];
        if ($activeCarrierId !== null) {
            $carrierIdString = $activeCarrierId->toString();
            $canManageCarrierSettings = $canManageCarriers || $actor->hasEffectivePermission(Permission::FacilityManageSettings);
            $canManageCarrierMail = $canManageCarriers || $actor->hasEffectivePermission(Permission::FacilityManageMailSettings);
            $canManageCarrierExport = $canManageCarriers || $actor->hasEffectivePermission(Permission::FacilityExportData);

            if ($canManageCarrierSettings) {
                $moreItems[] = new NavItem(
                    key: 'carrier_branding',
                    label: 'Logo & Branding',
                    href: $this->urlGenerator->generate('app_carrier_branding_index', [
                        'id' => $carrierIdString,
                    ]),
                    icon: 'image',
                    isActive: str_starts_with($route, 'app_carrier_branding') || str_starts_with($route, 'app_carrier_logo'),
                );

                $moreItems[] = new NavItem(
                    key: 'carrier_terminology',
                    label: 'Bezeichnungen',
                    href: $this->urlGenerator->generate('app_carrier_terminology_index', [
                        'id' => $carrierIdString,
                    ]),
                    icon: 'sliders',
                    isActive: str_starts_with($route, 'app_carrier_terminology'),
                );
            }

            $moreItems[] = new NavItem(
                key: 'carrier_schedule_codes',
                label: 'Code-Vorlagen',
                href: $this->urlGenerator->generate('app_carrier_schedule_codes_index', [
                    'carrierId' => $carrierIdString,
                ]),
                icon: 'tag',
                isActive: str_starts_with($route, 'app_carrier_schedule_codes'),
            );

            $moreItems[] = new NavItem(
                key: 'carrier_ees_settings',
                label: 'EES-Einstellungen',
                href: $this->urlGenerator->generate('app_carrier_ees_settings_index', [
                    'id' => $carrierIdString,
                ]),
                icon: 'check-square',
                isActive: str_starts_with($route, 'app_carrier_ees_settings'),
            );

            if ($canManageCarrierMail) {
                $moreItems[] = new NavItem(
                    key: 'carrier_mail',
                    label: $terms->orgSingular.'-E-Mail',
                    href: $this->urlGenerator->generate('app_carrier_mail_settings_index', [
                        'carrierId' => $carrierIdString,
                    ]),
                    icon: 'mail',
                    isActive: str_starts_with($route, 'app_carrier_mail_settings'),
                );
            }

            if ($canManageCarrierExport) {
                $moreItems[] = new NavItem(
                    key: 'carrier_export_password',
                    label: $terms->orgSingular.'-Export-Passwort',
                    href: $this->urlGenerator->generate('app_carrier_export_password_index', [
                        'id' => $carrierIdString,
                    ]),
                    icon: 'key',
                    isActive: str_starts_with($route, 'app_carrier_export_password'),
                );
            }
        }

        return $this->finalizeGroup(
            key: 'carrier',
            label: $terms->isDefault() ? 'Organisation / Traeger' : $terms->orgSingular,
            section: 'carrier',
            icon: 'building',
            items: $items,
            defaultExpanded: $isCarrierRole || $activeFacility === null,
            moreItems: $moreItems,
        );
    }

    private function buildSystemGroup(
        UserRole $role,
        ?FacilitySummary $activeFacility,
        string $route,
        ?string $queryFacility,
    ): ?NavGroup {
        $canManageCarriers = $this->authorizationChecker->isGranted(Permission::CarrierManage->value);
        $canCreateFacility = $this->authorizationChecker->isGranted(Permission::FacilityCreate->value);
        $canManageSuperAdmins = $this->authorizationChecker->isGranted(Permission::SystemManageSuperAdmins->value);
        $canManagePermissionGroups = $this->authorizationChecker->isGranted(Permission::SystemManagePermissionGroups->value);
        $canViewAuditLog = $this->authorizationChecker->isGranted(Permission::SystemViewAuditLog->value);
        $isSuperAdmin = $this->authorizationChecker->isGranted(UserRole::SuperAdmin->value);

        $items = [];

        if ($role->isGlobal() && ($canManageCarriers || $canManageSuperAdmins)) {
            $items[] = new NavItem(
                key: 'global_users',
                label: 'Benutzerkonten',
                href: $this->urlGenerator->generate('app_identity_users_index'),
                icon: 'users',
                isActive: str_starts_with($route, 'app_identity_users_') && $queryFacility === null,
            );
        }

        if ($role->isGlobal() && ($canManageCarriers || $canCreateFacility || $canManageSuperAdmins)) {
            $openSupportCount = $this->supportTicketLookup?->countOpenOrInProgress() ?? 0;
            $items[] = new NavItem(
                key: 'admin_support',
                label: 'Support-Postfach',
                href: $this->urlGenerator->generate('app_admin_support_index'),
                icon: 'life-buoy',
                isActive: str_starts_with($route, 'app_admin_support_'),
                badgeCount: $openSupportCount > 0 ? $openSupportCount : null,
            );
        }

        if ($canManageSuperAdmins) {
            $items[] = new NavItem(
                key: 'system_maintenance',
                label: 'System & Wartung',
                href: $this->urlGenerator->generate('app_admin_system_index'),
                icon: 'wrench',
                isActive: str_starts_with($route, 'app_admin_system_'),
            );
        }

        if ($canViewAuditLog) {
            $items[] = new NavItem(
                key: 'audit_log',
                label: 'Audit-Log',
                href: $this->urlGenerator->generate('app_admin_audit_log_index'),
                icon: 'file-text',
                isActive: str_starts_with($route, 'app_admin_audit_log_'),
            );
        }

        $moreItems = [];

        if ($isSuperAdmin) {
            $moreItems[] = new NavItem(
                key: 'security_settings',
                label: 'Sicherheitsrichtlinie',
                href: $this->urlGenerator->generate('app_admin_security_settings_index'),
                icon: 'lock',
                isActive: str_starts_with($route, 'app_admin_security_settings_'),
            );
        }

        if ($canManagePermissionGroups) {
            $moreItems[] = new NavItem(
                key: 'permission_groups',
                label: 'Berechtigungsgruppen',
                href: $this->urlGenerator->generate('app_admin_permission_groups_index'),
                icon: 'key',
                isActive: str_starts_with($route, 'app_admin_permission_groups_'),
            );
        }

        if ($role->isGlobal() && $canManageCarriers) {
            $moreItems[] = new NavItem(
                key: 'facility_types',
                label: 'Einrichtungstypen',
                href: $this->urlGenerator->generate('app_admin_facility_types_index'),
                icon: 'layers',
                isActive: str_starts_with($route, 'app_admin_facility_types_'),
            );
        }

        if ($isSuperAdmin) {
            $moreItems[] = new NavItem(
                key: 'terminology',
                label: 'Terminologie-Vorlagen',
                href: $this->urlGenerator->generate('app_admin_terminology_index'),
                icon: 'tag',
                isActive: str_starts_with($route, 'app_admin_terminology_'),
            );

            $moreItems[] = new NavItem(
                key: 'system_mail',
                label: 'System-Mail',
                href: $this->urlGenerator->generate('app_admin_mail_settings_index'),
                icon: 'mail',
                isActive: str_starts_with($route, 'app_admin_mail_settings_'),
            );

            $moreItems[] = new NavItem(
                key: 'legal',
                label: 'Rechtliches',
                href: $this->urlGenerator->generate('app_admin_legal_index'),
                icon: 'scale',
                isActive: str_starts_with($route, 'app_admin_legal_'),
            );
        }

        return $this->finalizeGroup(
            key: 'system',
            label: 'Verwaltung & System',
            section: 'system',
            icon: 'shield',
            items: $items,
            defaultExpanded: $activeFacility === null,
            moreItems: $moreItems,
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
     * @param list<NavItem> $moreItems
     */
    private function finalizeGroup(
        string $key,
        string $label,
        string $section,
        string $icon,
        array $items,
        bool $defaultExpanded = false,
        array $moreItems = [],
        ?string $contextHint = null,
    ): ?NavGroup {
        if ($items === [] && $moreItems === []) {
            return null;
        }

        if ($items === []) {
            $items = $moreItems;
            $moreItems = [];
        }

        $hasActiveMoreItem = false;
        foreach ($moreItems as $moreItem) {
            if ($moreItem->isActive) {
                $hasActiveMoreItem = true;
                break;
            }
        }

        $hasActiveItem = $hasActiveMoreItem;
        if (!$hasActiveItem) {
            foreach ($items as $item) {
                if ($item->isActive || $item->hasActiveChild) {
                    $hasActiveItem = true;
                    break;
                }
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
            moreItems: $moreItems,
            hasActiveMoreItem: $hasActiveMoreItem,
            contextHint: $contextHint,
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
                href: $this->resolveFacilitySwitcherHref($summary, $route, $actor),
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

    private function resolveFacilitySwitcherHref(
        FacilitySummary $summary,
        string $route,
        AuthenticatedActorInterface $actor,
    ): string {
        $id = $summary->id->toString();
        $subject = FacilityAccessSubject::fromSummary($summary);

        if (str_starts_with($route, 'app_facility_schedule_codes_')) {
            return $this->authorizationChecker->isGranted(Permission::FacilityManageSettings->value, $subject)
                ? $this->urlGenerator->generate('app_facility_schedule_codes_index', ['facilityId' => $id])
                : $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $id]);
        }

        if (str_starts_with($route, 'app_facility_mail_settings_')) {
            if ($this->authorizationChecker->isGranted(Permission::FacilityManageMailSettings->value, $subject)) {
                return $this->urlGenerator->generate('app_facility_mail_settings_index', ['facilityId' => $id]);
            }

            return $this->authorizationChecker->isGranted(Permission::FacilityManageSettings->value, $subject)
                ? $this->urlGenerator->generate('app_facility_settings', ['id' => $id])
                : $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $id]);
        }

        if (in_array($route, ['app_facility_lead_approval_settings', 'app_facility_lead_approval_settings_update'], true)) {
            $canConfigureLeadApproval = $actor->isSystemAdmin()
                || ($actor->highestRole() === UserRole::Carrier
                    && $summary->carrierId !== null
                    && $actor->carrierId()?->equals($summary->carrierId) === true);

            if ($canConfigureLeadApproval) {
                return $this->urlGenerator->generate('app_facility_lead_approval_settings', ['id' => $id]);
            }

            return $this->authorizationChecker->isGranted(Permission::FacilityManageSettings->value, $subject)
                ? $this->urlGenerator->generate('app_facility_settings', ['id' => $id])
                : $this->urlGenerator->generate('app_facility_dashboard', ['facilityId' => $id]);
        }

        if (str_starts_with($route, 'app_reporting_annual')) {
            return $this->authorizationChecker->isGranted(Permission::ReportViewAnnual->value, $subject)
                ? $this->urlGenerator->generate('app_reporting_annual_default', ['facilityId' => $id])
                : $this->urlGenerator->generate('app_reporting_index', ['facilityId' => $id]);
        }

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
            in_array($route, self::FACILITY_ID_FROM_ID_ROUTES, true) => $this->urlGenerator->generate('app_facility_settings', ['id' => $id]),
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

    private function extractRouteAttributeInt(?Request $request, string $name): ?int
    {
        if ($request === null) {
            return null;
        }

        $raw = $request->attributes->get($name);
        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && ctype_digit(trim($raw))) {
            return (int) trim($raw);
        }

        return null;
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

    private function extractQueryInt(?Request $request, string $name): ?int
    {
        $raw = $this->extractNonEmptyQueryString($request, $name);
        if ($raw === null || !ctype_digit($raw)) {
            return null;
        }

        return (int) $raw;
    }
}
