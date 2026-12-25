<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\FacilityAccessVoter;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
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
    private const string CARRIER_A = '0194a3b2-c4d5-7e8f-9a0b-00000000c001';
    private const string CARRIER_B = '0194a3b2-c4d5-7e8f-9a0b-00000000c002';
    private const string FACILITY_A = '0194a3b2-c4d5-7e8f-9a0b-000000000001';
    private const string FACILITY_B = '0194a3b2-c4d5-7e8f-9a0b-000000000002';
    private const string FACILITY_STANDALONE = '0194a3b2-c4d5-7e8f-9a0b-000000000003';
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
     * Exhaustive matrix across all 6 roles, Carrier ownership vs foreign/standalone denial,
     * Carrier default read-only vs Admin-granted write permissions, Planer default vs delegated
     * StaffCreate/StaffEdit and area restrictions, Mitarbeiter own vs foreign records,
     * custom PermissionGroup overrides, inactive accounts, and anonymous tokens.
     *
     * @return iterable<string, array{0: ?UserEntity, 1: string, 2: FacilityAccessSubject, 3: int}>
     */
    public static function providePermissionMatrix(): iterable
    {
        $carrierA = CarrierId::fromString(self::CARRIER_A);
        $carrierB = CarrierId::fromString(self::CARRIER_B);
        $facilityA = FacilityId::fromString(self::FACILITY_A);
        $facilityB = FacilityId::fromString(self::FACILITY_B);
        $facilityStandalone = FacilityId::fromString(self::FACILITY_STANDALONE);
        $area1 = AreaId::fromString(self::AREA_1);
        $area2 = AreaId::fromString(self::AREA_2);
        $staffOwn = StaffId::fromString(self::STAFF_OWN);
        $staffOther = StaffId::fromString(self::STAFF_OTHER);

        $superAdmin = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001000'),
            email: 'superadmin@example.test',
            displayName: 'Superadmin',
            passwordHash: 'hash',
            role: UserRole::SuperAdmin,
        );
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
        $carrierReadOnlyA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001009'),
            email: 'carrier-ro-a@example.test',
            displayName: 'Carrier A ReadOnly',
            passwordHash: 'hash',
            role: UserRole::Carrier,
            carrierId: $carrierA,
        );
        $carrierWriteA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001010'),
            email: 'carrier-rw-a@example.test',
            displayName: 'Carrier A Write',
            passwordHash: 'hash',
            role: UserRole::Carrier,
            carrierId: $carrierA,
            delegatedPermissions: [
                Permission::FacilityManageSettings,
                Permission::StaffEdit,
                Permission::StaffDelete,
                Permission::ScheduleEdit,
                Permission::ReportRunYearRollover,
                Permission::TimeTrackingEditRetroactive,
                Permission::AbsenceRequestManage,
                Permission::OvertimeCreditManage,
            ],
        );
        $leitungA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001003'),
            email: 'leitung-a@example.test',
            displayName: 'Leitung A',
            passwordHash: 'hash',
            role: UserRole::Leitung,
            facilityId: $facilityA,
            linkedStaffId: $staffOwn,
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
        $planerWithStaffDelegationA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001011'),
            email: 'planer-staff-a@example.test',
            displayName: 'Planer Staff A',
            passwordHash: 'hash',
            role: UserRole::Planer,
            facilityId: $facilityA,
            allowedAreaIds: [$area1],
            delegatedPermissions: [
                Permission::StaffCreate,
                Permission::StaffEdit,
                Permission::TimeTrackingEditRetroactive,
            ],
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

        // Custom PermissionGroup restricting a Leitung (no storage mode switch, no staff delete)
        $restrictedLeitungGroup = new PermissionGroupEntity(
            id: '0194a3b2-c4d5-7e8f-9a0b-000000009001',
            code: 'leitung_restricted',
            name: 'Leitung ohne Loeschrecht',
            description: 'Custom group test',
            targetRole: UserRole::Leitung,
            permissions: [
                Permission::FacilityView,
                Permission::FacilityManageSettings,
                Permission::StaffViewPlanningData,
                Permission::StaffViewSensitiveData,
                Permission::StaffCreate,
                Permission::StaffEdit,
                Permission::ScheduleViewPublic,
                Permission::ScheduleViewSensitive,
                Permission::ScheduleEdit,
                Permission::ReportViewAnnual,
            ],
        );
        $leitungRestrictedA = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001012'),
            email: 'leitung-restricted@example.test',
            displayName: 'Leitung Restricted',
            passwordHash: 'hash',
            role: UserRole::Leitung,
            facilityId: $facilityA,
            permissionGroup: $restrictedLeitungGroup,
        );

        $subjectFacilityA = FacilityAccessSubject::forFacility($facilityA, $carrierA);
        $subjectFacilityB = FacilityAccessSubject::forFacility($facilityB, $carrierB);
        $subjectStandalone = FacilityAccessSubject::forFacility($facilityStandalone, null);
        $subjectArea1A = FacilityAccessSubject::forArea($facilityA, $area1, $carrierA);
        $subjectArea2A = FacilityAccessSubject::forArea($facilityA, $area2, $carrierA);
        $subjectArea1B = FacilityAccessSubject::forArea($facilityB, $area1, $carrierB);
        $subjectOwnStaffA = FacilityAccessSubject::forEmployee($facilityA, $staffOwn, $area1, $carrierA);
        $subjectOtherStaffA = FacilityAccessSubject::forEmployee($facilityA, $staffOther, $area1, $carrierA);
        $subjectOwnStaffB = FacilityAccessSubject::forEmployee($facilityB, $staffOwn, $area1, $carrierB);

        $allFacilityPerms = Permission::facilityScopedPermissions();

        // 1. SuperAdmin & Admin: granted all facility-scoped permissions across all facilities (except own-staff permissions without linkedStaffId)
        $requiresLinkedStaff = [Permission::TimeTrackingClockOwn, Permission::AbsenceRequestSubmitOwn, Permission::DayEventSubmitOwn];
        foreach ($allFacilityPerms as $perm) {
            $subjectA = $perm === Permission::EmployeeViewOwnRecords ? $subjectOwnStaffA : $subjectArea1A;
            $subjectB = $perm === Permission::EmployeeViewOwnRecords ? $subjectOwnStaffB : $subjectArea1B;
            $expected = in_array($perm, $requiresLinkedStaff, true) ? VoterInterface::ACCESS_DENIED : VoterInterface::ACCESS_GRANTED;
            yield 'superadmin facility A: '.$perm->value => [$superAdmin, $perm->value, $subjectA, $expected];
            yield 'superadmin facility B: '.$perm->value => [$superAdmin, $perm->value, $subjectB, $expected];
            yield 'admin facility A: '.$perm->value => [$admin, $perm->value, $subjectA, $expected];
            yield 'admin facility B: '.$perm->value => [$admin, $perm->value, $subjectB, $expected];
            yield 'inactive admin denied: '.$perm->value => [$inactiveAdmin, $perm->value, $subjectA, VoterInterface::ACCESS_DENIED];
            yield 'anonymous denied: '.$perm->value => [null, $perm->value, $subjectA, VoterInterface::ACCESS_DENIED];
        }
        yield 'admin employee records without staffId denied' => [$admin, Permission::EmployeeViewOwnRecords->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];

        // 2. Carrier A (default read-only + facility mail settings + export + account/staff create)
        $carrierDefaultGranted = [
            Permission::FacilityView,
            Permission::FacilityManageMailSettings,
            Permission::FacilityExportData,
            Permission::AccountManageLeitung,
            Permission::AccountManageFacilityUsers,
            Permission::StaffViewPlanningData,
            Permission::StaffViewSensitiveData,
            Permission::StaffCreate,
            Permission::ScheduleViewPublic,
            Permission::ScheduleViewSensitive,
            Permission::EmployeeViewOwnRecords, // via ScheduleViewSensitive when staffId is provided
            Permission::ReportViewAnnual,
            Permission::TimeTrackingViewAll,
        ];
        foreach ($allFacilityPerms as $perm) {
            $subjectA = $perm === Permission::EmployeeViewOwnRecords ? $subjectOtherStaffA : $subjectArea1A;
            $subjectB = $perm === Permission::EmployeeViewOwnRecords ? $subjectOwnStaffB : $subjectArea1B;
            $expected = in_array($perm, $carrierDefaultGranted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
            yield 'carrier RO A own facility: '.$perm->value => [$carrierReadOnlyA, $perm->value, $subjectA, $expected];
            yield 'carrier RO A foreign carrier B denied: '.$perm->value => [$carrierReadOnlyA, $perm->value, $subjectB, VoterInterface::ACCESS_DENIED];
            yield 'carrier RO A standalone denied: '.$perm->value => [$carrierReadOnlyA, $perm->value, $subjectStandalone, VoterInterface::ACCESS_DENIED];
        }

        // 3. Carrier A with Admin-granted write permissions
        foreach ($allFacilityPerms as $perm) {
            $subjectA = $perm === Permission::EmployeeViewOwnRecords ? $subjectOtherStaffA : $subjectArea1A;
            $subjectB = $perm === Permission::EmployeeViewOwnRecords ? $subjectOwnStaffB : $subjectArea1B;
            $expected = in_array($perm, $requiresLinkedStaff, true) ? VoterInterface::ACCESS_DENIED : VoterInterface::ACCESS_GRANTED;
            yield 'carrier RW A own facility: '.$perm->value => [$carrierWriteA, $perm->value, $subjectA, $expected];
            yield 'carrier RW A foreign carrier B denied: '.$perm->value => [$carrierWriteA, $perm->value, $subjectB, VoterInterface::ACCESS_DENIED];
            yield 'carrier RW A standalone denied: '.$perm->value => [$carrierWriteA, $perm->value, $subjectStandalone, VoterInterface::ACCESS_DENIED];
        }

        // 4. Leitung A (full facility permissions except AccountManageLeitung, opt-in FacilityManageMailSettings and opt-in FacilityExportData)
        foreach ($allFacilityPerms as $perm) {
            $subjectA = $perm === Permission::EmployeeViewOwnRecords ? $subjectOtherStaffA : $subjectArea1A;
            $subjectB = $perm === Permission::EmployeeViewOwnRecords ? $subjectOwnStaffB : $subjectArea1B;
            $expected = in_array($perm, [Permission::AccountManageLeitung, Permission::FacilityManageMailSettings, Permission::FacilityExportData], true)
                ? VoterInterface::ACCESS_DENIED
                : VoterInterface::ACCESS_GRANTED;
            yield 'leitung A own facility: '.$perm->value => [$leitungA, $perm->value, $subjectA, $expected];
            yield 'leitung A foreign facility B denied: '.$perm->value => [$leitungA, $perm->value, $subjectB, VoterInterface::ACCESS_DENIED];
            yield 'inactive leitung A denied: '.$perm->value => [$inactiveLeitungA, $perm->value, $subjectA, VoterInterface::ACCESS_DENIED];
        }
        yield 'leitung A employee records without staffId denied' => [$leitungA, Permission::EmployeeViewOwnRecords->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];

        // 5. Custom PermissionGroup override on Leitung
        yield 'restricted leitung can edit staff' => [$leitungRestrictedA, Permission::StaffEdit->value, $subjectFacilityA, VoterInterface::ACCESS_GRANTED];
        yield 'restricted leitung denied staff delete' => [$leitungRestrictedA, Permission::StaffDelete->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'restricted leitung denied export data' => [$leitungRestrictedA, Permission::FacilityExportData->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'restricted leitung denied year rollover' => [$leitungRestrictedA, Permission::ReportRunYearRollover->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];

        // 6. Planer A (default unrestricted areas, no linkedStaffId so TimeTrackingClockOwn denied)
        $planerGranted = [
            Permission::FacilityView,
            Permission::StaffViewPlanningData,
            Permission::ScheduleEdit,
            Permission::ScheduleViewPublic,
            Permission::TimeTrackingViewAll,
        ];
        foreach ($allFacilityPerms as $perm) {
            $subjectA = $perm === Permission::EmployeeViewOwnRecords ? $subjectOwnStaffA : $subjectFacilityA;
            $subjectB = $perm === Permission::EmployeeViewOwnRecords ? $subjectOwnStaffB : $subjectFacilityB;
            $expected = in_array($perm, $planerGranted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
            yield 'planer unrestricted A own facility: '.$perm->value => [$planerUnrestrictedA, $perm->value, $subjectA, $expected];
            yield 'planer unrestricted A foreign facility B denied: '.$perm->value => [$planerUnrestrictedA, $perm->value, $subjectB, VoterInterface::ACCESS_DENIED];
        }
        yield 'planer unrestricted A can edit area 2' => [$planerUnrestrictedA, Permission::ScheduleEdit->value, $subjectArea2A, VoterInterface::ACCESS_GRANTED];

        // 7. Planer A (area-restricted to Area 1)
        yield 'planer area1 A can edit allowed area 1' => [$planerArea1A, Permission::ScheduleEdit->value, $subjectArea1A, VoterInterface::ACCESS_GRANTED];
        yield 'planer area1 A cannot edit foreign area 2' => [$planerArea1A, Permission::ScheduleEdit->value, $subjectArea2A, VoterInterface::ACCESS_DENIED];
        yield 'planer area1 A cannot edit unspecified area' => [$planerArea1A, Permission::ScheduleEdit->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'planer area1 A cannot edit area 1 in foreign facility B' => [$planerArea1A, Permission::ScheduleEdit->value, $subjectArea1B, VoterInterface::ACCESS_DENIED];

        // 8. Planer A with delegated StaffCreate + StaffEdit + TimeTrackingEditRetroactive (NEVER StaffDelete!)
        yield 'planer delegated can create staff' => [$planerWithStaffDelegationA, Permission::StaffCreate->value, $subjectFacilityA, VoterInterface::ACCESS_GRANTED];
        yield 'planer delegated can edit staff' => [$planerWithStaffDelegationA, Permission::StaffEdit->value, $subjectFacilityA, VoterInterface::ACCESS_GRANTED];
        yield 'planer delegated can edit retroactive in allowed area 1' => [$planerWithStaffDelegationA, Permission::TimeTrackingEditRetroactive->value, $subjectArea1A, VoterInterface::ACCESS_GRANTED];
        yield 'planer delegated denied retroactive in foreign area 2' => [$planerWithStaffDelegationA, Permission::TimeTrackingEditRetroactive->value, $subjectArea2A, VoterInterface::ACCESS_DENIED];
        yield 'planer delegated STILL denied staff delete' => [$planerWithStaffDelegationA, Permission::StaffDelete->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'planer delegated STILL denied sensitive staff view' => [$planerWithStaffDelegationA, Permission::StaffViewSensitiveData->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'planer delegated denied foreign facility B create staff' => [$planerWithStaffDelegationA, Permission::StaffCreate->value, $subjectFacilityB, VoterInterface::ACCESS_DENIED];

        // 9. Mitarbeiter A (linked to STAFF_OWN)
        foreach ($allFacilityPerms as $perm) {
            if ($perm === Permission::EmployeeViewOwnRecords) {
                continue;
            }
            $expected = in_array(
                $perm,
                [
                    Permission::FacilityView,
                    Permission::ScheduleViewPublic,
                    Permission::TimeTrackingClockOwn,
                    Permission::AbsenceRequestSubmitOwn,
                    Permission::DayEventSubmitOwn,
                ],
                true,
            )
                ? VoterInterface::ACCESS_GRANTED
                : VoterInterface::ACCESS_DENIED;
            yield 'mitarbeiter A own facility: '.$perm->value => [$mitarbeiterA, $perm->value, $subjectArea1A, $expected];
            yield 'mitarbeiter A foreign facility B denied: '.$perm->value => [$mitarbeiterA, $perm->value, $subjectArea1B, VoterInterface::ACCESS_DENIED];
        }
        yield 'mitarbeiter A own staff record granted' => [$mitarbeiterA, Permission::EmployeeViewOwnRecords->value, $subjectOwnStaffA, VoterInterface::ACCESS_GRANTED];
        yield 'mitarbeiter A other staff record denied' => [$mitarbeiterA, Permission::EmployeeViewOwnRecords->value, $subjectOtherStaffA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter A own staffId in foreign facility B denied' => [$mitarbeiterA, Permission::EmployeeViewOwnRecords->value, $subjectOwnStaffB, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter A missing staffId denied' => [$mitarbeiterA, Permission::EmployeeViewOwnRecords->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter unlinked A denied own records' => [$mitarbeiterUnlinkedA, Permission::EmployeeViewOwnRecords->value, $subjectOwnStaffA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter unlinked A denied clock own' => [$mitarbeiterUnlinkedA, Permission::TimeTrackingClockOwn->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter A denied clock own for other staffId' => [$mitarbeiterA, Permission::TimeTrackingClockOwn->value, $subjectOtherStaffA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter unlinked A denied submit own absence' => [$mitarbeiterUnlinkedA, Permission::AbsenceRequestSubmitOwn->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter A denied submit own absence for other staffId' => [$mitarbeiterA, Permission::AbsenceRequestSubmitOwn->value, $subjectOtherStaffA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter unlinked A denied submit own day event' => [$mitarbeiterUnlinkedA, Permission::DayEventSubmitOwn->value, $subjectFacilityA, VoterInterface::ACCESS_DENIED];
        yield 'mitarbeiter A denied submit own day event for other staffId' => [$mitarbeiterA, Permission::DayEventSubmitOwn->value, $subjectOtherStaffA, VoterInterface::ACCESS_DENIED];
    }

    public function testAbstainsOnUnsupportedAttributeOrSubject(): void
    {
        $voter = new FacilityAccessVoter();
        $token = new NullToken();
        $subject = FacilityAccessSubject::forFacility(FacilityId::fromString(self::FACILITY_A));

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $subject, ['UNKNOWN_PERMISSION']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $subject, [Permission::FacilityCreate->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new \stdClass(), [Permission::FacilityManageSettings->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [Permission::FacilityManageSettings->value]));
    }

    public function testRegionalLeadScopedToAssignedFacilitiesAndDelegatableMail(): void
    {
        $carrierA = CarrierId::fromString(self::CARRIER_A);
        $carrierB = CarrierId::fromString(self::CARRIER_B);
        $facilityAssigned = FacilityId::fromString(self::FACILITY_A);
        $facilityUnassignedSameCarrier = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000099');
        $facilityForeignCarrier = FacilityId::fromString(self::FACILITY_B);

        $regionalDefault = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001050'),
            email: 'regional-default@example.test',
            displayName: 'Regional Default',
            passwordHash: 'hash',
            role: UserRole::RegionalLead,
            carrierId: $carrierA,
        );
        $regionalWithMail = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000001051'),
            email: 'regional-mail@example.test',
            displayName: 'Regional Mail',
            passwordHash: 'hash',
            role: UserRole::RegionalLead,
            carrierId: $carrierA,
            delegatedPermissions: [Permission::FacilityManageMailSettings],
        );

        $lookup = new readonly class($facilityAssigned) implements RegionalLeadScopeLookupInterface {
            public function __construct(private FacilityId $assigned)
            {
            }

            public function findAssignedFacilityIds(UserId $userId): array
            {
                return [$this->assigned];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                return $facilityId->equals($this->assigned);
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                return [];
            }
        };

        $voter = new FacilityAccessVoter(regionalLeadScopeLookup: $lookup);
        $failClosedVoter = new FacilityAccessVoter();

        $subjectAssigned = FacilityAccessSubject::forFacility($facilityAssigned, $carrierA);
        $subjectUnassignedSameCarrier = FacilityAccessSubject::forFacility($facilityUnassignedSameCarrier, $carrierA);
        $subjectForeignCarrier = FacilityAccessSubject::forFacility($facilityForeignCarrier, $carrierB);

        $defaultToken = new UsernamePasswordToken($regionalDefault, 'main', $regionalDefault->getRoles());
        $mailToken = new UsernamePasswordToken($regionalWithMail, 'main', $regionalWithMail->getRoles());

        // Assigned facility: operational/management ON, mail settings OFF by default
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($defaultToken, $subjectAssigned, [Permission::FacilityView->value]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($defaultToken, $subjectAssigned, [Permission::FacilityManageSettings->value]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($defaultToken, $subjectAssigned, [Permission::ScheduleEdit->value]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($defaultToken, $subjectAssigned, [Permission::AccountManageLeitung->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($defaultToken, $subjectAssigned, [Permission::FacilityManageMailSettings->value]));

        // Delegated mail settings ON for assigned facility, still DENIED on unassigned same-carrier & foreign carrier
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($mailToken, $subjectAssigned, [Permission::FacilityManageMailSettings->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($mailToken, $subjectUnassignedSameCarrier, [Permission::FacilityManageMailSettings->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($defaultToken, $subjectUnassignedSameCarrier, [Permission::FacilityView->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($defaultToken, $subjectForeignCarrier, [Permission::FacilityView->value]));

        // Fail-closed when lookup is null
        self::assertSame(VoterInterface::ACCESS_DENIED, $failClosedVoter->vote($defaultToken, $subjectAssigned, [Permission::FacilityView->value]));
    }
}
