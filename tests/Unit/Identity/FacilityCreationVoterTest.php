<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\FacilityCreationVoter;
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

        $decision = $voter->vote($token, null, [Permission::FACILITY_CREATE]);

        self::assertSame($expectedVote, $decision);
    }

    /**
     * @return iterable<string, array{0: ?UserEntity, 1: int}>
     */
    public static function provideCreationCases(): iterable
    {
        $facilityA = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001');

        yield 'active admin granted' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000010'), 'admin@example.test', 'Admin', 'hash', UserRole::Admin),
            VoterInterface::ACCESS_GRANTED,
        ];
        yield 'inactive admin denied' => [
            new UserEntity(UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000011'), 'admin-off@example.test', 'Admin Off', 'hash', UserRole::Admin, isActive: false),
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

    public function testAbstainsOnUnsupportedAttributeOrSubject(): void
    {
        $voter = new FacilityCreationVoter();
        $token = new NullToken();

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['SOME_OTHER_ATTRIBUTE']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new \stdClass(), [Permission::FACILITY_CREATE]));
    }
}
