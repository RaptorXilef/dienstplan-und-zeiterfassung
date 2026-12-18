<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class Milestone10BWorkflowTest extends DatabaseWebTestCase
{
    public function testEmployeeOwnRemarksInMonthlyTimesheetAndCrossEmployeeIsolation(): void
    {
        $facility = $this->createFacility('Kita Sonnenschein 10B', FacilityType::Kita, 2026);
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Gruen', 1);
        $this->entityManager->flush();

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Gruen', 1),
        ], [
            $this->makeStaff($staffAId, 'Erika Muster', 'PN-101', 'E.M.', $areaId, 1),
            $this->makeStaff($staffBId, 'Anna Beispiel', 'PN-102', 'A.B.', $areaId, 2),
        ], [
            (new WeekScheduleRecord(
                weekNumber: 10,
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffAId,
                        days: [
                            1 => new DayEntryRecord(
                                dayOfWeek: 1,
                                block1: new ShiftBlockRecord(8, 0, 16, 0),
                                timesheetRemarkOverride: 'Offizieller Leitungshinweis',
                            ),
                        ],
                    ),
                ],
            ))->markPublished(new \DateTimeImmutable('2026-03-01 08:00:00', new \DateTimeZone('UTC'))),
        ]);

        $employeeA = $this->createUser(
            email: 'erika.10b@example.test',
            displayName: 'Erika Muster',
            plainPassword: 'Password1234!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAId,
        );

        $this->loginUserWithMfa($employeeA);

        $timesheetUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facility->getIdString(), $staffAId->toString());
        $crawler = $this->client->request('GET', $timesheetUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Eigene Bemerkungen speichern', (string) $this->client->getResponse()->getContent());

        $form = $crawler->selectButton('Eigene Bemerkungen speichern')->form([
            'employee_remarks[2026-03-02]' => 'Elterngespraech am Nachmittag',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects($timesheetUrl);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Elterngespraech am Nachmittag', $html);
        self::assertStringContainsString('Offizieller Leitungshinweis', $html);

        // Attempting to edit another employee's remarks must return 403 Forbidden.
        $otherPostUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/3/employee-remarks', $facility->getIdString(), $staffBId->toString());
        $this->client->request('POST', $otherPostUrl, [
            '_token' => 'any-token',
            'employee_remarks' => ['2026-03-02' => 'Unbefugt'],
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testThreePlusShiftBlocksEndToEndInScheduleAndTimeTracking(): void
    {
        $facility = $this->createFacility('Hort Drei-Bloecke 10B', FacilityType::Hort, 2026);
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Hort Nord', 1);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        $this->entityManager->flush();

        $staffId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Hort Nord', 1),
        ], [
            $this->makeStaff($staffId, 'Max Planer', 'PN-201', 'M.P.', $areaId, 1),
        ], []);

        $leitung = $this->createUser(
            email: 'leitung.blocks@example.test',
            displayName: 'Leitung Blocks',
            plainPassword: 'Password1234!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->loginUserWithMfa($leitung);

        // 1) Save KW 10 Monday (2026-03-02) with 3 planned blocks via schedule save endpoint.
        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        self::assertNotSame('', $csrfToken);

        $savePayload = json_encode([
            'facilityDayNotices' => [],
            'rows' => [
                [
                    'staffId' => $staffId->toString(),
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '07:30',
                            'block1End' => '13:30',
                            'block2Start' => '14:00',
                            'block2End' => '16:00',
                            'additionalBlocks' => [
                                ['start' => '16:15', 'end' => '17:30'],
                            ],
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/10/save', $facility->getIdString()),
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            $savePayload,
        );
        self::assertResponseIsSuccessful();

        // Reload weekly schedule and confirm +1 Block badge is shown.
        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $weekHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('+1 Block', $weekHtml);
        self::assertStringContainsString('16:15-17:30', $weekHtml);

        // 2) Also seed a checked-out TimeRecordEntity with 3 punched segments on Tuesday 2026-03-03.
        $calculator = new TrackedWorkTimeCalculator();
        $segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-03-03 07:30:00', new \DateTimeZone('Europe/Berlin')),
                new \DateTimeImmutable('2026-03-03 13:30:00', new \DateTimeZone('Europe/Berlin')),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-03-03 14:00:00', new \DateTimeZone('Europe/Berlin')),
                new \DateTimeImmutable('2026-03-03 16:00:00', new \DateTimeZone('Europe/Berlin')),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-03-03 16:15:00', new \DateTimeZone('Europe/Berlin')),
                new \DateTimeImmutable('2026-03-03 17:30:00', new \DateTimeZone('Europe/Berlin')),
            ),
        ];
        $punchState = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: $segments,
            breaks: [],
        );
        $calcResult = $calculator->calculate(
            segments: $segments,
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        $timeRecord = new TimeRecordEntity(
            id: '01950000-0000-7000-8000-0000000010b1',
            facilityId: $facility->getId(),
            staffId: $staffId,
            workDate: new \DateTimeImmutable('2026-03-03'),
        );
        $timeRecord->applyPunchTransition(
            newState: $punchState,
            calculation: $calcResult,
            now: new \DateTimeImmutable('2026-03-03 17:31:00', new \DateTimeZone('UTC')),
        );
        $this->entityManager->persist($timeRecord);
        $this->entityManager->flush();

        // 3) Check Monthly Timesheet displays all 3 planned blocks (03.03 also displays all 3 tracked blocks).
        $timesheetUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facility->getIdString(), $staffId->toString());
        $this->client->request('GET', $timesheetUrl);
        self::assertResponseIsSuccessful();
        $timesheetHtml = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('07:30', $timesheetHtml);
        self::assertStringContainsString('13:30', $timesheetHtml);
        self::assertStringContainsString('14:00', $timesheetHtml);
        self::assertStringContainsString('16:00', $timesheetHtml);
        // Appears for both Monday (planned 3rd block) and Tuesday (tracked 3rd block).
        self::assertGreaterThanOrEqual(2, substr_count($timesheetHtml, '16:15-17:30'));
    }

    public function testClearDatabaseVsFileZipWorkspaceUx(): void
    {
        $dbFacility = $this->createFacility('Kita DB Modus 10B', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $zipFacility = $this->createFacility('Kita ZIP Modus 10B', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);

        $admin = $this->createUser(
            email: 'admin.ux10b@example.test',
            displayName: 'Admin UX',
            plainPassword: 'Password1234!',
            role: UserRole::Admin,
        );

        $this->loginUserWithMfa($admin);

        // DB mode: everyday subnav omits "Arbeitsbereich / ZIP", Settings links to workspace mode switch.
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $dbFacility->getIdString()));
        self::assertResponseIsSuccessful();
        $subnavLinks = $crawler->filter('.facility-subnav .facility-subnav-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertNotContains('Arbeitsbereich / ZIP', $subnavLinks);
        self::assertStringContainsString('Speichermodus wechseln / ZIP-Backup erstellen', (string) $this->client->getResponse()->getContent());

        // FileZip mode: subnav includes "Arbeitsbereich / ZIP".
        $zipWorkspaceUrl = sprintf('/facilities/%s/workspace', $zipFacility->getIdString());
        $crawler = $this->client->request('GET', $zipWorkspaceUrl);
        self::assertResponseIsSuccessful();
        $zipSubnavLinks = $crawler->filter('.facility-subnav .facility-subnav-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertContains('Arbeitsbereich / ZIP', $zipSubnavLinks);

        // Initialize workspace in session and verify BOTH Upload and Download cards remain visible side by side.
        $initForm = $crawler->selectButton('Neuen leeren Arbeitsbereich starten')->form();
        $this->client->submit($initForm);
        self::assertResponseRedirects($zipWorkspaceUrl);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $loadedHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('ZIP-Datei hochladen &amp; weiterarbeiten', $loadedHtml);
        self::assertStringContainsString('Aktuellen Stand als ZIP herunterladen', $loadedHtml);
    }

    public function testTeamScheduleVisibilityToggleAndPublicDisplayNameMasking(): void
    {
        $facility = $this->createFacility('Kita Datenschutz 10B', FacilityType::Kita, 2026);
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Sonnengruppe', 1);
        $this->entityManager->flush();

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Sonnengruppe', 1),
        ], [
            $this->makeStaff($staffAId, 'Lukas Eigen', 'PN-SELF-01', 'L.E.', $areaId, 1),
            $this->makeStaff($staffBId, 'Anna Mustermann', 'PN-SECRET-99', 'A.M.', $areaId, 2),
        ], [
            (new WeekScheduleRecord(
                weekNumber: 10,
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffAId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 13, 30)),
                        ],
                    ),
                    new EmployeeWeekRecord(
                        staffId: $staffBId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                        ],
                    ),
                ],
            ))->markPublished(new \DateTimeImmutable('2026-03-01 08:00:00', new \DateTimeZone('UTC'))),
        ]);

        $employeeA = $this->createUser(
            email: 'lukas.privacy@example.test',
            displayName: 'Lukas Eigen',
            plainPassword: 'Password1234!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAId,
        );

        $this->loginUserWithMfa($employeeA);

        // 1) Default (employeesCanViewTeamSchedule = true): colleague is shown ONLY as "A.M." without full name or personnel number.
        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());
        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $weekHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('A.M.', $weekHtml);
        self::assertStringContainsString('08:00', $weekHtml);
        self::assertStringNotContainsString('Anna Mustermann', $weekHtml);
        self::assertStringNotContainsString('PN-SECRET-99', $weekHtml);

        $areaScheduleUrl = sprintf('/facilities/%s/reports/areas/2026/10', $facility->getIdString());
        $this->client->request('GET', $areaScheduleUrl);
        self::assertResponseIsSuccessful();
        $areaHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('A.M.', $areaHtml);
        self::assertStringNotContainsString('Anna Mustermann', $areaHtml);
        self::assertStringNotContainsString('PN-SECRET-99', $areaHtml);

        // 2) Toggle employeesCanViewTeamSchedule = false -> employee sees ONLY own row, zero colleagues.
        $managedFacility = $this->entityManager->find(FacilityEntity::class, $facility->getIdString());
        self::assertInstanceOf(FacilityEntity::class, $managedFacility);
        $managedFacility->updateSettings(
            name: $managedFacility->getName(),
            type: $managedFacility->getType(),
            planningYear: 2026,
            breakCalculationMode: $managedFacility->getBreakCalculationMode(),
            defaultViewDetailLevel: $managedFacility->getDefaultViewDetailLevel(),
            employeesCanViewTeamSchedule: false,
        );
        $this->entityManager->flush();

        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $restrictedWeekHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Lukas Eigen', $restrictedWeekHtml);
        self::assertStringNotContainsString('A.M.', $restrictedWeekHtml);
        self::assertStringNotContainsString('Anna Mustermann', $restrictedWeekHtml);

        $this->client->request('GET', $areaScheduleUrl);
        self::assertResponseIsSuccessful();
        $restrictedAreaHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Lukas Eigen', $restrictedAreaHtml);
        self::assertStringNotContainsString('A.M.', $restrictedAreaHtml);
        self::assertStringNotContainsString('Anna Mustermann', $restrictedAreaHtml);
    }

    public function testDirectSwapShiftAdjustmentAndNotificationBellWorkflow(): void
    {
        $facility = $this->createFacility('Kita Tausch & Glocke 10B', FacilityType::Kita, 2026);
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Sterngruppe', 1);
        $this->entityManager->flush();

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Sterngruppe', 1),
        ], [
            $this->makeStaff($staffAId, 'Clara Eins', 'PN-301', 'C.E.', $areaId, 1),
            $this->makeStaff($staffBId, 'Berta Zwei', 'PN-302', 'B.Z.', $areaId, 2),
        ], [
            new WeekScheduleRecord(
                weekNumber: 10,
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffAId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)),
                        ],
                    ),
                    new EmployeeWeekRecord(
                        staffId: $staffBId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(10, 0, 16, 0)),
                        ],
                    ),
                ],
            ),
        ]);

        $employeeA = $this->createUser(
            email: 'clara.10b@example.test',
            displayName: 'Clara Eins',
            plainPassword: 'Password1234!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAId,
        );
        $employeeB = $this->createUser(
            email: 'berta.10b@example.test',
            displayName: 'Berta Zwei',
            plainPassword: 'Password1234!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffBId,
        );
        $planer = $this->createUser(
            email: 'planer.10b@example.test',
            displayName: 'Planer Stern',
            plainPassword: 'Password1234!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaId],
        );
        $leitung = $this->createUser(
            email: 'leitung.10b@example.test',
            displayName: 'Leitung Stern',
            plainPassword: 'Password1234!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        // --- Part 1: Direct Shift Swap (A -> B), B rejects with reason -> A receives notification ---
        $this->loginUserWithMfa($employeeA);
        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        $swapForm = $crawler->filter('[data-direct-swap-form]')->form([
            'type' => 'shift_swap',
            'work_date' => '2026-03-02',
            'partner_work_date' => '2026-03-02',
            'initiator_staff_id' => $staffAId->toString(),
            'partner_staff_id' => $staffBId->toString(),
            'initiator_block1_start' => '10:00',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '08:00',
            'partner_block1_end' => '14:00',
            'reason' => 'Arzttermin am Morgen',
        ]);
        $this->client->submit($swapForm);
        self::assertResponseRedirects();

        // B logs in -> bell badge shows 1 unread notification and /notifications lists the swap request.
        $this->loginUserWithMfa($employeeB);
        $crawler = $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        $bNotifHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Benachrichtigungen (1 ungelesen)', $bNotifHtml);
        self::assertStringContainsString('Arzttermin am Morgen', $bNotifHtml);

        // B visits /schedule/changes and rejects with reason.
        $changesUrl = sprintf('/facilities/%s/schedule/changes', $facility->getIdString());
        $crawler = $this->client->request('GET', $changesUrl);
        self::assertResponseIsSuccessful();
        $rejectForm = $crawler->filter('dialog[id^="reject-partner-"] form')->form([
            'decision_reason' => 'Kann morgens nicht uebernehmen',
        ]);
        $this->client->submit($rejectForm);
        self::assertResponseRedirects($changesUrl);

        // A logs in -> sees rejection notification with reason in /notifications.
        $this->loginUserWithMfa($employeeA);
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        $aNotifHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Benachrichtigungen (1 ungelesen)', $aNotifHtml);
        self::assertStringContainsString('Kann morgens nicht uebernehmen', $aNotifHtml);

        // Capture A's notification ID for isolation test later.
        /** @var NotificationEntity|null $aNotification */
        $aNotification = $this->entityManager->getRepository(NotificationEntity::class)->findOneBy([
            'recipientUserId' => $employeeA->getIdString(),
        ]);
        self::assertInstanceOf(NotificationEntity::class, $aNotification);

        // --- Part 2: Direct Shift Adjustment (A shifts 08:00-14:00 -> 09:00-15:00 on 2026-03-03) ---
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $adjustForm = $crawler->filter('[data-direct-adjust-form]')->form([
            'type' => 'shift_adjustment',
            'work_date' => '2026-03-03',
            'initiator_staff_id' => $staffAId->toString(),
            'initiator_block1_start' => '09:00',
            'initiator_block1_end' => '15:00',
            'reason' => 'Spaeterer Beginn wegen Kinderarzt',
        ]);
        $this->client->submit($adjustForm);
        self::assertResponseRedirects();

        // Area-matching Planer received notification!
        $this->loginUserWithMfa($planer);
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        $planerNotifHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Benachrichtigungen (1 ungelesen)', $planerNotifHtml);
        self::assertStringContainsString('09:00-15:00', $planerNotifHtml);
        self::assertStringContainsString('Spaeterer Beginn wegen Kinderarzt', $planerNotifHtml);

        // Leitung also received notification and approves the shift adjustment!
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Benachrichtigungen (1 ungelesen)', (string) $this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', $changesUrl);
        self::assertResponseIsSuccessful();
        $approveForm = $crawler->filter('form[action$="/approve"]')->form();
        $this->client->submit($approveForm);
        self::assertResponseRedirects($changesUrl);

        // Verify schedule is updated to 09:00-15:00 on Tuesday (day 2, 2026-03-03).
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $updatedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($updatedSnapshot);

        $tuesdayEntry = null;
        foreach ($updatedSnapshot->weeks as $week) {
            if ($week->weekNumber !== 10) {
                continue;
            }
            foreach ($week->employeeRows as $row) {
                if ($row->staffId->equals($staffAId)) {
                    $tuesdayEntry = $row->days[2] ?? null;
                }
            }
        }
        self::assertNotNull($tuesdayEntry);
        self::assertNotNull($tuesdayEntry->block1);
        self::assertSame(9, $tuesdayEntry->block1->startHour);
        self::assertSame(0, $tuesdayEntry->block1->startMinute);
        self::assertSame(15, $tuesdayEntry->block1->endHour);
        self::assertSame(0, $tuesdayEntry->block1->endMinute);

        // Verify Employee A received the approval notification!
        $this->loginUserWithMfa($employeeA);
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        $aAfterApprovalHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Benachrichtigungen (2 ungelesen)', $aAfterApprovalHtml);
        self::assertStringContainsString('09:00-15:00', $aAfterApprovalHtml);

        // --- Part 3: Notification isolation - User B cannot mark User A's notification as read ---
        $this->loginUserWithMfa($employeeB);
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();

        /** @var SessionFactoryInterface $sessionFactory */
        $sessionFactory = static::getContainer()->get('session.factory');
        $session = $sessionFactory->createSession();
        $cookie = $this->client->getCookieJar()->get($session->getName());
        if ($cookie !== null) {
            $session->setId($cookie->getValue());
        }
        $session->start();
        $syntheticRequest = new Request();
        $syntheticRequest->setSession($session);
        /** @var RequestStack $requestStack */
        $requestStack = static::getContainer()->get('request_stack');
        $requestStack->push($syntheticRequest);
        try {
            /** @var CsrfTokenManagerInterface $csrfManager */
            $csrfManager = static::getContainer()->get('security.csrf.token_manager');
            $validTokenForOtherNotif = $csrfManager->getToken('notification_read_'.$aNotification->getId())->getValue();
        } finally {
            $requestStack->pop();
            $session->save();
        }

        $this->client->request('POST', sprintf('/notifications/%s/read', $aNotification->getId()), [
            '_token' => $validTokenForOtherNotif,
            'filter' => 'unread',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Verify ShiftChangeProposalEntity persisted cleanly.
        $proposals = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findAll();
        self::assertCount(2, $proposals);
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     * @param list<StaffMemberRecord>   $staffMembers
     * @param list<WeekScheduleRecord>  $weeks
     */
    private function seedWorkspace(
        FacilityEntity $facility,
        array $areas,
        array $staffMembers,
        array $weeks,
    ): void {
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: $facility->getPlanningYear(),
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: $staffMembers,
            weeks: $weeks,
        );

        $workspaceRepo->save($snapshot);
    }

    private function makeStaff(
        StaffId $id,
        string $displayName,
        string $personnelNumber,
        ?string $shortName,
        AreaId $areaId,
        int $sortOrder,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $displayName,
            personnelNumber: $personnelNumber,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
            shortName: $shortName,
        );
    }
}
