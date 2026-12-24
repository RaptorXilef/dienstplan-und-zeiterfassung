<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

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
use App\Tests\Support\MutableClock;

final class ScheduleRedesignUxTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testEmployeeViewWithTeamScheduleEnabledRendersSevenDayCardsAndPrivacyProtectedTeamOverview(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        // 2026-01-01 is Thursday (day 4) in ISO week 1/2026
        $clock->setNow(new \DateTimeImmutable('2026-01-01 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Sonnenschein', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            employeesCanViewTeamSchedule: true,
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe EG'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ownStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Hannah Eigene',
            areaId: $area->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 120,
        ));
        $colleagueStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Ingo Kollege',
            areaId: $area->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 24.0,
            carryoverLeaveDays: 3.5,
            overtimeCarryoverMinutes: 750,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $workspaceRepo->save($snapshot->withWeeks([
            (new WeekScheduleRecord(
                weekNumber: 1,
                employeeRows: [
                    new EmployeeWeekRecord($ownStaff->id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30), null, 'MPA'),
                        2 => new DayEntryRecord(2, dayNote: 'Urlaub'),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(7, 30, 15, 30)),
                    ]),
                    new EmployeeWeekRecord($colleagueStaff->id, [
                        1 => new DayEntryRecord(1, dayNote: 'Krank mit Attest'),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0)),
                    ]),
                ],
            ))->markPublished(new \DateTimeImmutable('2025-12-30 08:00:00', new \DateTimeZone('UTC'))),
        ]));

        $employee = $this->createUser(
            email: 'ma-cards-team-on@example.test',
            displayName: 'Hannah Eigene',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $ownStaff->id,
        );
        $this->client->loginUser($employee);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        self::assertSelectorTextContains('h1', 'Mein Dienstplan');

        // Focused 7-day employee card strip
        $cardsSection = $crawler->filter('[data-my-week-cards]');
        self::assertCount(1, $cardsSection);
        self::assertCount(7, $cardsSection->filter('[data-my-week-day]'));

        $todayCard = $cardsSection->filter('[data-my-week-day="4"][data-is-today="1"]');
        self::assertCount(1, $todayCard);
        self::assertStringContainsString('Heute', $todayCard->filter('[data-today-marker]')->text());
        self::assertStringContainsString('07:30 - 15:30', $todayCard->text());

        $cardsText = $cardsSection->text();
        self::assertStringContainsString('08:00 - 16:30', $cardsText);
        self::assertStringContainsString('MPA', $cardsText);
        self::assertStringContainsString('Urlaub', $cardsText);
        self::assertStringContainsString('Frei', $cardsText);
        self::assertStringContainsString('Krippe EG', $cardsText);
        self::assertStringContainsString('Stempeluhr', $cardsText);
        self::assertStringContainsString('Tausch & Zeit anpassen', $cardsText);

        // Calm team overview below with strict privacy guards
        self::assertSelectorExists('[data-team-schedule-section]');
        self::assertSelectorTextContains('[data-team-schedule-section]', 'Team-Uebersicht');
        self::assertCount(2, $crawler->filter('table.schedule-table tr[data-employee-row]'));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Ingo Kollege', $html);
        self::assertStringContainsString('08:00 - 16:00', $html);
        self::assertStringContainsString('Abwesend', $html);

        // Colleague sensitive data must never appear
        self::assertStringNotContainsString('Krank mit Attest', $html);
        self::assertStringNotContainsString('+12:30', $html);
        self::assertStringNotContainsString('27,50', $html);
    }

    public function testEmployeeViewWithTeamScheduleDisabledHidesTeamOverviewAndAllColleagueData(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-01-01 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Privatmodus', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: false,
            employeesCanViewTeamSchedule: false,
        );
        $this->entityManager->flush();

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ownStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Lukas Eigen',
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
        ));
        $colleagueStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Veronika Kollegin',
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            overtimeCarryoverMinutes: 600,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $workspaceRepo->save($snapshot->withWeeks([
            (new WeekScheduleRecord(
                weekNumber: 1,
                employeeRows: [
                    new EmployeeWeekRecord($ownStaff->id, [
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 0)),
                    ]),
                    new EmployeeWeekRecord($colleagueStaff->id, [
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(9, 15, 17, 15), null, 'Krank mit Attest'),
                    ]),
                ],
            ))->markPublished(new \DateTimeImmutable('2025-12-30 08:00:00', new \DateTimeZone('UTC'))),
        ]));

        $employee = $this->createUser(
            email: 'ma-cards-team-off@example.test',
            displayName: 'Lukas Eigen',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $ownStaff->id,
        );
        $this->client->loginUser($employee);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        // 7-day personal cards render cleanly
        $cardsSection = $crawler->filter('[data-my-week-cards]');
        self::assertCount(1, $cardsSection);
        self::assertCount(7, $cardsSection->filter('[data-my-week-day]'));
        self::assertStringContainsString('08:00 - 16:00', $cardsSection->text());
        self::assertStringContainsString('Heute', $cardsSection->filter('[data-my-week-day="4"] [data-today-marker]')->text());

        // Time tracking disabled -> Stempeluhr link must not be shown
        self::assertStringNotContainsString('Stempeluhr', $cardsSection->text());

        // Team overview is NOT rendered; only own row exists in detail table
        self::assertSelectorNotExists('[data-team-schedule-section]');
        self::assertSelectorExists('[data-own-schedule-table-section]');
        self::assertCount(1, $crawler->filter('table.schedule-table tr[data-employee-row]'));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Veronika Kollegin', $html);
        self::assertStringNotContainsString('09:15 - 17:15', $html);
        self::assertStringNotContainsString('Krank mit Attest', $html);
        self::assertStringNotContainsString('+10:00', $html);
    }

    public function testPlannerAndLeitungViewRendersDeclutteredToolbarActionsMenuAndDetailLevels1And6(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-01-01 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Leitung Plan', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Hort OG'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $leadStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Sabine Leitung',
            areaId: $area->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));
        $colleagueStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Timo Erzieher',
            areaId: $area->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 35.0,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $workspaceRepo->save($snapshot->withWeeks([
            new WeekScheduleRecord(
                weekNumber: 1,
                employeeRows: [
                    new EmployeeWeekRecord($leadStaff->id, [
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(7, 30, 15, 30)),
                    ]),
                    new EmployeeWeekRecord($colleagueStaff->id, [
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 15, 0)),
                    ]),
                ],
            ),
        ]));

        $leitung = $this->createUser(
            email: 'leitung-redesign@example.test',
            displayName: 'Sabine Leitung',
            plainPassword: 'PasswordLeitung123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $leadStaff->id,
        );
        $this->client->loginUser($leitung);

        // 1. Detail Level 1
        $crawlerD1 = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=1', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        self::assertSelectorTextContains('h1', 'Wochenplan');
        // Planners get compact personal strip instead of 7 full employee cards above the matrix
        self::assertSelectorNotExists('[data-my-week-cards]');
        self::assertSelectorExists('[data-planner-personal-strip]');
        self::assertSelectorTextContains('[data-planner-personal-strip]', '07:30 - 15:30');

        // Primary toolbar: strictly 2 data-nav-link arrows (Prev + Next) + dedicated Heute link
        self::assertCount(2, $crawlerD1->filter('a[data-nav-link]'));
        self::assertSelectorExists('a[data-schedule-today-link]');
        self::assertSelectorTextContains('a[data-schedule-today-link]', 'Heute');
        self::assertSelectorExists('select#schedule-area-select');
        self::assertSelectorExists('select#schedule-detail-select');

        // Save/release primary controls remain prominent
        $saveRow = $crawlerD1->filter('[data-toolbar-save-release-row]');
        self::assertCount(1, $saveRow);
        self::assertStringContainsString('Woche speichern', $saveRow->text());
        self::assertStringContainsString('Freigeben & Benachrichtigen', $saveRow->text());
        self::assertStringContainsString('Bereit', $saveRow->text());

        // Secondary actions grouped cleanly in "Weitere Aktionen" menu
        $actionsMenu = $crawlerD1->filter('details[data-schedule-actions-menu]');
        self::assertCount(1, $actionsMenu);
        $trigger = $actionsMenu->filter('summary[data-schedule-actions-trigger]');
        self::assertCount(1, $trigger);
        self::assertSame('false', $trigger->attr('aria-expanded'));
        self::assertStringContainsString('Weitere Aktionen', $trigger->text());

        $menuText = $actionsMenu->text();
        self::assertStringContainsString('Rest automatisch ergaenzen', $menuText);
        self::assertStringContainsString('Auto-Planer', $menuText);
        self::assertStringContainsString('Wochenvorlagen & Muster', $menuText);
        self::assertStringContainsString('Freigabe-Uebersicht', $menuText);
        self::assertStringContainsString('Bereichsplan', $menuText);
        self::assertStringContainsString('Drucken', $menuText);
        self::assertStringContainsString('Code-Legende', $menuText);
        self::assertCount(1, $actionsMenu->filter('button[data-weekend-toggle]'));
        self::assertCount(1, $actionsMenu->filter('button[data-print-trigger]'));

        // Today column highlight in sticky matrix
        self::assertSelectorExists('table.schedule-table thead th.schedule-col-today[data-today-col="1"]');
        self::assertSelectorTextContains('table.schedule-table thead th.schedule-col-today', 'Heute');
        self::assertGreaterThanOrEqual(2, $crawlerD1->filter('table.schedule-table tbody td.schedule-col-today[data-today-col="1"]')->count());
        self::assertSelectorExists('details#schedule-legend[data-schedule-legend]');

        // 2. Detail Level 6 (all sensitive columns)
        $crawlerD6 = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $headerText = $crawlerD6->filter('table.schedule-table thead')->text();
        self::assertStringContainsString('Pause', $headerText);
        self::assertStringContainsString('Ist / Soll', $headerText);
        self::assertStringContainsString('Saldo (+/-)', $headerText);
        self::assertStringContainsString('Urlaub', $headerText);
        self::assertStringContainsString('Zaehler (Jahr)', $headerText);
    }
}
