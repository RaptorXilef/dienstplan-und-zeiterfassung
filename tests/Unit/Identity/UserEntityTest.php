<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserEntityTest extends TestCase
{
    public function testGlobalSuperAdminAndAdminMustNotHaveFacilityOrCarrierId(): void
    {
        $superAdmin = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000009'),
            email: '  SUPER@Example.Test ',
            displayName: 'Superadmin',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::SuperAdmin,
        );

        self::assertSame('super@example.test', $superAdmin->getEmail());
        self::assertTrue($superAdmin->isSuperAdmin());
        self::assertTrue($superAdmin->isSystemAdmin());
        self::assertNull($superAdmin->getFacilityId());
        self::assertNull($superAdmin->carrierId());
        self::assertContains('ROLE_SUPER_ADMIN', $superAdmin->getRoles());

        $admin = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000010'),
            email: '  ADMIN@Example.Test ',
            displayName: 'System Admin',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::Admin,
            facilityId: null,
        );

        self::assertSame('admin@example.test', $admin->getEmail());
        self::assertFalse($admin->isSuperAdmin());
        self::assertTrue($admin->isSystemAdmin());
        self::assertNull($admin->getFacilityId());
        self::assertContains('ROLE_ADMIN', $admin->getRoles());
        self::assertContains('ROLE_USER', $admin->getRoles());

        $this->expectException(\InvalidArgumentException::class);

        new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000011'),
            email: 'admin2@example.test',
            displayName: 'Invalid Admin',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::Admin,
            facilityId: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
        );
    }

    public function testCarrierRoleRequiresCarrierIdAndForbidsFacilityId(): void
    {
        $carrierId = CarrierId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000000c001');
        $carrier = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000019'),
            email: 'carrier@example.test',
            displayName: 'Carrier User',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::Carrier,
            carrierId: $carrierId,
        );

        self::assertSame($carrierId->toString(), $carrier->carrierId()?->toString());
        self::assertNull($carrier->getFacilityId());
        self::assertFalse($carrier->isSystemAdmin());

        $this->expectException(\InvalidArgumentException::class);

        new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000020'),
            email: 'carrier-missing@example.test',
            displayName: 'Invalid Carrier',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::Carrier,
        );
    }

    public function testRegionalLeadRoleRequiresCarrierIdAndForbidsFacilityId(): void
    {
        $carrierId = CarrierId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000000c001');
        $regional = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000025'),
            email: 'regional@example.test',
            displayName: 'Regional Lead',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::RegionalLead,
            carrierId: $carrierId,
        );

        self::assertSame($carrierId->toString(), $regional->carrierId()?->toString());
        self::assertNull($regional->getFacilityId());
        self::assertNull($regional->getLinkedStaffId());
        self::assertContains('ROLE_REGIONAL_LEAD', $regional->getRoles());

        $this->expectException(\InvalidArgumentException::class);

        new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000026'),
            email: 'regional-invalid@example.test',
            displayName: 'Invalid Regional',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::RegionalLead,
            facilityId: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            carrierId: $carrierId,
        );
    }

    #[DataProvider('provideFacilityScopedRoles')]
    public function testFacilityScopedRolesRequireFacilityId(UserRole $role): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000012'),
            email: 'scoped@example.test',
            displayName: 'Scoped User',
            passwordHash: '$2y$10$examplehashvalue',
            role: $role,
            facilityId: null,
        );
    }

    /**
     * @return iterable<string, array{0: UserRole}>
     */
    public static function provideFacilityScopedRoles(): iterable
    {
        yield 'leitung' => [UserRole::Leitung];
        yield 'planer' => [UserRole::Planer];
        yield 'mitarbeiter' => [UserRole::Mitarbeiter];
    }

    public function testPlanerAllowedAreasAreDeduplicatedAndOtherRolesClearThem(): void
    {
        $facilityId = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001');
        $area1 = AreaId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000101');
        $area2 = AreaId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000102');

        $planer = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000013'),
            email: 'planer@example.test',
            displayName: 'Planer Eins',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::Planer,
            facilityId: $facilityId,
            allowedAreaIds: [$area1, $area1, $area2],
        );

        self::assertCount(2, $planer->getAllowedAreaIds());
        self::assertSame([$area1->toString(), $area2->toString()], $planer->getAllowedAreaIdStrings());

        $mitarbeiter = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000014'),
            email: 'ma@example.test',
            displayName: 'Mitarbeiter Eins',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityId,
            linkedStaffId: StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000201'),
            allowedAreaIds: [$area1],
        );

        self::assertSame([], $mitarbeiter->getAllowedAreaIds());
        self::assertSame('0194a3b2-c4d5-7e8f-9a0b-000000000201', $mitarbeiter->getLinkedStaffId()?->toString());
    }

    public function testPlanerRejectsForbiddenDelegatedStaffDelete(): void
    {
        $facilityId = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001');

        $this->expectException(\InvalidArgumentException::class);

        new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000022'),
            email: 'planer-bad@example.test',
            displayName: 'Planer Bad Delegation',
            passwordHash: '$2y$10$examplehashvalue',
            role: UserRole::Planer,
            facilityId: $facilityId,
            delegatedPermissions: [Permission::StaffDelete],
        );
    }

    public function testInvalidEmailThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        UserEntity::normalizeEmail('not-an-email');
    }

    public function testSerializationMasksPasswordHash(): void
    {
        $user = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000015'),
            email: 'mask@example.test',
            displayName: 'Mask Test',
            passwordHash: 'secret-raw-hash-value',
            role: UserRole::Admin,
        );

        $serialized = $user->__serialize();
        $key = "\0".UserEntity::class."\0passwordHash";

        self::assertArrayHasKey($key, $serialized);
        self::assertNotSame('secret-raw-hash-value', $serialized[$key]);
    }
}
