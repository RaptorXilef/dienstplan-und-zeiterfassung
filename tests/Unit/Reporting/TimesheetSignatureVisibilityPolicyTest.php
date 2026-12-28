<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\StaffHomeFacilityInfo;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Application\Security\TimesheetSignatureVisibilityPolicy;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use PHPUnit\Framework\TestCase;

final class TimesheetSignatureVisibilityPolicyTest extends TestCase
{
    public function testOnlyOwnActiveNonKioskEmployeeCanSignCompletedMonths(): void
    {
        $carrierId = CarrierId::fromString('019a1111-0000-7000-8000-000000000001');
        $facilityId = FacilityId::fromString('019a1111-0000-7000-8000-000000000010');
        $staffId = StaffId::fromString('019a1111-0000-7000-8000-000000000100');
        $otherStaffId = StaffId::fromString('019a1111-0000-7000-8000-000000000101');

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Nord',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );

        $policy = new TimesheetSignatureVisibilityPolicy(new ReportingAccessPolicy());

        $employee = $this->makeActor(UserRole::Mitarbeiter, facilityId: $facilityId, linkedStaffId: $staffId);
        $linkedLeitung = $this->makeActor(UserRole::Leitung, facilityId: $facilityId, linkedStaffId: $staffId);
        $unlinkedLeitung = $this->makeActor(UserRole::Leitung, facilityId: $facilityId, linkedStaffId: $otherStaffId);
        $admin = $this->makeActor(UserRole::Admin);
        $carrierActor = $this->makeActor(UserRole::Carrier, carrierId: $carrierId);

        // Own employee: completed month allowed, incomplete month rejected, Kiosk rejected
        self::assertTrue($policy->canSign($employee, $facility, $staffId, isCompletedMonth: true, isKioskSession: false));
        self::assertFalse($policy->canSign($employee, $facility, $staffId, isCompletedMonth: false, isKioskSession: false));
        self::assertFalse($policy->canSign($employee, $facility, $staffId, isCompletedMonth: true, isKioskSession: true));

        // Linked Leitung may sign OWN timesheet, never another employee's timesheet
        self::assertTrue($policy->canSign($linkedLeitung, $facility, $staffId, isCompletedMonth: true));
        self::assertFalse($policy->canSign($unlinkedLeitung, $facility, $staffId, isCompletedMonth: true));

        // Admin & Carrier may never sign on behalf of another employee
        self::assertFalse($policy->canSign($admin, $facility, $staffId, isCompletedMonth: true));
        self::assertFalse($policy->canSign($carrierActor, $facility, $staffId, isCompletedMonth: true));
    }

    public function testPerOrganizationAndStandaloneVisibilityMatrix(): void
    {
        $carrierId = CarrierId::fromString('019a2222-0000-7000-8000-000000000001');
        $foreignCarrierId = CarrierId::fromString('019a2222-0000-7000-8000-000000000002');
        $facilityId = FacilityId::fromString('019a2222-0000-7000-8000-000000000010');
        $staffId = StaffId::fromString('019a2222-0000-7000-8000-000000000100');
        $otherStaffId = StaffId::fromString('019a2222-0000-7000-8000-000000000101');
        $assignedRegionalUserId = UserId::fromString('019a2222-0000-7000-8000-000000000201');
        $unassignedRegionalUserId = UserId::fromString('019a2222-0000-7000-8000-000000000202');

        $regionalLookup = new readonly class($assignedRegionalUserId, $facilityId) implements RegionalLeadScopeLookupInterface {
            public function __construct(
                private UserId $allowedUserId,
                private FacilityId $allowedFacilityId,
            ) {
            }

            public function findAssignedFacilityIds(UserId $userId): array
            {
                return $userId->equals($this->allowedUserId) ? [$this->allowedFacilityId] : [];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                return $userId->equals($this->allowedUserId) && $facilityId->equals($this->allowedFacilityId);
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                $result = [];
                foreach ($userIds as $userId) {
                    $result[$userId->toString()] = $this->findAssignedFacilityIds($userId);
                }

                return $result;
            }
        };

        $policy = new TimesheetSignatureVisibilityPolicy(new ReportingAccessPolicy($regionalLookup));

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Sued',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );

        $defaultCarrier = new CarrierSummary(
            id: $carrierId,
            name: 'Traeger A',
            eesVisibleToCarrier: true,
            eesVisibleToRegionalLead: false,
            eesVisibleToFacilityLead: false,
        );

        $employee = $this->makeActor(UserRole::Mitarbeiter, facilityId: $facilityId, linkedStaffId: $staffId);
        $otherEmployee = $this->makeActor(UserRole::Mitarbeiter, facilityId: $facilityId, linkedStaffId: $otherStaffId);
        $planer = $this->makeActor(UserRole::Planer, facilityId: $facilityId, linkedStaffId: $otherStaffId);
        $leitung = $this->makeActor(UserRole::Leitung, facilityId: $facilityId, linkedStaffId: $otherStaffId);
        $assignedRegional = $this->makeActor(UserRole::RegionalLead, carrierId: $carrierId, userId: $assignedRegionalUserId);
        $unassignedRegional = $this->makeActor(UserRole::RegionalLead, carrierId: $carrierId, userId: $unassignedRegionalUserId);
        $ownCarrier = $this->makeActor(UserRole::Carrier, carrierId: $carrierId);
        $foreignCarrier = $this->makeActor(UserRole::Carrier, carrierId: $foreignCarrierId);
        $admin = $this->makeActor(UserRole::Admin);

        // 1. Default policy: employee + own carrier + admin see; regional, leitung, planer, other employee, foreign carrier, kiosk do NOT
        self::assertTrue($policy->canViewSignature($employee, $facility, $defaultCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($employee, $facility, $defaultCarrier, $staffId, isKioskSession: true));
        self::assertTrue($policy->canViewSignature($ownCarrier, $facility, $defaultCarrier, $staffId));
        self::assertTrue($policy->canViewSignature($admin, $facility, $defaultCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($assignedRegional, $facility, $defaultCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($unassignedRegional, $facility, $defaultCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($leitung, $facility, $defaultCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($planer, $facility, $defaultCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($otherEmployee, $facility, $defaultCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($foreignCarrier, $facility, $defaultCarrier, $staffId));

        // 2. Opt-in policy (regional=true, leitung=true)
        $openCarrier = new CarrierSummary(
            id: $carrierId,
            name: 'Traeger A',
            eesVisibleToCarrier: true,
            eesVisibleToRegionalLead: true,
            eesVisibleToFacilityLead: true,
        );
        self::assertTrue($policy->canViewSignature($assignedRegional, $facility, $openCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($unassignedRegional, $facility, $openCarrier, $staffId));
        self::assertTrue($policy->canViewSignature($leitung, $facility, $openCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($planer, $facility, $openCarrier, $staffId));
        self::assertFalse($policy->canViewSignature($foreignCarrier, $facility, $openCarrier, $staffId));

        // 3. Restrictive policy (carrier=false, regional=false, leitung=false): signing employee STILL sees own signature!
        $strictCarrier = new CarrierSummary(
            id: $carrierId,
            name: 'Traeger A',
            eesVisibleToCarrier: false,
            eesVisibleToRegionalLead: false,
            eesVisibleToFacilityLead: false,
        );
        self::assertFalse($policy->canViewSignature($ownCarrier, $facility, $strictCarrier, $staffId));
        self::assertTrue($policy->canViewSignature($employee, $facility, $strictCarrier, $staffId));

        // 4. Standalone facility (carrierId = null) respects facility.eesVisibleToFacilityLead
        $standaloneVisible = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Solo',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: null,
            eesVisibleToFacilityLead: true,
        );
        $standaloneHidden = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Solo',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: null,
            eesVisibleToFacilityLead: false,
        );
        self::assertTrue($policy->canViewSignature($leitung, $standaloneVisible, null, $staffId));
        self::assertFalse($policy->canViewSignature($leitung, $standaloneHidden, null, $staffId));
        self::assertFalse($policy->canViewSignature($planer, $standaloneVisible, null, $staffId));
        self::assertTrue($policy->canViewSignature($employee, $standaloneHidden, null, $staffId));

        // 5. Facility-wide visibility (for bulk summary counts) never grants visibility to Mitarbeiter/Planer or disabled Leitung
        self::assertTrue($policy->canViewFacilitySignatures($ownCarrier, $facility, $defaultCarrier));
        self::assertTrue($policy->canViewFacilitySignatures($admin, $facility, $defaultCarrier));
        self::assertFalse($policy->canViewFacilitySignatures($leitung, $facility, $defaultCarrier));
        self::assertFalse($policy->canViewFacilitySignatures($assignedRegional, $facility, $defaultCarrier));
        self::assertFalse($policy->canViewFacilitySignatures($employee, $facility, $defaultCarrier));
        self::assertTrue($policy->canViewFacilitySignatures($leitung, $facility, $openCarrier));
        self::assertTrue($policy->canViewFacilitySignatures($assignedRegional, $facility, $openCarrier));
        self::assertFalse($policy->canViewFacilitySignatures($ownCarrier, $facility, $strictCarrier));
        self::assertTrue($policy->canViewFacilitySignatures($leitung, $standaloneVisible, null));
        self::assertFalse($policy->canViewFacilitySignatures($leitung, $standaloneHidden, null));
    }

    public function testLinkedActorCanSignAndViewOwnSignatureOnPersonalHomeFacilityOnly(): void
    {
        $carrierId = CarrierId::fromString('019a3333-0000-7000-8000-000000000001');
        $managedFacilityId = FacilityId::fromString('019a3333-0000-7000-8000-000000000010');
        $homeFacilityId = FacilityId::fromString('019a3333-0000-7000-8000-000000000020');
        $ownStaffId = StaffId::fromString('019a3333-0000-7000-8000-000000000100');
        $otherStaffId = StaffId::fromString('019a3333-0000-7000-8000-000000000101');

        $managedFacility = new FacilitySummary(
            id: $managedFacilityId,
            name: 'Kita A',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );
        $homeFacility = new FacilitySummary(
            id: $homeFacilityId,
            name: 'Regionalbuero B',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );
        $carrier = new CarrierSummary(
            id: $carrierId,
            name: 'Traeger C',
            eesVisibleToCarrier: true,
            eesVisibleToRegionalLead: true,
            eesVisibleToFacilityLead: true,
        );

        $homeLookup = new readonly class($ownStaffId, $homeFacilityId, $carrierId) implements StaffHomeFacilityLookupInterface {
            public function __construct(
                private StaffId $staffId,
                private FacilityId $facilityId,
                private CarrierId $carrierId,
            ) {
            }

            public function findByStaffId(StaffId $staffId): ?StaffHomeFacilityInfo
            {
                return $staffId->equals($this->staffId)
                    ? new StaffHomeFacilityInfo($this->facilityId, $this->carrierId, false)
                    : null;
            }
        };

        $facDir = $this->createStub(FacilityDirectoryInterface::class);
        $facDir->method('findSummaryById')->willReturnCallback(
            static fn (FacilityId $id): ?FacilitySummary => $id->equals($managedFacilityId) ? $managedFacility : ($id->equals($homeFacilityId) ? $homeFacility : null),
        );

        $policy = new TimesheetSignatureVisibilityPolicy(
            new ReportingAccessPolicy(
                regionalLeadScopeLookup: null,
                staffHomeFacilityLookup: $homeLookup,
                facilityDirectory: $facDir,
            ),
        );

        $crossFacilityLeitung = $this->makeActor(
            UserRole::Leitung,
            facilityId: $managedFacilityId,
            linkedStaffId: $ownStaffId,
        );

        // May sign & view OWN signature on personal Home Facility B
        self::assertTrue($policy->isAuthorizedSigner($crossFacilityLeitung, $homeFacility, $ownStaffId));
        self::assertTrue($policy->canSign($crossFacilityLeitung, $homeFacility, $ownStaffId, isCompletedMonth: true));
        self::assertTrue($policy->canViewSignature($crossFacilityLeitung, $homeFacility, $carrier, $ownStaffId));

        // Must NOT sign or view OTHER staff's signature or facility-wide signatures on Home Facility B!
        self::assertFalse($policy->isAuthorizedSigner($crossFacilityLeitung, $homeFacility, $otherStaffId));
        self::assertFalse($policy->canViewSignature($crossFacilityLeitung, $homeFacility, $carrier, $otherStaffId));
        self::assertFalse($policy->canViewFacilitySignatures($crossFacilityLeitung, $homeFacility, $carrier));
    }

    private function makeActor(
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        ?StaffId $linkedStaffId = null,
        ?UserId $userId = null,
    ): AuthenticatedActorInterface {
        $resolvedUserId = $userId ?? UserId::fromString('019a9999-0000-7000-8000-000000000001');

        return new readonly class($role, $facilityId, $carrierId, $linkedStaffId, $resolvedUserId) implements AuthenticatedActorInterface {
            public function __construct(
                private UserRole $role,
                private ?FacilityId $facilityId,
                private ?CarrierId $carrierId,
                private ?StaffId $linkedStaffId,
                private UserId $userId,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return $this->userId;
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
                return [];
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return false;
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
                return in_array($this->role, [UserRole::Admin, UserRole::SuperAdmin], true);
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
}
