<?php

declare(strict_types=1);

namespace App\Tests\Unit\StaffManagement;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\StaffManagement\Application\Mobility\StaffMobilityAccessDeniedException;
use App\StaffManagement\Application\Mobility\StaffMobilityPolicy;
use PHPUnit\Framework\TestCase;

final class StaffMobilityPolicyTest extends TestCase
{
    public function testAdminAndSuperAdminAllowSameCarrierButBlockForeignAndStandalone(): void
    {
        $policy = new StaffMobilityPolicy();
        $carrierA = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $carrierB = CarrierId::fromString('00000000-0000-4000-8000-0000000000b1');

        $facA1 = $this->facility('00000000-0000-4000-8000-000000000101', 'Kita A1', $carrierA);
        $facA2 = $this->facility('00000000-0000-4000-8000-000000000102', 'Kita A2', $carrierA);
        $facB1 = $this->facility('00000000-0000-4000-8000-000000000201', 'Kita B1', $carrierB);
        $standalone = $this->facility('00000000-0000-4000-8000-000000000301', 'Eigenstaendig', null);

        $admin = $this->actor(UserRole::Admin, [Permission::StaffEdit]);

        self::assertTrue($policy->canActorTransferOrSecondBetween($admin, $facA1, $facA2));
        self::assertFalse($policy->canActorTransferOrSecondBetween($admin, $facA1, $facA1));
        self::assertFalse($policy->canActorTransferOrSecondBetween($admin, $facA1, $facB1));
        self::assertFalse($policy->canActorTransferOrSecondBetween($admin, $facA1, $standalone));
        self::assertFalse($policy->canActorManageMobilityForFacility($admin, $standalone));

        $this->expectException(StaffMobilityAccessDeniedException::class);
        $policy->assertCanManageBetween($admin, $facA1, $facB1);
    }

    public function testCarrierRequiresStaffEditPermissionAndSameCarrier(): void
    {
        $policy = new StaffMobilityPolicy();
        $carrierA = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $carrierB = CarrierId::fromString('00000000-0000-4000-8000-0000000000b1');

        $facA1 = $this->facility('00000000-0000-4000-8000-000000000101', 'Kita A1', $carrierA);
        $facA2 = $this->facility('00000000-0000-4000-8000-000000000102', 'Kita A2', $carrierA);
        $facB1 = $this->facility('00000000-0000-4000-8000-000000000201', 'Kita B1', $carrierB);

        $carrierReadOnly = $this->actor(UserRole::Carrier, [Permission::StaffCreate], carrierId: $carrierA);
        $carrierWriter = $this->actor(UserRole::Carrier, [Permission::StaffCreate, Permission::StaffEdit], carrierId: $carrierA);

        self::assertFalse($policy->canActorManageMobilityForFacility($carrierReadOnly, $facA1));
        self::assertFalse($policy->canActorTransferOrSecondBetween($carrierReadOnly, $facA1, $facA2));

        self::assertTrue($policy->canActorManageMobilityForFacility($carrierWriter, $facA1));
        self::assertTrue($policy->canActorTransferOrSecondBetween($carrierWriter, $facA1, $facA2));
        self::assertFalse($policy->canActorTransferOrSecondBetween($carrierWriter, $facA1, $facB1));

        $this->expectException(StaffMobilityAccessDeniedException::class);
        $policy->assertCanManageBetween($carrierReadOnly, $facA1, $facA2);
    }

    public function testRegionalLeadRequiresBothFacilitiesAssigned(): void
    {
        $carrierA = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $facA1 = $this->facility('00000000-0000-4000-8000-000000000101', 'Kita A1', $carrierA);
        $facA2 = $this->facility('00000000-0000-4000-8000-000000000102', 'Kita A2', $carrierA);
        $facA3 = $this->facility('00000000-0000-4000-8000-000000000103', 'Kita A3', $carrierA);

        $lookup = $this->createStub(RegionalLeadScopeLookupInterface::class);
        $lookup->method('isFacilityAssigned')->willReturnCallback(
            static fn (UserId $u, FacilityId $f): bool => $f->equals($facA1->id) || $f->equals($facA2->id),
        );

        $policy = new StaffMobilityPolicy($lookup);
        $regional = $this->actor(UserRole::RegionalLead, [Permission::StaffEdit], carrierId: $carrierA);

        self::assertTrue($policy->canActorTransferOrSecondBetween($regional, $facA1, $facA2));
        self::assertFalse($policy->canActorTransferOrSecondBetween($regional, $facA1, $facA3));
        self::assertFalse($policy->canActorTransferOrSecondBetween($regional, $facA3, $facA1));

        $eligible = $policy->eligibleTargetFacilitiesFor($regional, $facA1, [$facA1, $facA2, $facA3]);
        self::assertCount(1, $eligible);
        self::assertTrue($eligible[0]->id->equals($facA2->id));

        // RegionalLead without StaffEdit permission must be denied even for assigned facilities
        $regionalReadOnly = $this->actor(UserRole::RegionalLead, [Permission::StaffViewPlanningData], carrierId: $carrierA);
        self::assertFalse($policy->canActorManageMobilityForFacility($regionalReadOnly, $facA1));
        self::assertFalse($policy->canActorTransferOrSecondBetween($regionalReadOnly, $facA1, $facA2));

        $this->expectException(StaffMobilityAccessDeniedException::class);
        $policy->assertCanManageBetween($regionalReadOnly, $facA1, $facA2);
    }

    public function testFacilityScopedRolesAreAlwaysDenied(): void
    {
        $policy = new StaffMobilityPolicy();
        $carrierA = CarrierId::fromString('00000000-0000-4000-8000-0000000000a1');
        $facA1 = $this->facility('00000000-0000-4000-8000-000000000101', 'Kita A1', $carrierA);
        $facA2 = $this->facility('00000000-0000-4000-8000-000000000102', 'Kita A2', $carrierA);

        foreach ([UserRole::Leitung, UserRole::Planer, UserRole::Mitarbeiter] as $role) {
            $actor = $this->actor($role, [Permission::StaffEdit], facilityId: $facA1->id);
            self::assertFalse($policy->canActorManageMobilityForFacility($actor, $facA1));
            self::assertFalse($policy->canActorTransferOrSecondBetween($actor, $facA1, $facA2));
        }
    }

    private function facility(string $id, string $name, ?CarrierId $carrierId): FacilitySummary
    {
        return new FacilitySummary(
            id: FacilityId::fromString($id),
            name: $name,
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierId,
        );
    }

    /**
     * @param list<Permission> $permissions
     */
    private function actor(
        UserRole $role,
        array $permissions,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
    ): AuthenticatedActorInterface {
        $actorId = UserId::fromString('00000000-0000-4000-8000-000000009999');

        return new readonly class($actorId, $role, $permissions, $facilityId, $carrierId) implements AuthenticatedActorInterface {
            /**
             * @param list<Permission> $permissions
             */
            public function __construct(
                private UserId $id,
                private UserRole $role,
                private array $permissions,
                private ?FacilityId $facilityId,
                private ?CarrierId $carrierId,
            ) {
            }

            public function getActorUserId(): UserId
            {
                return $this->id;
            }

            public function getEmail(): string
            {
                return 'actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Actor';
            }

            public function isActive(): bool
            {
                return true;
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
                return null;
            }

            public function getAllowedAreaIds(): array
            {
                return [];
            }

            public function getPrimaryRole(): UserRole
            {
                return $this->role;
            }

            public function highestRole(): UserRole
            {
                return $this->role;
            }

            public function isSuperAdmin(): bool
            {
                return $this->role === UserRole::SuperAdmin;
            }

            public function isSystemAdmin(): bool
            {
                return in_array($this->role, [UserRole::Admin, UserRole::SuperAdmin], true);
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->permissions, true);
            }

            public function effectivePermissions(): array
            {
                return $this->permissions;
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
