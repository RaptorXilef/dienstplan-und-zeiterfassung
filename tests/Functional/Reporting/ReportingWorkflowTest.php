<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;

final class ReportingWorkflowTest extends DatabaseWebTestCase
{
    public function testDatabaseModeAllReportingViewsRemarksAndYearRollover(): void
    {
        $facility = $this->createFacility('Kita Bericht DB', FacilityType::Kita, 2026);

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

            $weeks[] = (new WeekScheduleRecord(
                weekNumber: $w,
                facilityDayNotices: [],
                employeeRows: [new EmployeeWeekRecord($staffActive->id, $days)],
            ))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')), 'test-publisher');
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
}
