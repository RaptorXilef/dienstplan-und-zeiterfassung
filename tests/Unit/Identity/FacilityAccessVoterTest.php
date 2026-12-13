<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\FacilityAccessVoter;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class FacilityAccessVoterTest extends TestCase
{
    private const string FACILITY_A = '0194a3b2-c4d5-7e8f-9a0b-000000000001';
    private const string FACILITY_B = '0194a3b2-c4d5-7e8f-9a0b-000000000002';
    private const string AREA_1 = '0194a3b2-c4d5-7e8f-9a0b-000000000101';
    private const string AREA_2 = '0194a3b2-c4d5-7e8f-9a0b-000000000102';
    private const string STAFF_OWN = '0194a3b2-c4d5-7e8f-9a0b-000000000201';
    private const string STAFF_OTHER = '0194a3b2-c4d5-7e8f-9a0b-000000000202';

    #[DataProvider('providePermissionMatrix')]
    public function testVoterMatrix(
        ?UserEntity $actor,
        string $permission,
        FacilityAccessSubject $subject,
        int $expectedVote,
    ): void {
        $voter = new FacilityAccessVoter();
        $token = $actor !== null
            ? new UsernamePasswordToken($actor, 'main', $actor->getRoles())
            : new NullToken();

        $actualVote = $voter->vote($token, $subject, [$permission]);

        self::assertSame($expectedVote, $actualVote);
    }

    /**
     * Exhaustive matrix across all 4 roles, Planer area restrictions, Mitarbeiter own vs foreign records,
     * inactive accounts, anonymous tokens, and cross-tenant isolation (Facility A -> Facility B).
     *
     * @return iterable<string, array{0: ?UserEntity, 1: string, 2: FacilityAccessSubject, 3: int}>
     */
    public static function providePermissionMatrix(): iterable
    {
        $facilityA = FacilityId::fromString(self::FACILITY_A);
        $facilityB = FacilityId::fromString(self::FACILITY_B);
        $area1 = AreaId::fromString(self::AREA_1);
        $area2 = AreaId::fromString(self::AREA_2);
        $staffOwn = StaffId::fromString(self::STAFF_OWN);
        $staffOther = StaffId::fromString(self::STAFF_OTHER);

        $admin = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001001'),
            email: 'admin@example.test',
            displayName: 'System Admin',
            passwordHash: 'hash',
            role: UserRole::Admin,
        );
        $inactiveAdmin = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001002'),
            email: 'admin-inactive@example.test',
            displayName: 'Inactive Admin',
            passwordHash: 'hash',
            role: UserRole::Admin,
            isActive: false,
        );
        $leitungA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001003'),
            email: 'leitung-a@example.test',
            displayName: 'Leitung A',
            passwordHash: 'hash',
            role: UserRole::Leitung,
            facilityId: $facilityA,
        );
        $inactiveLeitungA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001004'),
            email: 'leitung-a-off@example.test',
            displayName: 'Leitung A Off',
            passwordHash: 'hash',
            role: UserRole::Leitung,
            facilityId: $facilityA,
            isActive: false,
        );
        $planerUnrestrictedA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001005'),
            email: 'planer-all-a@example.test',
            displayName: 'Planer All A',
            passwordHash: 'hash',
            role: UserRole::Planer,
            facilityId: $facilityA,
            allowedAreaIds: [],
        );
        $planerArea1A = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001006'),
            email: 'planer-area1-a@example.test',
            displayName: 'Planer Area 1 A',
            passwordHash: 'hash',
            role: UserRole::Planer,
            facilityId: $facilityA,
            allowedAreaIds: [$area1],
        );
        $mitarbeiterA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001007'),
            email: 'ma-a@example.test',
            displayName: 'Mitarbeiter A',
            passwordHash: 'hash',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA,
            linkedStaffId: $staffOwn,
        );
        $mitarbeiterUnlinkedA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001008'),
            email: 'ma-unlinked-a@example.test',
            displayName: 'Mitarbeiter Unlinked A',
            passwordHash: 'hash',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA,
            linkedStaffId: null,
        );

        $subjectFacilityA = FacilityAccessSubject::forFacility($facilityA);
        $subjectFacilityB = FacilityAccessSubject::forFacility($facilityB);
        $subjectArea1A = FacilityAccessSubject::forArea($facilityA, $area1);
        $subjectArea2A = FacilityAccessSubject::forArea($facilityA, $area2);
        $subjectArea1B = FacilityAccessSubject::forArea($facilityB, $area1);
        $subjectOwnStaffA = FacilityAccessSubject::forEmployee($facilityA, $staffOwn, $area1);
        $subjectOtherStaffA = FacilityAccessSubject::forEmployee($facilityA, $staffOther, $area1);
        $subjectOwnStaffB = FacilityAccessSubject::forEmployee($facilityB, $staffOwn, $area1);

        $allPermissions = Permission::facilityScopedPermissions();

        // 1. Active Admin: granted everywhere (except EMPLOYEE_VIEW_OWN_RECORDS without staffId)
        foreach ($allPermissions as $permission) {
            $subjectA = $permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS ? $subjectOwnStaffA : $subjectArea1A;
            $subjectB = $permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS ? $subjectOwnStaffB : $subjectArea1B;
            yield 'admin facility A: '.$permission => [$admin, $permission, $subjectA, VoterInterface::ACCESS_GRANTED];
            yield 'admin facility B: '.$permission => [$admin, $permission, $subjectB, VoterInterface::ACCESS_GRANTED];
            yield 'inactive admin denied: '.$permission => [$inactiveAdmin, $permission, $subjectA, VoterInterface::ACCESS_DENIED];
            yield 'anonymous denied: '.$permission => [null, $permission, $subjectA, VoterInterface::ACCESS_DENIED];
        }
        yield 'admin employee records without staffId denied' => [$admin, Permission::EMPLOYEE_VIEW_OWN_RECORDS, $subjectFacilityA, VoterInterface::ACCESS_DENIED];

        // 2. Leitung A: full access to Facility A, ZERO access to Facility B
        foreach ($allPermissions as $permission) {
            $subjectA = $permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS ? $subjectOtherStaffA : $subjectArea1A;
            $subjectB = $permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS ? $subjectOwnStaffB : $subjectArea1B;
            yield 'leitung A own facility: '.$permission => [$leitungA, $permission, $subjectA, VoterInterface::ACCESS_GRANTED];
            yield 'leitung A foreign facility B denied: '.$permission => [$leitungA, $permission, $subjectB, VoterInterface::ACCESS_DENIED];
            yield 'inactive leitung A denied: '.$permission => [$inactiveLeitungA, $permission, $subjectA, VoterInterface::ACCESS_DENIED];
        }
        yield 'leitung A employee records without staffId denied' => [$leitungA, Permission::EMPLOYEE_VIEW_OWN_RECORDS, $subjectFacilityA, VoterInterface::ACCESS_DENIED];

        // 3. Planer A (unrestricted areas)
        $planerGranted = [
            Permission::STAFF_VIEW_PLANNING_DATA,
            Permission::SCHEDULE_EDIT,
            Permission::SCHEDULE_VIEW_PUBLIC,
        ];
        foreach ($allPermissions as $permission) {
            $subjectA = $permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS ? $subjectOwnStaffA : $subjectFacilityA;
            $subjectB = $permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS ? $subjectOwnStaffB : $subjectFacilityB;
            $expected = in_array($permission, $planerGranted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
            yield 'planer unrestricted A own facility: '.$permission => [$planerUnrestrictedA, $permission, $subjectA, $expected];
            yield 'planer unrestricted A foreign facility B denied: '.$permission => [$planerUnrestrictedA, $permission, $subjectB, VoterInterface::ACCESS_DENIED];
        }
        yield 'planer unrestricted A can edit area 2' => [$planerUnrestrictedA, Permission::SCHEDULE_EDIT, $subjectArea2A, VoterInterface::ACCESS_GRANTED];

        // 4. Planer A (restricted to Area 1)
        foreach ($allPermissions as $permission) {
            if ($permission === Permission::SCHEDULE_EDIT) {
                continue;
            }
            $subjectA = $permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS ? $subjectOwnStaffA : $subjectArea1A;
            $expected = in_array($permission, $planerGranted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
            yield 'planer area1 A own facility: '.$permission => [$planerArea1A, $permission, $subjectA, $expected];
        }
        yield 'planer area1 A can edit allowed area 1' => [$planerArea1A, Permission::SCHEDULE_EDIT, $subjectArea1A, VoterInterface::ACCESS_GRANTED];
        yield 'planer area1 A cannot edit foreign area 2' => [$planerArea1A, Permission::SCHEDULE_EDIT, $subjectArea2A, VoterInterface::ACCESS_DENIED];
        yield 'planer area1 A cannot edit unspecified area' => [$planerArea1A, Permission::SCHEDULE_EDIT, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'planer area1 A cannot edit area 1 in foreign facility B' => [$planerArea1A, Permission::SCHEDULE_EDIT, $subjectArea1B, VoterInterface::ACCESS_DENIED];

        // 5. Mitarbeiter A (linked to STAFF_OWN)
        foreach ($allPermissions as $permission) {
            if ($permission === Permission::EMPLOYEE_VIEW_OWN_RECORDS) {
                continue;
            }
            $expected = $permission === Permission::SCHEDULE_VIEW_PUBLIC ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
            yield 'mitarbeiter A own facility: '.$permission => [$mitarbeiterA, $permission, $subjectArea1A, $expected];
            yield 'mitarbeiter A foreign facility B denied: '.$permission => [$mitarbeiterA, $permission, $subjectArea1B, VoterInterface::ACCESS_DENIED];
        }
        yield 'mitarbeiter A own staff record granted' => [$mitarbeiterA, Permission::EMPLOYEE_VIEW_OWN_RECORDS, $subjectOwnStaffA, VoterInterface::ACCESS_GRANTED];
        yield 'mitarbeiter A other staff record denied' => [$mitarbeiterA, Permission::EMPLOYEE_VIEW_OWN_RECORDS, $subjectOtherStaffA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter A own staffId in foreign facility B denied' => [$mitarbeiterA, Permission::EMPLOYEE_VIEW_OWN_RECORDS, $subjectOwnStaffB, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter A missing staffId denied' => [$mitarbeiterA, Permission::EMPLOYEE_VIEW_OWN_RECORDS, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter unlinked A denied own records' => [$mitarbeiterUnlinkedA, Permission::EMPLOYEE_VIEW_OWN_RECORDS, $subjectOwnStaffA, VoterInterface::ACCESS_DENIED];
    }

    public function testAbstainsOnUnsupportedAttributeOrSubject(): void
    {
        $voter = new FacilityAccessVoter();
        $token = new NullToken();
        $subject = FacilityAccessSubject::forFacility(FacilityId::fromString(self::FACILITY_A));

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $subject, ['UNKNOWN_PERMISSION']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new \stdClass(), [Permission::FACILITY_MANAGE_SETTINGS]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [Permission::FACILITY_MANAGE_SETTINGS]));
    }
}
