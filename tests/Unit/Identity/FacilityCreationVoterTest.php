<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\FacilityCreationVoter;
use App\Identity\Infrastructure\Security\SystemPermissionVoter;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class FacilityCreationVoterTest extends TestCase
{
    #[DataProvider('provideCreationCases')]
    public function testFacilityCreationVoting(
        ?UserEntity $user,
        int $expectedVote,
    ): void {
        $voter = new FacilityCreationVoter();
        $token = $user !== null
            ? new UsernamePasswordToken($user, 'main', $user->getRoles())
            : new NullToken();

        $decision = $voter->vote($token, null, [Permission::FacilityCreate->value]);

        self::assertSame($expectedVote, $decision);
    }

    /**
     * @return iterable<string, array{0: ?UserEntity, 1: int}>
     */
    public static function provideCreationCases(): iterable
    {
        $facilityA = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001');
        $carrierA = CarrierId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000000c001');

        yield 'active superadmin granted' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000009'), 'super@example.test', 'Super', 'hash', UserRole::SuperAdmin),
            VoterInterface::ACCESS_GRANTED,
        ];
        yield 'active admin granted' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000010'), 'admin@example.test', 'Admin', 'hash', UserRole::Admin),
            VoterInterface::ACCESS_GRANTED,
        ];
        yield 'inactive admin denied' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000011'), 'admin-off@example.test', 'Admin Off', 'hash', UserRole::Admin, isActive: false),
            VoterInterface::ACCESS_DENIED,
        ];
        yield 'carrier denied' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000015'), 'carrier@example.test', 'Carrier', 'hash', UserRole::Carrier, carrierId: $carrierA),
            VoterInterface::ACCESS_DENIED,
        ];
        yield 'leitung denied' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000012'), 'leitung@example.test', 'Leitung', 'hash', UserRole::Leitung, $facilityA),
            VoterInterface::ACCESS_DENIED,
        ];
        yield 'planer denied' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000013'), 'planer@example.test', 'Planer', 'hash', UserRole::Planer, $facilityA),
            VoterInterface::ACCESS_DENIED,
        ];
        yield 'mitarbeiter denied' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000014'), 'ma@example.test', 'MA', 'hash', UserRole::Mitarbeiter, $facilityA),
            VoterInterface::ACCESS_DENIED,
        ];
        yield 'anonymous denied' => [
            null,
            VoterInterface::ACCESS_DENIED,
        ];
    }

    public function testSystemPermissionVoterSeparatesSuperAdminAndAdmin(): void
    {
        $voter = new SystemPermissionVoter();
        $superAdmin = new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000020'), 'super@example.test', 'Super', 'hash', UserRole::SuperAdmin);
        $admin = new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000021'), 'admin@example.test', 'Admin', 'hash', UserRole::Admin);

        $superToken = new UsernamePasswordToken($superAdmin, 'main', $superAdmin->getRoles());
        $adminToken = new UsernamePasswordToken($admin, 'main', $admin->getRoles());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($superToken, null, [Permission::SystemManageSuperAdmins->value]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($superToken, null, [Permission::SystemManagePermissionGroups->value]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($superToken, null, [Permission::SystemViewAuditLog->value]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($superToken, null, [Permission::CarrierManage->value]));

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($adminToken, null, [Permission::SystemManageSuperAdmins->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($adminToken, null, [Permission::SystemManagePermissionGroups->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($adminToken, null, [Permission::SystemViewAuditLog->value]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($adminToken, null, [Permission::CarrierManage->value]));
    }

    public function testAbstainsOnUnsupportedAttributeOrSubject(): void
    {
        $voter = new FacilityCreationVoter();
        $token = new NullToken();

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['SOME_OTHER_ATTRIBUTE']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new \stdClass(), [Permission::FacilityCreate->value]));
    }
}
