<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityTypeDirectoryInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\ManageFacilityTypes\DeleteFacilityTypeCommand;
use App\Facility\Application\ManageFacilityTypes\DeleteFacilityTypeHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;

final class FacilityTypesWorkflowTest extends DatabaseWebTestCase
{
    public function testAccessControlAllowsOnlyAdminAndSuperAdmin(): void
    {
        $carrier = $this->createCarrier('Traeger Typen');
        $facility = $this->createFacility('Kita Typen', 'kita', 2026, carrierId: $carrier->getId());

        $superAdmin = $this->createUser('sa-ft@example.test', 'Superadmin FT', 'Password12345!', UserRole::SuperAdmin);
        $admin = $this->createUser('admin-ft@example.test', 'Admin FT', 'Password12345!', UserRole::Admin);
        $carrierUser = $this->createUser('carrier-ft@example.test', 'Carrier FT', 'Password12345!', UserRole::Carrier, carrierId: $carrier->getId());
        $leitung = $this->createUser('leitung-ft@example.test', 'Leitung FT', 'Password12345!', UserRole::Leitung, facilityId: $facility->getId());
        $planer = $this->createUser('planer-ft@example.test', 'Planer FT', 'Password12345!', UserRole::Planer, facilityId: $facility->getId());
        $mitarbeiter = $this->createUser('ma-ft@example.test', 'Mitarbeiter FT', 'Password12345!', UserRole::Mitarbeiter, facilityId: $facility->getId());

        foreach ([$superAdmin, $admin] as $allowedUser) {
            $this->loginUserWithMfa($allowedUser);
            $this->client->request('GET', '/admin/facility-types');
            self::assertResponseIsSuccessful();
        }

        foreach ([$carrierUser, $leitung, $planer, $mitarbeiter] as $deniedUser) {
            $this->loginUserWithMfa($deniedUser);
            $this->client->request('GET', '/admin/facility-types');
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testAdminCanCreateRenameSetFallbackAndDeleteWithSafeFacilityReassignment(): void
    {
        $admin = $this->createUser('admin-types@example.test', 'Admin Types', 'Password12345!', UserRole::Admin);
        $this->loginUserWithMfa($admin);

        // 1. Open management page and verify 3 seeded defaults
        $crawler = $this->client->request('GET', '/admin/facility-types');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Kindertagesstaette', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Hort', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Schule', (string) $this->client->getResponse()->getContent());

        // 2. Create custom type "Foerderzentrum"
        $createForm = $crawler->selectButton('Einrichtungstyp anlegen')->form([
            'name' => 'Foerderzentrum',
            'code' => 'foerderzentrum',
            'sort_order' => '4',
        ]);
        $this->client->submit($createForm);
        self::assertResponseRedirects('/admin/facility-types');

        /** @var FacilityTypeDirectoryInterface $typeDirectory */
        $typeDirectory = static::getContainer()->get(FacilityTypeDirectoryInterface::class);
        $customType = $typeDirectory->findByCode('foerderzentrum');
        self::assertNotNull($customType);
        self::assertSame('Foerderzentrum', $customType->name);

        // 3. Rename custom type
        $crawler = $this->client->request('GET', '/admin/facility-types');
        $updateForm = $crawler->filter(sprintf('form[action="/admin/facility-types/%s/update"]', $customType->id))->form([
            'name' => 'Foerderzentrum Nord',
            'sort_order' => '5',
        ]);
        $this->client->submit($updateForm);
        self::assertResponseRedirects('/admin/facility-types');

        $this->entityManager->clear();
        $renamed = $typeDirectory->findByCode('foerderzentrum');
        self::assertNotNull($renamed);
        self::assertSame('Foerderzentrum Nord', $renamed->name);

        // 4. Create a facility using custom type "foerderzentrum"
        $facility = $this->createFacility('FZ Sonnenblick', 'foerderzentrum', 2026);
        self::assertSame('foerderzentrum', $facility->getType());

        // 5. Switch fallback/default type from "kita" to "hort"
        $hortType = $typeDirectory->findByCode('hort');
        self::assertNotNull($hortType);

        $crawler = $this->client->request('GET', '/admin/facility-types');
        $setDefaultForm = $crawler->filter(sprintf('form[action="/admin/facility-types/%s/set-default"]', $hortType->id))->form();
        $this->client->submit($setDefaultForm);
        self::assertResponseRedirects('/admin/facility-types');

        $this->entityManager->clear();
        self::assertSame('hort', $typeDirectory->getDefault()->code);

        // 6. Attempt to delete active fallback type ("hort") -> rejected cleanly
        $crawler = $this->client->request('GET', '/admin/facility-types');
        self::assertSame(
            0,
            $crawler->filter(sprintf('button[data-row-action="/admin/facility-types/%s/delete"]', $hortType->id))->count(),
            'Active fallback type must not expose a delete trigger.',
        );

        // Confirm domain handler also rejects deleting active default type
        $deleteHandler = static::getContainer()->get(DeleteFacilityTypeHandler::class);
        self::assertInstanceOf(DeleteFacilityTypeHandler::class, $deleteHandler);
        try {
            $deleteHandler->handle(new DeleteFacilityTypeCommand($hortType->id));
            self::fail('Expected DomainException when attempting to delete active fallback type.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Standard-/Fallback-Typ kann nicht geloescht werden', $exception->getMessage());
        }

        // 7. Delete custom type "foerderzentrum" -> facility is transactionally reassigned to fallback "hort"
        $crawler = $this->client->request('GET', '/admin/facility-types');
        $deleteTrigger = $crawler->filter(sprintf(
            'button[data-row-dialog-target="delete-facility-type-dialog"][data-row-action="/admin/facility-types/%s/delete"]',
            $customType->id,
        ));
        self::assertCount(1, $deleteTrigger);
        self::assertSame('1', (string) $deleteTrigger->attr('data-row-text-count'));
        self::assertSame('1', (string) $deleteTrigger->attr('data-row-section-has-assigned'));

        $deleteDialogText = $crawler->filter('#delete-facility-type-dialog')->text();
        self::assertStringContainsString('Hort', $deleteDialogText);

        $deleteAction = (string) $deleteTrigger->attr('data-row-action');
        $deleteCsrf = (string) $deleteTrigger->attr('data-row-csrf');
        self::assertNotSame('', $deleteCsrf);
        $this->client->request('POST', $deleteAction, ['_token' => $deleteCsrf]);
        self::assertResponseRedirects('/admin/facility-types');

        $this->entityManager->clear();
        self::assertNull($typeDirectory->findByCode('foerderzentrum'));

        /** @var FacilityRepositoryInterface $facilityRepository */
        $facilityRepository = static::getContainer()->get(FacilityRepositoryInterface::class);
        $reloadedFacility = $facilityRepository->findById($facility->getId());
        self::assertNotNull($reloadedFacility);
        self::assertSame('hort', $reloadedFacility->getType());

        // 8. Facility dashboard & settings continue rendering with 200 OK after fallback reassignment
        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Hort', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
    }
}
