<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class PlanerDelegatedStaffPermissionsTest extends DatabaseWebTestCase
{
    public function testPlanerGetsCreateAndEditOnlyWhenDelegatedByLeitungAndNeverGetsDelete(): void
    {
        $facility = $this->createFacility('Kita Delegation', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Bestand',
            weeklyWorkDays: 5,
            weeklyHours: 38.0,
        ));

        $leitung = $this->createUser(
            email: 'leitung-del@example.test',
            displayName: 'Leitung Delegation',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $planer = $this->createUser(
            email: 'planer-del@example.test',
            displayName: 'Planer Delegation',
            plainPassword: 'PlanerPassword123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );

        // 1. Planer without delegated permissions gets 403 on create, edit, toggle-active, and delete
        $this->client->loginUser($planer);

        $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/delete', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. Leitung attempts to forge staff.delete delegation -> must receive 403
        $this->client->loginUser($leitung);

        $crawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $planer->getIdString()));
        self::assertResponseIsSuccessful();
        $editToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $planer->getIdString()), [
            '_token' => $editToken,
            'display_name' => 'Planer Delegation',
            'role' => UserRole::Planer->value,
            'facility_id' => $facility->getIdString(),
            'delegated_permissions' => [Permission::StaffDelete->value],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Leitung legally delegates StaffCreate + StaffEdit to Planer
        $crawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $planer->getIdString()));
        self::assertResponseIsSuccessful();
        $editToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $planer->getIdString()), [
            '_token' => $editToken,
            'display_name' => 'Planer Delegation',
            'role' => UserRole::Planer->value,
            'facility_id' => $facility->getIdString(),
            'delegated_permissions' => [
                Permission::StaffCreate->value,
                Permission::StaffEdit->value,
            ],
        ]);
        self::assertResponseRedirects(sprintf('/accounts?facility=%s', $facility->getIdString()));

        // 4. Reload Planer and verify create & edit succeed (200), while delete STILL returns 403!
        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedPlaner = $userRepo->findById($planer->getId());
        self::assertNotNull($reloadedPlaner);

        $this->client->loginUser($reloadedPlaner);

        // Staff index shows Edit & Create controls, but NO Delete button
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mitarbeiter anlegen');
        self::assertSelectorTextContains('body', 'Bearbeiten');
        self::assertSelectorTextNotContains('body', 'Endgueltig entfernen');

        // Planer CAN create a new staff member
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $createForm = $crawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Neu Durch Planer',
            'weekly_work_days' => '5',
            'weekly_hours' => '35.0',
            'annual_leave_days' => '30.0',
        ]);
        $this->client->submit($createForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        // Planer CAN edit an existing staff member
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseIsSuccessful();
        $editForm = $crawler->selectButton('Aenderungen speichern')->form([
            'display_name' => 'Clara Bearbeitet Durch Planer',
            'weekly_work_days' => '5',
            'weekly_hours' => '36.0',
        ]);
        $this->client->submit($editForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        // Planer STILL gets 403 on forged POST /delete
        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/delete', $facility->getIdString(), $staff->id->toString()), [
            '_token' => 'forged-token',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
