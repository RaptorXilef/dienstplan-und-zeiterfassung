<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class StaffAccessControlTest extends DatabaseWebTestCase
{
    public function testMitarbeiterGets403OnStaffAndWorkspaceRoutes(): void
    {
        $facility = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $mitarbeiter = $this->createUser(
            email: 'ma-access@example.test',
            displayName: 'Mitarbeiter Alpha',
            plainPassword: 'PasswordAlpha123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $this->client->loginUser($mitarbeiter);

        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/workspace/switch-to-file-zip', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/workspace/switch-to-database', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testPlanerSeesPlanningStaffWithoutSensitiveBalancesAndCannotMutateOrSwitchMode(): void
    {
        $facility = $this->createFacility('Kita Planer', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Jordan Planungskraft',
            personnelNumber: 'SECRET-PN-9876',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 7.25,
            overtimeCarryoverMinutes: 495,
            azvDays: 3.5,
            regenerationDays: 2.0,
        ));

        $planer = $this->createUser(
            email: 'planer-access@example.test',
            displayName: 'Dienstplaner Alpha',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );

        $this->client->loginUser($planer);

        // Planer CAN view planning staff list
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Jordan Planungskraft');
        self::assertSelectorTextContains('body', '38,5 h');

        // Planer MUST NOT see sensitive HR balances or personnel number
        self::assertSelectorTextNotContains('body', 'SECRET-PN-9876');
        self::assertSelectorTextNotContains('body', '7,25');
        self::assertSelectorTextNotContains('body', '+8:15 h');
        self::assertSelectorTextNotContains('body', 'Urlaub / Rest');

        // Planer gets 403 on create / edit / toggle / delete / mode switch
        $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/toggle-active', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/delete', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/workspace/switch-to-file-zip', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/workspace/switch-to-database', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testLeitungIsStrictlyIsolatedBetweenFacilities(): void
    {
        $facilityA = $this->createFacility('Kita A', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Kita B', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        $leitungA = $this->createUser(
            email: 'leitung-iso-a@example.test',
            displayName: 'Leitung A',
            plainPassword: 'PasswordLeitung123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );

        $this->client->loginUser($leitungA);

        // Allowed on own Facility A
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();

        // Denied (403) on Facility B
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/workspace/switch-to-file-zip', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
