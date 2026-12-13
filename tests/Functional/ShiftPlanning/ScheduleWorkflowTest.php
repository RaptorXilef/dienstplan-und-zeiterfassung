<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\ShiftPlanning\Domain\ShiftValidationErrorCode;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ScheduleWorkflowTest extends DatabaseWebTestCase
{
    public function testDatabaseModePreviewSaveReloadAndMultiWeekCarryover(): void
    {
        $facility = $this->createFacility('Kita Wochenplan DB', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Elena Planerin',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 60, // +01:00
            azvDays: 2.0,
            regenerationDays: 1.0,
        ));

        $leitung = $this->createUser(
            email: 'leitung-sched-db@example.test',
            displayName: 'Leitung DB',
            plainPassword: 'PasswordDb123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // Redirect from /schedule -> /schedule/{year}/{week}
        $this->client->request('GET', sprintf('/facilities/%s/schedule', $facility->getIdString()));
        self::assertResponseRedirects();

        // Load KW 1 at detail level 6
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Elena Planerin');

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        self::assertNotSame('', $csrfToken);

        // 1. Live /preview: valid 08:00-16:30 (30m ArbZG break -> 08:00 net) + invalid Tue 16:00-08:00 (end_before_start)
        $previewPayload = [
            'detailLevel' => 6,
            'facilityDayNotices' => ['5' => 'Feiertag'],
            'rows' => [
                [
                    'staffId' => $staff->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '16:00', 'block1End' => '08:00'],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/1/preview', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($previewPayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, schedule: array<string, mixed>} $previewData */
        $previewData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($previewData['ok']);

        $previewRow = $previewData['schedule']['rows'][0];
        self::assertSame(30, $previewRow['days']['1']['totalBreakMinutes']);
        self::assertSame(480, $previewRow['days']['1']['netMinutes']);
        self::assertSame('08:00', $previewRow['days']['1']['netFormatted']);
        self::assertCount(1, $previewRow['validationErrors']);
        self::assertSame(ShiftValidationErrorCode::EndBeforeStart->value, $previewRow['validationErrors'][0]['code']);

        // Confirm preview did NOT write to DB
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));

        // 2. /save valid KW 1: Mon 08:00-17:00 (+30m vs 8h), Tue-Wed 08:00-16:30 (8h), Thu "Urlaub" (-1.0), Fri "Feiertag" (8h)
        $savePayload = [
            'detailLevel' => 6,
            'facilityDayNotices' => ['5' => 'Feiertag'],
            'rows' => [
                [
                    'staffId' => $staff->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '17:00'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '4' => ['dayOfWeek' => 4, 'dayNote' => 'Urlaub'],
                        '5' => ['dayOfWeek' => 5],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, saved: bool, isDirty: bool, schedule: array<string, mixed>} $saveData */
        $saveData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($saveData['saved']);
        self::assertFalse($saveData['isDirty']);
        self::assertSame('+01:30', $saveData['schedule']['rows'][0]['overtimeBalanceFormatted']);
        self::assertSame(29, (int) $saveData['schedule']['rows'][0]['remainingLeaveDays']);

        // Reload KW 1 after EntityManager clear -> persisted intact
        $this->entityManager->clear();
        self::assertSame(1, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(1, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '+01:30');
        self::assertSelectorTextContains('body', '29,00');

        // Load KW 2 -> automatically reflects KW 1 carryover (+01:30 overtime & 29,00 leave)
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/2?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '+01:30');
        self::assertSelectorTextContains('body', '29,00');
    }

    public function testFileZipModeSavesInSessionWithZeroDbRowsAndRoundTripsViaZipArchive(): void
    {
        $facility = $this->createFacility('Kita FileZip Plan', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $leitung = $this->createUser(
            email: 'leitung-sched-zip@example.test',
            displayName: 'Leitung ZIP',
            plainPassword: 'PasswordZip123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // Before initializing workspace: clean unloaded notice linking to /workspace
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein Arbeitsbereich geladen');
        self::assertSelectorExists(sprintf('a[href="/facilities/%s/workspace"]', $facility->getIdString()));

        // Initialize session workspace
        $wsCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $initForm = $wsCrawler->selectButton('Neuen leeren Arbeitsbereich starten')->form();
        $this->client->submit($initForm);
        self::assertResponseRedirects();

        // Add staff member via HTTP form (stored in session only)
        $staffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $staffForm = $staffCrawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Fiona Sitzung',
            'weekly_work_days' => '5',
            'weekly_hours' => '40.0',
            'annual_leave_days' => '30.0',
        ]);
        $this->client->submit($staffForm);
        self::assertResponseRedirects();

        // Load KW 1
        $schedCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Fiona Sitzung');

        $staffId = (string) $schedCrawler->filter('[data-employee-row]')->attr('data-staff-id');
        $csrfToken = (string) $schedCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // POST /save updates session workspace with isDirty = true
        $savePayload = [
            'detailLevel' => 6,
            'facilityDayNotices' => ['3' => 'Frei'],
            'rows' => [
                [
                    'staffId' => $staffId,
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => '16:00', 'dayNote' => 'Fortbildung'],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, saved: bool, isDirty: bool} $saveData */
        $saveData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($saveData['saved']);
        self::assertTrue($saveData['isDirty']);

        // Privacy guarantee: 0 operational DB rows
        $this->assertZeroOperationalDbRows();

        // Download ZIP
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotSame('', $zipBinary);

        // Clear session
        $wsCrawler2 = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $clearToken = (string) $wsCrawler2->filter(sprintf('form[action="/facilities/%s/workspace/clear"] input[name="_token"]', $facility->getIdString()))->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/workspace/clear', $facility->getIdString()), [
            '_token' => $clearToken,
        ]);
        self::assertResponseRedirects();

        // Confirm unloaded after clear
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein Arbeitsbereich geladen');

        // Re-upload ZIP and confirm saved schedule restores cleanly
        $wsCrawler3 = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        $uploadToken = (string) $wsCrawler3->filter(sprintf('form[action="/facilities/%s/workspace/upload"] input[name="_token"]', $facility->getIdString()))->attr('value');

        $tmpZip = tempnam(sys_get_temp_dir(), 'sched_zip_');
        self::assertIsString($tmpZip);
        file_put_contents($tmpZip, $zipBinary);

        try {
            $uploaded = new UploadedFile($tmpZip, 'workspace.zip', 'application/zip', null, true);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facility->getIdString()),
                ['_token' => $uploadToken],
                ['workspace_archive' => $uploaded],
            );
            self::assertResponseRedirects();
        } finally {
            if (is_file($tmpZip)) {
                unlink($tmpZip);
            }
        }

        $restoredCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Fiona Sitzung');
        self::assertSame('07:30', $restoredCrawler->filter('[data-day="1"] [data-field="block1Start"]')->attr('value'));
        self::assertSame('16:00', $restoredCrawler->filter('[data-day="1"] [data-field="block1End"]')->attr('value'));
        self::assertSame('Fortbildung', $restoredCrawler->filter('[data-day="1"] [data-field="dayNote"]')->attr('value'));
        self::assertSame('Frei', $restoredCrawler->filter('[data-facility-notice-day="3"]')->attr('value'));

        $this->assertZeroOperationalDbRows();
    }

    private function assertZeroOperationalDbRows(): void
    {
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
    }
}
