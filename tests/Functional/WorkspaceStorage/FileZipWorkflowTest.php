<?php

declare(strict_types=1);

namespace App\Tests\Functional\WorkspaceStorage;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FileZipWorkflowTest extends DatabaseWebTestCase
{
    public function testFileZipWorkflowPersistsZeroOperationalDatabaseRowsAndRoundtripsZip(): void
    {
        $facility = $this->createFacility('Kita Datenschutz', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $leitung = $this->createUser(
            email: 'leitung-zip@example.test',
            displayName: 'Leitung ZIP',
            plainPassword: 'PasswordZip123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->client->loginUser($leitung);

        // Before initializing, staff page shows empty state linking to workspace
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein Arbeitsbereich geladen');

        // Initialize empty session workspace
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $initForm = $crawler->selectButton('Neuen leeren Arbeitsbereich starten')->form();
        $this->client->submit($initForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/workspace', $facility->getIdString()));

        // Create a staff member via HTTP
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $createForm = $crawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Robin Musterkraft',
            'personnel_number' => 'ZIP-42',
            'weekly_work_days' => '5',
            'weekly_hours' => '38,5',
            'annual_leave_days' => '30',
            'carryover_leave_days' => '4,5',
            'overtime_carryover_minutes' => '90',
            'azv_days' => '2',
            'regeneration_days' => '1',
        ]);
        $this->client->submit($createForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Robin Musterkraft');
        self::assertSelectorTextContains('body', 'Ungespeicherte Aenderungen');

        // Edit the staff member via HTTP
        $editHref = $crawler->selectLink('Bearbeiten')->attr('href');
        self::assertIsString($editHref);
        $crawler = $this->client->request('GET', $editHref);
        self::assertResponseIsSuccessful();

        $editForm = $crawler->selectButton('Aenderungen speichern')->form([
            'display_name' => 'Robin Musterkraft Bearbeitet',
            'weekly_hours' => '35.0',
        ]);
        $this->client->submit($editForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        // CRITICAL PRIVACY ASSERTION: ZERO operational rows exist in DB tables
        $this->assertZeroOperationalRowsInDatabase();

        // Download .zip archive
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
        $zipBinary = $this->client->getResponse()->getContent();
        self::assertIsString($zipBinary);
        self::assertNotSame('', $zipBinary);

        // Clear session workspace
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $clearForm = $crawler->selectButton('Sitzung schliessen')->form();
        $this->client->submit($clearForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/workspace', $facility->getIdString()));

        // Confirm staff page is empty again after clear
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein Arbeitsbereich geladen');

        // Re-upload downloaded .zip archive into session
        $tmpZip = tempnam(sys_get_temp_dir(), 'dpz_upload_');
        self::assertIsString($tmpZip);

        try {
            file_put_contents($tmpZip, $zipBinary);

            $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
            $uploadToken = (string) $crawler->filter('form[action$="/workspace/upload"] input[name="_token"]')->attr('value');

            $uploadedFile = new UploadedFile($tmpZip, 'workspace.zip', 'application/zip', null, true);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facility->getIdString()),
                ['_token' => $uploadToken],
                ['workspace_archive' => $uploadedFile],
            );
            self::assertResponseRedirects(sprintf('/facilities/%s/workspace', $facility->getIdString()));
        } finally {
            @unlink($tmpZip);
        }

        // Assert all staff data is restored intact
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Robin Musterkraft Bearbeitet');
        self::assertSelectorTextContains('body', 'ZIP-42');
        self::assertSelectorTextContains('body', '35,0 h');
        self::assertSelectorTextContains('body', '+1:30 h');

        // STILL ZERO operational rows in database!
        $this->assertZeroOperationalRowsInDatabase();
    }

    private function assertZeroOperationalRowsInDatabase(): void
    {
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
    }
}
