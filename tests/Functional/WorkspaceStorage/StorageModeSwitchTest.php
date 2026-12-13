<?php

declare(strict_types=1);

namespace App\Tests\Functional\WorkspaceStorage;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class StorageModeSwitchTest extends DatabaseWebTestCase
{
    public function testSwitchDbToFileZipWithPurgeAndBackToDbFromUploadedZip(): void
    {
        $facility = $this->createFacility('Hort Wechsel', FacilityType::Hort, 2026, FacilityStorageMode::Database);
        $leitung = $this->createUser(
            email: 'leitung-switch@example.test',
            displayName: 'Leitung Wechsel',
            plainPassword: 'PasswordSwitch123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->client->loginUser($leitung);

        // Create a staff member in DB mode
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $createForm = $crawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Kim Transfer',
            'personnel_number' => 'TR-07',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30',
            'carryover_leave_days' => '3',
            'overtime_carryover_minutes' => '60',
            'azv_days' => '1',
            'regeneration_days' => '2',
        ]);
        $this->client->submit($createForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        self::assertSame(1, $this->entityManager->getRepository(StaffMemberEntity::class)->count([
            'facilityId' => $facility->getIdString(),
        ]));

        // Switch DB -> FileZip with DB purge enabled
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $switchToken = (string) $crawler->filter('#switch-to-zip-form input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/workspace/switch-to-file-zip', $facility->getIdString()), [
            '_token' => $switchToken,
            'purge_database_data' => '1',
        ]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');

        $exportedZip = $this->client->getResponse()->getContent();
        self::assertIsString($exportedZip);

        // Verify downloaded ZIP contains full data
        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        $decoded = $codec->decode($exportedZip, expectedFacilityId: $facility->getId());
        self::assertCount(1, $decoded->staffMembers);
        self::assertSame('Kim Transfer', $decoded->staffMembers[0]->displayName);
        self::assertSame('TR-07', $decoded->staffMembers[0]->personnelNumber);

        // Verify DB operational rows are purged and facility mode is file_zip
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count(['facilityId' => $facility->getIdString()]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count(['facilityId' => $facility->getIdString()]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count(['facilityId' => $facility->getIdString()]));

        /** @var FacilityRepositoryInterface $facilityRepository */
        $facilityRepository = static::getContainer()->get(FacilityRepositoryInterface::class);
        $reloadedFacility = $facilityRepository->findById($facility->getId());
        self::assertNotNull($reloadedFacility);
        self::assertSame(FacilityStorageMode::FileZip, $reloadedFacility->getStorageMode());

        // Clear session copy so FileZip -> DB proves import directly from uploaded ZIP
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        $clearForm = $crawler->selectButton('Sitzung schliessen')->form();
        $this->client->submit($clearForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/workspace', $facility->getIdString()));

        // Switch FileZip -> DB using uploaded ZIP
        $tmpZip = tempnam(sys_get_temp_dir(), 'dpz_switch_');
        self::assertIsString($tmpZip);

        try {
            file_put_contents($tmpZip, $exportedZip);

            $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
            $switchToDbToken = (string) $crawler->filter('form[action$="/workspace/switch-to-database"] input[name="_token"]')->attr('value');

            $uploadedFile = new UploadedFile($tmpZip, 'transfer.zip', 'application/zip', null, true);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/switch-to-database', $facility->getIdString()),
                ['_token' => $switchToDbToken],
                ['workspace_archive' => $uploadedFile],
            );
            self::assertResponseRedirects(sprintf('/facilities/%s/workspace', $facility->getIdString()));
        } finally {
            @unlink($tmpZip);
        }

        // Verify facility is back in DB mode and DB holds the imported staff member
        $this->entityManager->clear();
        $reloadedAfterSwitch = $facilityRepository->findById($facility->getId());
        self::assertNotNull($reloadedAfterSwitch);
        self::assertSame(FacilityStorageMode::Database, $reloadedAfterSwitch->getStorageMode());
        self::assertSame(1, $this->entityManager->getRepository(StaffMemberEntity::class)->count([
            'facilityId' => $facility->getIdString(),
        ]));

        // Staff list loads directly from DB without any session data
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kim Transfer');
        self::assertSelectorTextContains('body', 'TR-07');
    }
}
