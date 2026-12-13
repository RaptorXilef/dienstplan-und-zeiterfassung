<?php

declare(strict_types=1);

namespace App\Tests\Functional\Facility;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class FacilityAccessControlTest extends DatabaseWebTestCase
{
    public function testAnonymousRedirectsToLoginOnProtectedFacilityRoutes(): void
    {
        $facilityA = $this->createFacility('Kita A');

        $this->client->request('GET', '/facilities');
        self::assertResponseRedirects('/login');

        $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityA->getIdString()));
        self::assertResponseRedirects('/login');
    }

    public function testMitarbeiterCannotAccessSettingsStorageModeOrAccounts(): void
    {
        $facilityA = $this->createFacility('Kita Alpha');
        $facilityB = $this->createFacility('Kita Beta');

        $mitarbeiterA = $this->createUser(
            email: 'ma-a@example.test',
            displayName: 'Mitarbeiter Alpha',
            plainPassword: 'PasswordAlpha123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
        );

        $this->client->loginUser($mitarbeiterA);

        // Sees only own facility on index
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kita Alpha');
        self::assertSelectorTextNotContains('body', 'Kita Beta');

        // 403 on settings, storage mode, facility creation, accounts
        $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/settings', $facilityA->getIdString()), [
            'name' => 'Unauthorized Rename',
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/storage-mode', $facilityA->getIdString()), [
            'storage_mode' => FacilityStorageMode::FileZip->value,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', '/facilities/new');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', '/accounts');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Also 403 on Facility B
        $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testLeitungIsStrictlyIsolatedToOwnFacilityAndCanUpdateSettingsAndStorageMode(): void
    {
        $facilityA = $this->createFacility('Kita Alpha');
        $facilityB = $this->createFacility('Kita Beta');

        $leitungA = $this->createUser(
            email: 'leitung-a@example.test',
            displayName: 'Leitung Alpha',
            plainPassword: 'PasswordAlpha123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );

        $this->client->loginUser($leitungA);

        // Index only lists Facility A
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kita Alpha');
        self::assertSelectorTextNotContains('body', 'Kita Beta');

        // Cross-tenant denial on Facility B
        $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/settings', $facilityB->getIdString()), [
            'name' => 'Cross Tenant Attack',
            'type' => FacilityType::Hort->value,
            'planning_year' => '2027',
            'break_calculation_mode' => BreakCalculationSetting::FullDeduction->value,
            'default_view_detail_level' => '5',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/storage-mode', $facilityB->getIdString()), [
            'storage_mode' => FacilityStorageMode::FileZip->value,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/accounts?facility=%s', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Leitung cannot create brand new facilities (Admin only)
        $this->client->request('GET', '/facilities/new');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Leitung CAN view and update Facility A settings
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();

        $settingsForm = $crawler->selectButton('Einstellungen speichern')->form([
            'name' => 'Kita Alpha Aktualisiert',
            'type' => FacilityType::Hort->value,
            'planning_year' => '2027',
            'break_calculation_mode' => BreakCalculationSetting::FullDeduction->value,
            'default_view_detail_level' => '5',
        ]);
        $this->client->submit($settingsForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $facilityA->getIdString()));

        // Leitung CAN switch Facility A storage mode to file_zip
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $storageForm = $crawler->selectButton('Speichermodus uebernehmen')->form([
            'storage_mode' => FacilityStorageMode::FileZip->value,
        ]);
        $this->client->submit($storageForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $facilityA->getIdString()));

        // Leitung CAN add an area on Facility A
        $crawler = $this->client->followRedirect();
        $areaForm = $crawler->selectButton('Bereich hinzufuegen')->form([
            'name' => 'EG / Krippe',
        ]);
        $this->client->submit($areaForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $facilityA->getIdString()));

        // Verify persistence in DB
        $this->entityManager->clear();
        /** @var FacilityRepositoryInterface $facilityRepository */
        $facilityRepository = static::getContainer()->get(FacilityRepositoryInterface::class);
        $reloadedA = $facilityRepository->findById($facilityA->getId());
        $reloadedB = $facilityRepository->findById($facilityB->getId());

        self::assertNotNull($reloadedA);
        self::assertSame('Kita Alpha Aktualisiert', $reloadedA->getName());
        self::assertSame(FacilityType::Hort, $reloadedA->getType());
        self::assertSame(2027, $reloadedA->getPlanningYear());
        self::assertSame(BreakCalculationSetting::FullDeduction->value, $reloadedA->getBreakCalculationMode());
        self::assertSame(5, $reloadedA->getDefaultViewDetailLevel());
        self::assertSame(FacilityStorageMode::FileZip, $reloadedA->getStorageMode());
        self::assertCount(1, $reloadedA->getAreas());
        self::assertSame('EG / Krippe', $reloadedA->getAreas()[0]->getName());

        // Facility B remains completely untouched
        self::assertNotNull($reloadedB);
        self::assertSame('Kita Beta', $reloadedB->getName());
        self::assertSame(FacilityStorageMode::Database, $reloadedB->getStorageMode());
    }

    public function testAdminCanSeeAllFacilitiesAndCreateNewFacility(): void
    {
        $this->createFacility('Kita Alpha');
        $this->createFacility('Kita Beta');

        $admin = $this->createUser(
            email: 'admin@example.test',
            displayName: 'System Admin',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );

        $this->client->loginUser($admin);

        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kita Alpha');
        self::assertSelectorTextContains('body', 'Kita Beta');

        $crawler = $this->client->request('GET', '/facilities/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Einrichtung anlegen')->form([
            'name' => 'Schule Gamma',
            'type' => FacilityType::School->value,
            'planning_year' => '2027',
            'storage_mode' => FacilityStorageMode::FileZip->value,
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '4',
        ]);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Schule Gamma');
    }

    public function testLeitungCanManageAccountsForOwnFacilityOnly(): void
    {
        $facilityA = $this->createFacility('Kita Alpha');
        $facilityB = $this->createFacility('Kita Beta');

        $leitungA = $this->createUser(
            email: 'leitung-accounts@example.test',
            displayName: 'Leitung Alpha',
            plainPassword: 'PasswordAlpha123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );

        $this->client->loginUser($leitungA);

        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();

        $createForm = $crawler->selectButton('Benutzerkonto anlegen')->form([
            'email' => 'planer-a@example.test',
            'display_name' => 'Planer Alpha',
            'password' => 'PlanerPassword123!',
            'role' => UserRole::Planer->value,
            'facility_id' => $facilityA->getIdString(),
        ]);
        $this->client->submit($createForm);
        self::assertResponseRedirects(sprintf('/accounts?facility=%s', $facilityA->getIdString()));

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'planer-a@example.test');

        // Attempting to forge a user creation for Facility B must return 403
        $csrfToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/accounts/create', [
            '_token' => $csrfToken,
            'email' => 'intruder@example.test',
            'display_name' => 'Intruder',
            'password' => 'IntruderPassword123!',
            'role' => UserRole::Planer->value,
            'facility_id' => $facilityB->getIdString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
