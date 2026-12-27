<?php

declare(strict_types=1);

namespace App\Identity\Application\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\PostLoginStartPageResolverInterface;
use App\Contracts\Security\PostLoginStartPageTarget;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\StartPagePreference;

final readonly class PostLoginStartPageResolver implements PostLoginStartPageResolverInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
    ) {
    }

    public function resolve(AuthenticatedActorInterface $actor): PostLoginStartPageTarget
    {
        $facility = $this->resolveFacility($actor);
        $preference = $actor->getPreferredStartPage();

        if ($preference !== StartPagePreference::RoleDefault) {
            $personalTarget = $this->resolveExplicitPreference($actor, $facility, $preference);
            if ($personalTarget !== null) {
                return $personalTarget;
            }
        }

        return $this->resolveDefaultWithFacility($actor, $facility);
    }

    public function resolveDefault(AuthenticatedActorInterface $actor): PostLoginStartPageTarget
    {
        return $this->resolveDefaultWithFacility($actor, $this->resolveFacility($actor));
    }

    public function availablePreferencesFor(AuthenticatedActorInterface $actor): array
    {
        $facility = $this->resolveFacility($actor);
        $available = [StartPagePreference::RoleDefault];

        foreach (StartPagePreference::cases() as $preference) {
            if ($preference === StartPagePreference::RoleDefault) {
                continue;
            }

            if ($this->resolveExplicitPreference($actor, $facility, $preference) !== null) {
                $available[] = $preference;
            }
        }

        return $available;
    }

    public function isPreferenceAllowed(AuthenticatedActorInterface $actor, StartPagePreference $preference): bool
    {
        if ($preference === StartPagePreference::RoleDefault) {
            return true;
        }

        return $this->resolveExplicitPreference($actor, $this->resolveFacility($actor), $preference) !== null;
    }

    private function resolveFacility(AuthenticatedActorInterface $actor): ?FacilitySummary
    {
        $facilityId = $actor->getFacilityId();
        if ($facilityId === null) {
            return null;
        }

        return $this->facilityDirectory->findSummaryById($facilityId);
    }

    private function resolveDefaultWithFacility(
        AuthenticatedActorInterface $actor,
        ?FacilitySummary $facility,
    ): PostLoginStartPageTarget {
        $role = $actor->highestRole();

        return match ($role) {
            UserRole::SuperAdmin, UserRole::Admin => $actor->hasEffectivePermission(Permission::CarrierManage)
                ? new PostLoginStartPageTarget(StartPagePreference::Carriers, 'app_carrier_index')
                : new PostLoginStartPageTarget(StartPagePreference::Facilities, 'app_facility_index'),
            UserRole::Carrier => $actor->carrierId() !== null
                ? new PostLoginStartPageTarget(
                    StartPagePreference::Facilities,
                    'app_carrier_dashboard',
                    ['carrierId' => $actor->carrierId()->toString()],
                )
                : new PostLoginStartPageTarget(StartPagePreference::Facilities, 'app_facility_index'),
            UserRole::RegionalLead => new PostLoginStartPageTarget(
                StartPagePreference::Facilities,
                'app_regional_dashboard',
            ),
            UserRole::Leitung => $facility !== null
                ? new PostLoginStartPageTarget(
                    StartPagePreference::FacilityDashboard,
                    'app_facility_dashboard',
                    ['facilityId' => $facility->id->toString()],
                )
                : new PostLoginStartPageTarget(StartPagePreference::Facilities, 'app_facility_index'),
            UserRole::Planer => $this->resolvePlannerDefault($actor, $facility),
            UserRole::Mitarbeiter => $this->resolveEmployeeDefault($actor, $facility),
        };
    }

    private function resolvePlannerDefault(
        AuthenticatedActorInterface $actor,
        ?FacilitySummary $facility,
    ): PostLoginStartPageTarget {
        if ($facility === null) {
            return new PostLoginStartPageTarget(StartPagePreference::Facilities, 'app_facility_index');
        }

        if (
            $actor->hasEffectivePermission(Permission::ScheduleViewPublic)
            && $actor->hasEffectivePermission(Permission::ScheduleEdit)
        ) {
            return new PostLoginStartPageTarget(
                StartPagePreference::ScheduleReleases,
                'app_schedule_releases',
                ['facilityId' => $facility->id->toString()],
            );
        }

        return new PostLoginStartPageTarget(
            StartPagePreference::FacilityDashboard,
            'app_facility_dashboard',
            ['facilityId' => $facility->id->toString()],
        );
    }

    private function resolveEmployeeDefault(
        AuthenticatedActorInterface $actor,
        ?FacilitySummary $facility,
    ): PostLoginStartPageTarget {
        if ($facility === null) {
            return new PostLoginStartPageTarget(StartPagePreference::Facilities, 'app_facility_index');
        }

        if (
            $facility->timeTrackingEnabled
            && $actor->getLinkedStaffId() !== null
            && $actor->hasEffectivePermission(Permission::TimeTrackingClockOwn)
        ) {
            return new PostLoginStartPageTarget(
                StartPagePreference::TimeTracking,
                'app_time_tracking_dashboard',
                ['facilityId' => $facility->id->toString()],
            );
        }

        return new PostLoginStartPageTarget(
            StartPagePreference::FacilityDashboard,
            'app_facility_dashboard',
            ['facilityId' => $facility->id->toString()],
        );
    }

    private function resolveExplicitPreference(
        AuthenticatedActorInterface $actor,
        ?FacilitySummary $facility,
        StartPagePreference $preference,
    ): ?PostLoginStartPageTarget {
        if (!$actor->isActive()) {
            return null;
        }

        $role = $actor->highestRole();

        return match ($preference) {
            StartPagePreference::RoleDefault => $this->resolveDefaultWithFacility($actor, $facility),
            StartPagePreference::Carriers => $role->isGlobal() && $actor->hasEffectivePermission(Permission::CarrierManage)
                ? new PostLoginStartPageTarget(StartPagePreference::Carriers, 'app_carrier_index')
                : null,
            StartPagePreference::Facilities => ($role->isGlobal() || $role->isCarrierScoped() || $role->isRegionalScoped())
                ? new PostLoginStartPageTarget(StartPagePreference::Facilities, 'app_facility_index')
                : null,
            StartPagePreference::FacilityDashboard => $facility !== null && $actor->hasEffectivePermission(Permission::FacilityView)
                ? new PostLoginStartPageTarget(
                    StartPagePreference::FacilityDashboard,
                    'app_facility_dashboard',
                    ['facilityId' => $facility->id->toString()],
                )
                : null,
            StartPagePreference::ScheduleWeek => $facility !== null && $actor->hasEffectivePermission(Permission::ScheduleViewPublic)
                ? new PostLoginStartPageTarget(
                    StartPagePreference::ScheduleWeek,
                    'app_schedule_index',
                    ['facilityId' => $facility->id->toString()],
                )
                : null,
            StartPagePreference::ScheduleReleases => $facility !== null
                && $actor->hasEffectivePermission(Permission::ScheduleViewPublic)
                && $actor->hasEffectivePermission(Permission::ScheduleEdit)
                ? new PostLoginStartPageTarget(
                    StartPagePreference::ScheduleReleases,
                    'app_schedule_releases',
                    ['facilityId' => $facility->id->toString()],
                )
                : null,
            StartPagePreference::TimeTracking => $this->resolveExplicitTimeTracking($actor, $facility),
            StartPagePreference::AbsenceRequests => $facility !== null && (
                ($actor->hasEffectivePermission(Permission::AbsenceRequestSubmitOwn) && $actor->getLinkedStaffId() !== null)
                || $actor->hasEffectivePermission(Permission::AbsenceRequestManage)
                || $actor->hasEffectivePermission(Permission::TimeTrackingEditRetroactive)
            )
                ? new PostLoginStartPageTarget(
                    StartPagePreference::AbsenceRequests,
                    'app_absence_requests_hub',
                    ['facilityId' => $facility->id->toString()],
                )
                : null,
            StartPagePreference::PersonalCalendar => $facility !== null
                && $actor->getLinkedStaffId() !== null
                && $actor->hasEffectivePermission(Permission::ScheduleViewPublic)
                ? new PostLoginStartPageTarget(
                    StartPagePreference::PersonalCalendar,
                    'app_calendar_default',
                    ['facilityId' => $facility->id->toString()],
                )
                : null,
            StartPagePreference::Reports => $facility !== null && $actor->hasEffectivePermission(Permission::ScheduleViewPublic)
                ? new PostLoginStartPageTarget(
                    StartPagePreference::Reports,
                    'app_reporting_index',
                    ['facilityId' => $facility->id->toString()],
                )
                : null,
        };
    }

    private function resolveExplicitTimeTracking(
        AuthenticatedActorInterface $actor,
        ?FacilitySummary $facility,
    ): ?PostLoginStartPageTarget {
        if ($facility === null || !$facility->timeTrackingEnabled) {
            return null;
        }

        if (
            $actor->getLinkedStaffId() !== null
            && $actor->hasEffectivePermission(Permission::TimeTrackingClockOwn)
        ) {
            return new PostLoginStartPageTarget(
                StartPagePreference::TimeTracking,
                'app_time_tracking_dashboard',
                ['facilityId' => $facility->id->toString()],
            );
        }

        if ($actor->hasEffectivePermission(Permission::TimeTrackingViewAll)) {
            return new PostLoginStartPageTarget(
                StartPagePreference::TimeTracking,
                'app_time_tracking_overview',
                ['facilityId' => $facility->id->toString()],
            );
        }

        return null;
    }
}
