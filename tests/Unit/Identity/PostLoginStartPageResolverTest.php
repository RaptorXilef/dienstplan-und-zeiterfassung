<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Security\PostLoginStartPageResolver;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class PostLoginStartPageResolverTest extends TestCase
{
    private FacilityId $facilityId;
    private CarrierId $carrierId;
    private StaffId $staffId;

    protected function setUp(): void
    {
        $this->facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000005101');
        $this->carrierId = CarrierId::fromString('0195b6a0-0000-7000-8000-000000005102');
        $this->staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000005103');
    }

    public function testRoleDefaultsForAllSixRoles(): void
    {
        $resolver = new PostLoginStartPageResolver($this->makeDirectory(timeTrackingEnabled: true));

        $superAdminTarget = $resolver->resolve($this->makeActor(UserRole::SuperAdmin));
        self::assertSame(StartPagePreference::Carriers, $superAdminTarget->resolvedPreference);
        self::assertSame('app_carrier_index', $superAdminTarget->routeName);

        $adminTarget = $resolver->resolve($this->makeActor(UserRole::Admin));
        self::assertSame(StartPagePreference::Carriers, $adminTarget->resolvedPreference);
        self::assertSame('app_carrier_index', $adminTarget->routeName);

        $carrierTarget = $resolver->resolve($this->makeActor(UserRole::Carrier, carrierId: $this->carrierId));
        self::assertSame(StartPagePreference::Facilities, $carrierTarget->resolvedPreference);
        self::assertSame('app_carrier_dashboard', $carrierTarget->routeName);
        self::assertSame(['carrierId' => $this->carrierId->toString()], $carrierTarget->routeParams);

        $carrierExplicitFacilities = $resolver->resolve($this->makeActor(
            role: UserRole::Carrier,
            carrierId: $this->carrierId,
            preferredStartPage: StartPagePreference::Facilities,
        ));
        self::assertSame('app_facility_index', $carrierExplicitFacilities->routeName);

        $regionalTarget = $resolver->resolve($this->makeActor(UserRole::RegionalLead, carrierId: $this->carrierId));
        self::assertSame(StartPagePreference::Facilities, $regionalTarget->resolvedPreference);
        self::assertSame('app_regional_dashboard', $regionalTarget->routeName);
        self::assertTrue($resolver->isPreferenceAllowed($this->makeActor(UserRole::RegionalLead, carrierId: $this->carrierId), StartPagePreference::Facilities));
        self::assertFalse($resolver->isPreferenceAllowed($this->makeActor(UserRole::RegionalLead, carrierId: $this->carrierId), StartPagePreference::Carriers));

        $leitungTarget = $resolver->resolve($this->makeActor(UserRole::Leitung, facilityId: $this->facilityId));
        self::assertSame(StartPagePreference::FacilityDashboard, $leitungTarget->resolvedPreference);
        self::assertSame('app_facility_dashboard', $leitungTarget->routeName);
        self::assertSame(['facilityId' => $this->facilityId->toString()], $leitungTarget->routeParams);

        $planerTarget = $resolver->resolve($this->makeActor(UserRole::Planer, facilityId: $this->facilityId));
        self::assertSame(StartPagePreference::ScheduleReleases, $planerTarget->resolvedPreference);
        self::assertSame('app_schedule_releases', $planerTarget->routeName);

        $employeeTarget = $resolver->resolve($this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: $this->staffId,
        ));
        self::assertSame(StartPagePreference::TimeTracking, $employeeTarget->resolvedPreference);
        self::assertSame('app_time_tracking_dashboard', $employeeTarget->routeName);
    }

    public function testEmployeeFallsBackToDashboardWhenTimeTrackingDisabledOrUnlinked(): void
    {
        $resolverDisabled = new PostLoginStartPageResolver($this->makeDirectory(timeTrackingEnabled: false));
        $targetDisabled = $resolverDisabled->resolve($this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: $this->staffId,
        ));
        self::assertSame(StartPagePreference::FacilityDashboard, $targetDisabled->resolvedPreference);
        self::assertSame('app_facility_dashboard', $targetDisabled->routeName);

        $resolverEnabled = new PostLoginStartPageResolver($this->makeDirectory(timeTrackingEnabled: true));
        $targetUnlinked = $resolverEnabled->resolve($this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: null,
        ));
        self::assertSame(StartPagePreference::FacilityDashboard, $targetUnlinked->resolvedPreference);
        self::assertSame('app_facility_dashboard', $targetUnlinked->routeName);
    }

    public function testPlannerWithoutScheduleEditFallsBackToDashboard(): void
    {
        $resolver = new PostLoginStartPageResolver($this->makeDirectory(timeTrackingEnabled: true));
        $planerWithoutEdit = $this->makeActor(
            role: UserRole::Planer,
            facilityId: $this->facilityId,
            permissionsOverride: [Permission::FacilityView, Permission::ScheduleViewPublic],
        );

        $target = $resolver->resolve($planerWithoutEdit);
        self::assertSame(StartPagePreference::FacilityDashboard, $target->resolvedPreference);
        self::assertSame('app_facility_dashboard', $target->routeName);
    }

    public function testPersonalPreferenceOverrideAndLiveFailClosedFallback(): void
    {
        // Valid personal preference: Leitung chooses ScheduleWeek -> app_schedule_index
        $resolverEnabled = new PostLoginStartPageResolver($this->makeDirectory(timeTrackingEnabled: true));
        $leitungSchedule = $this->makeActor(
            role: UserRole::Leitung,
            facilityId: $this->facilityId,
            preferredStartPage: StartPagePreference::ScheduleWeek,
        );
        $target = $resolverEnabled->resolve($leitungSchedule);
        self::assertSame(StartPagePreference::ScheduleWeek, $target->resolvedPreference);
        self::assertSame('app_schedule_index', $target->routeName);

        // Unauthorized preference saved earlier (e.g. employee with Carriers or ScheduleReleases) -> silent fallback to role default (Zero-403!)
        $employeeBadPref = $this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: $this->staffId,
            preferredStartPage: StartPagePreference::ScheduleReleases,
        );
        self::assertFalse($resolverEnabled->isPreferenceAllowed($employeeBadPref, StartPagePreference::ScheduleReleases));
        self::assertFalse($resolverEnabled->isPreferenceAllowed($employeeBadPref, StartPagePreference::Carriers));
        $fallbackTarget = $resolverEnabled->resolve($employeeBadPref);
        self::assertSame('app_time_tracking_dashboard', $fallbackTarget->routeName);

        // Time tracking later disabled while preference was TimeTracking -> fail-closed fallback to FacilityDashboard
        $resolverDisabled = new PostLoginStartPageResolver($this->makeDirectory(timeTrackingEnabled: false));
        $employeeTimePref = $this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: $this->staffId,
            preferredStartPage: StartPagePreference::TimeTracking,
        );
        self::assertFalse($resolverDisabled->isPreferenceAllowed($employeeTimePref, StartPagePreference::TimeTracking));
        $disabledFallback = $resolverDisabled->resolve($employeeTimePref);
        self::assertSame('app_facility_dashboard', $disabledFallback->routeName);
    }

    public function testAvailablePreferencesOnlyIncludePermittedTargets(): void
    {
        $resolver = new PostLoginStartPageResolver($this->makeDirectory(timeTrackingEnabled: false));
        $employee = $this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: $this->staffId,
        );

        $available = $resolver->availablePreferencesFor($employee);
        self::assertContains(StartPagePreference::RoleDefault, $available);
        self::assertContains(StartPagePreference::FacilityDashboard, $available);
        self::assertContains(StartPagePreference::ScheduleWeek, $available);
        self::assertContains(StartPagePreference::AbsenceRequests, $available);
        self::assertContains(StartPagePreference::PersonalCalendar, $available);
        self::assertContains(StartPagePreference::Reports, $available);
        self::assertNotContains(StartPagePreference::Carriers, $available);
        self::assertNotContains(StartPagePreference::Facilities, $available);
        self::assertNotContains(StartPagePreference::ScheduleReleases, $available);
        self::assertNotContains(StartPagePreference::TimeTracking, $available);

        // PersonalCalendar preference resolves cleanly when linked, and fails closed when unlinked
        $linkedPref = $this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: $this->staffId,
            preferredStartPage: StartPagePreference::PersonalCalendar,
        );
        $calendarTarget = $resolver->resolve($linkedPref);
        self::assertSame(StartPagePreference::PersonalCalendar, $calendarTarget->resolvedPreference);
        self::assertSame('app_calendar_default', $calendarTarget->routeName);
        self::assertSame(['facilityId' => $this->facilityId->toString()], $calendarTarget->routeParams);

        $unlinkedPref = $this->makeActor(
            role: UserRole::Mitarbeiter,
            facilityId: $this->facilityId,
            linkedStaffId: null,
            preferredStartPage: StartPagePreference::PersonalCalendar,
        );
        self::assertFalse($resolver->isPreferenceAllowed($unlinkedPref, StartPagePreference::PersonalCalendar));
        $unlinkedFallback = $resolver->resolve($unlinkedPref);
        self::assertSame(StartPagePreference::FacilityDashboard, $unlinkedFallback->resolvedPreference);
    }

    private function makeDirectory(bool $timeTrackingEnabled): FacilityDirectoryInterface
    {
        $summary = new FacilitySummary(
            id: $this->facilityId,
            name: 'Kita Startseite',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $this->carrierId,
            timeTrackingEnabled: $timeTrackingEnabled,
        );

        return new readonly class($summary) implements FacilityDirectoryInterface {
            public function __construct(private FacilitySummary $summary)
            {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                return $facilityId->equals($this->summary->id) ? $this->summary : null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return null;
            }

            public function findAllSummaries(): array
            {
                return [$this->summary];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return [$this->summary];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };
    }

    /**
     * @param ?list<Permission> $permissionsOverride
     */
    private function makeActor(
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        ?StaffId $linkedStaffId = null,
        StartPagePreference $preferredStartPage = StartPagePreference::RoleDefault,
        ?array $permissionsOverride = null,
    ): AuthenticatedActorInterface {
        $permissions = $permissionsOverride ?? RoleDefaultPermissions::forRole($role);

        return new readonly class($role, $facilityId, $carrierId, $linkedStaffId, $preferredStartPage, $permissions) implements AuthenticatedActorInterface {
            /**
             * @param list<Permission> $permissions
             */
            public function __construct(
                private UserRole $role,
                private ?FacilityId $facilityId,
                private ?CarrierId $carrierId,
                private ?StaffId $linkedStaffId,
                private StartPagePreference $preferredStartPage,
                private array $permissions,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('0195b6a0-0000-7000-8000-000000005199');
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
                return [];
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
                return $this->role->isGlobal();
            }

            public function getPreferredStartPage(): StartPagePreference
            {
                return $this->preferredStartPage;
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
}
