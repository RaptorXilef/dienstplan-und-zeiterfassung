<?php

declare(strict_types=1);

namespace App\Tests\Functional\Facility;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class CarrierAccessControlTest extends DatabaseWebTestCase
{
    public function testCarrierSeesOwnFacilitiesHasReadInsightAndCreateAccessAndWriteOnlyWhenGranted(): void
    {
        $carrierA = $this->createCarrier('Traeger Nord');
        $carrierB = $this->createCarrier('Traeger Sued');

        $facilityA1 = $this->createFacility('Kita Nord 1', FacilityType::Kita, 2026, $carrierA->getId());
        $this->createFacility('Hort Nord 2', FacilityType::Hort, 2026, $carrierA->getId());
        $facilityB = $this->createFacility('Kita Sued 1', FacilityType::Kita, 2026, $carrierB->getId());
        $facilityStandalone = $this->createFacility('Kita Eigenstaendig', FacilityType::Kita, 2026, null);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA1->getId(),
            displayName: 'Nora Nord',
            personnelNumber: 'PN-NORD-1',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            overtimeCarryoverMinutes: 180,
        ));
        $staffB = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityB->getId(),
            displayName: 'Sven Sued',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
        ));

        $carrierUserA = $this->createUser(
            email: 'carrier-nord@example.test',
            displayName: 'Traegerleitung Nord',
            plainPassword: 'CarrierPassword123!',
            role: UserRole::Carrier,
            carrierId: $carrierA->getId(),
        );

        $this->client->loginUser($carrierUserA);

        // 1. /facilities shows ONLY Carrier A facilities
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        $indexHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Kita Nord 1', $indexHtml);
        self::assertStringContainsString('Hort Nord 2', $indexHtml);
        self::assertStringNotContainsString('Kita Sued 1', $indexHtml);
        self::assertStringNotContainsString('Kita Eigenstaendig', $indexHtml);

        // 2. Carrier A has full read insight into own facility: staff (sensitive!), schedule, timesheet, annual summary
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Nora Nord');
        self::assertSelectorTextContains('body', 'PN-NORD-1');

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/1', $facilityA1->getIdString(), $staffA->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Nora Nord');

        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Nora Nord');

        // 3. Carrier A CAN create Leitung & Mitarbeiter accounts in Carrier A facilities, and CAN open /staff/new
        $crawler = $this->client->request('GET', sprintf('/accounts?facility=%s', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();
        $accountForm = $crawler->selectButton('Benutzerkonto anlegen')->form([
            'email' => 'leitung-nord@example.test',
            'display_name' => 'Leitung Nord 1',
            'password' => 'LeitungPass123!',
            'role' => UserRole::Leitung->value,
            'facility_id' => $facilityA1->getIdString(),
        ]);
        $this->client->submit($accountForm);
        self::assertResponseRedirects(sprintf('/accounts?facility=%s', $facilityA1->getIdString()));

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $createdLeitung = $userRepo->findByEmail('leitung-nord@example.test');
        self::assertNotNull($createdLeitung);
        self::assertSame(UserRole::Leitung, $createdLeitung->highestRole());

        $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();

        // 4. Default read-only Carrier A sees ONLY the Freigabekette tab on GET /settings, and still gets 403 on write operations
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $settingsCrawler->filter('#facility-tab-lead-approval'));
        self::assertCount(1, $settingsCrawler->filter('#facility-lead-approval-form'));
        self::assertCount(0, $settingsCrawler->filter('#facility-settings-form'));
        self::assertCount(0, $settingsCrawler->filter('#facility-tab-general'));

        $this->client->request('POST', sprintf('/facilities/%s/settings', $facilityA1->getIdString()), [
            'name' => 'Forged Rename',
            'planning_year' => '2026',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facilityA1->getIdString(), $staffA->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/delete', $facilityA1->getIdString(), $staffA->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/schedule/2026/1/save', $facilityA1->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/reports/timesheet/%s/2026/1/remarks', $facilityA1->getIdString(), $staffA->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facilityA1->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 5. Carrier A gets 403 on Carrier B and Standalone facilities
        foreach ([$facilityB, $facilityStandalone] as $foreign) {
            $this->client->request('GET', sprintf('/facilities/%s/staff', $foreign->getIdString()));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $foreign->getIdString()));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $foreign->getIdString()));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('GET', sprintf('/accounts?facility=%s', $foreign->getIdString()));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/1', $facilityB->getIdString(), $staffB->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 6. Admin grants write permissions to Carrier A -> Carrier A can now access settings, edit staff, and run rollover on Carrier A ONLY
        $admin = $this->createUser(
            email: 'admin-grant@example.test',
            displayName: 'Admin Grant',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $this->loginUserWithMfa($admin);

        $crawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $carrierUserA->getIdString()));
        self::assertResponseIsSuccessful();
        $editToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $carrierUserA->getIdString()), [
            '_token' => $editToken,
            'display_name' => 'Traegerleitung Nord (Schreibrecht)',
            'role' => UserRole::Carrier->value,
            'carrier_id' => $carrierA->getIdString(),
            'delegated_permissions' => [
                Permission::FacilityManageSettings->value,
                Permission::StaffEdit->value,
                Permission::ScheduleEdit->value,
                Permission::ReportRunYearRollover->value,
            ],
        ]);
        self::assertResponseRedirects('/accounts');

        $this->entityManager->clear();
        $reloadedCarrier = $userRepo->findById($carrierUserA->getId());
        self::assertNotNull($reloadedCarrier);
        $this->client->loginUser($reloadedCarrier);

        // Now allowed on Carrier A facility
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();
        $settingsForm = $crawler->selectButton('Einstellungen speichern')->form([
            'name' => 'Kita Nord 1 Bearbeitet',
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '4',
        ]);
        $this->client->submit($settingsForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $facilityA1->getIdString()));

        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facilityA1->getIdString(), $staffA->id->toString()));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facilityA1->getIdString()));
        self::assertResponseIsSuccessful();

        // Still 403 on StaffDelete (not delegated!) and still 403 on Carrier B & Standalone
        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/delete', $facilityA1->getIdString(), $staffA->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityStandalone->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
