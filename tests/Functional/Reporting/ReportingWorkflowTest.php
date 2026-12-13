<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;

final class ReportingWorkflowTest extends DatabaseWebTestCase
{
    public function testDatabaseModeAllReportingViewsRemarksAndYearRollover(): void
    {
        $facility = $this->createFacility('Kita Bericht DB', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createAreaHandler */
        $createAreaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaEg = $createAreaHandler->handle(new CreateAreaCommand($facility->getId(), 'EG / Krippe'));

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffActive = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Bericht',
            personnelNumber: 'B-100',
            areaId: $areaEg->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 2.0,
            overtimeCarryoverMinutes: 60, // +01:00
            azvDays: 2.0,
            regenerationDays: 1.0,
            isActive: true,
        ));

        $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Ina Ehemalig',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            isActive: false,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepository */
        $workspaceRepository = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepository->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        // Populate KW 1..5 for Clara Bericht
        $weeks = [];
        for ($w = 1; $w <= 5; ++$w) {
            $days = [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // 8h30 net (+30m)
                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)), // 8h00 net
                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)), // 8h00 net
                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30), dayNote: $w === 1 ? 'MPA' : null),
                5 => $w === 1
                    ? new DayEntryRecord(5, dayNote: 'Urlaub') // -1.0 leave
                    : new DayEntryRecord(5, dayNote: $w === 2 ? 'BU' : 'K'), // KW 2 => +1 BU, KW 3..5 => +3 K
            ];

            $weeks[] = new WeekScheduleRecord(
                weekNumber: $w,
                facilityDayNotices: [],
                employeeRows: [new EmployeeWeekRecord($staffActive->id, $days)],
            );
        }

        $workspaceRepository->save($snapshot->withWeeks($weeks));

        $leitung = $this->createUser(
            email: 'leitung-rep-db@example.test',
            displayName: 'Leitung Bericht',
            plainPassword: 'PasswordRep123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // 1. Reports Hub
        $this->client->request('GET', sprintf('/facilities/%s/reports', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Berichte');
        self::assertSelectorTextContains('body', 'Jahreswechsel-Assistent');

        // 2. Monthly Employee Timesheet (Jan 2026 -> completed relative to 2026-12-13)
        $tsCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/1', $facility->getIdString(), $staffActive->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Arbeitszeiterfassung');
        self::assertSelectorTextContains('body', 'Clara Bericht');
        self::assertSelectorTextContains('body', 'Mittelbare paed. Arbeit');
        self::assertSelectorTextContains('body', 'Uebertrag Mehrzeit fuer Folgemonat');
        self::assertSelectorTextContains('body', 'Unterschrift Mitarbeiter/in');

        // Save custom remark override on 2026-01-01 (Thu KW 1)
        $remarkForm = $tsCrawler->selectButton('Bemerkungen speichern')->form();
        $remarkForm['remarks[2026-01-01]'] = 'Neujahrs-Sonderdienst';
        $this->client->submit($remarkForm);
        self::assertResponseRedirects();

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Neujahrs-Sonderdienst');

        // 3. Area / Floor Schedule (KW 1)
        $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'EG / Krippe');
        self::assertSelectorTextContains('body', '1 im Dienst');
        self::assertSelectorTextContains('body', '08:00 - 17:00');

        // 4. Individual Employee Period Schedule (4w & custom range)
        $this->client->request('GET', sprintf('/facilities/%s/reports/employee-schedule/%s?preset=4w&year=2026&ref=2026-01-05', $facility->getIdString(), $staffActive->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Persoenlicher Dienstplan');
        self::assertSelectorTextContains('body', 'Clara Bericht');
        self::assertSelectorTextContains('body', 'KW 2 / 2026');

        // 5. Annual Summary (2026): start +60m + 5*(+30m) = +210m (+03:30); leave 32.0 - 1.0 = 31.0; BU=1, K=3
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Jahreszusammenfassung 2026');
        self::assertSelectorTextContains('body', '+03:30');
        self::assertSelectorTextContains('body', '31,00');

        // 6. Year Rollover Assistant (2026 -> 2027)
        $rolloverCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Jahreswechsel-Assistent: 2026 -> 2027');
        self::assertSelectorTextContains('body', 'Ina Ehemalig');
        self::assertSelectorTextContains('body', 'Uebersprungen (inaktiv)');

        $rolloverForm = $rolloverCrawler->selectButton('Jahreswechsel fuer 2027 jetzt ausfuehren')->form([
            'carry_over_leave' => '1',
            'carry_over_overtime' => '1',
            'update_facility_planning_year' => '1',
        ]);
        $this->client->submit($rolloverForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/reports/annual/2027', $facility->getIdString()));

        // Verify both 2026 and 2027 coexist cleanly in DB with exact carried-over start balances
        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $reloadedRepo */
        $reloadedRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot2026 = $reloadedRepo->load($facility->getId(), 2026);
        $snapshot2027 = $reloadedRepo->load($facility->getId(), 2027);

        self::assertNotNull($snapshot2026);
        self::assertCount(2, $snapshot2026->staffMembers);
        self::assertNotNull($snapshot2027);
        self::assertCount(1, $snapshot2027->staffMembers); // inactive Ina skipped
        self::assertTrue($snapshot2027->staffMembers[0]->id->equals($staffActive->id));
        self::assertSame(31.0, $snapshot2027->staffMembers[0]->carryoverLeaveDays);
        self::assertSame(210, $snapshot2027->staffMembers[0]->overtimeCarryoverMinutes);
    }

    public function testFileZipModeReportingViewsAndYearRolloverWriteZeroDbRows(): void
    {
        $facility = $this->createFacility('Kita Bericht ZIP', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $leitung = $this->createUser(
            email: 'leitung-rep-zip@example.test',
            displayName: 'Leitung ZIP',
            plainPassword: 'PasswordZipRep123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // Before workspace loaded: clean empty-state linking to /workspace
        $this->client->request('GET', sprintf('/facilities/%s/reports', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein Arbeitsbereich geladen');
        self::assertSelectorExists(sprintf('a[href="/facilities/%s/workspace"]', $facility->getIdString()));

        // Initialize session workspace
        $wsCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        $this->client->submit($wsCrawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();

        // Create staff in session
        $staffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        $this->client->submit($staffCrawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Fiona Zipbericht',
            'weekly_work_days' => '5',
            'weekly_hours' => '40.0',
            'annual_leave_days' => '30.0',
            'overtime_carryover_minutes' => '45',
        ]));
        self::assertResponseRedirects();

        // Save KW 1 shift in session
        $schedCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=6', $facility->getIdString()));
        $staffId = (string) $schedCrawler->filter('[data-employee-row]')->attr('data-staff-id');
        $csrfToken = (string) $schedCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode([
                'detailLevel' => 6,
                'facilityDayNotices' => [],
                'rows' => [
                    [
                        'staffId' => $staffId,
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '17:00'], // +30m
                            '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '16:30'],
                            '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '16:30'],
                            '4' => ['dayOfWeek' => 4, 'block1Start' => '08:00', 'block1End' => '16:30'],
                            '5' => ['dayOfWeek' => 5, 'dayNote' => 'Urlaub'], // -1.0 leave
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // Reporting views read cleanly from session
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Fiona Zipbericht');
        self::assertSelectorTextContains('body', '+01:15'); // 45 + 30 = 75 min

        // Execute Year Rollover 2026 -> 2027 in session
        $rolloverCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $rolloverForm = $rolloverCrawler->selectButton('Jahreswechsel fuer 2027 jetzt ausfuehren')->form([
            'carry_over_leave' => '1',
            'carry_over_overtime' => '1',
        ]);
        $this->client->submit($rolloverForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/workspace?year=2027', $facility->getIdString()));

        // Follow redirect to workspace?year=2027 and download the rolled-over 2027 ZIP archive
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ungespeicherte Aenderungen');

        $this->client->request('GET', sprintf('/facilities/%s/workspace/download?year=2027', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotSame('', $zipBinary);

        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        $decoded2027 = $codec->decode($zipBinary, expectedFacilityId: $facility->getId());
        self::assertSame(2027, $decoded2027->planningYear);
        self::assertCount(1, $decoded2027->staffMembers);
        self::assertSame(29.0, $decoded2027->staffMembers[0]->carryoverLeaveDays);
        self::assertSame(75, $decoded2027->staffMembers[0]->overtimeCarryoverMinutes);

        // Strict FileZip privacy guarantee: ZERO rows in operational DB tables
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
    }
}
