<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;

final class ScheduleFillRemainingTest extends DatabaseWebTestCase
{
    public function testDatabaseModeFillRemainingPreservesUnsavedManualShiftsAndAbsencesWithoutPersisting(): void
    {
        $facility = $this->createFacility('Kita Fill DB', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Eins', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Zwei', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma3 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Drei', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $earlyTypeId = $baseConfig->shiftTypes[0]->id;
        $lateTypeId = $baseConfig->shiftTypes[4]->id;
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord('rule-early', 'Fruehdienst', null, [1, 2, 3, 4, 5], $earlyTypeId, 6, 15, 7, 30, 1, null, 1, 1),
            new StaffingRuleRecord('rule-late', 'Spaetdienst', null, [1, 2, 3, 4, 5], $lateTypeId, 16, 30, 17, 30, 1, null, 1, 1),
        ]);
        $workspaceRepo->save($snapshot->withAutomationConfig($config));

        $leitung = $this->createUser('leitung-fill-db@example.test', 'Leitung Fill', 'PasswordFill1!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);

        // Load KW 5 schedule matrix
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/5?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-schedule-fill-remaining]');
        // Non-blocking coverage warning banner is visible when rules are currently violated
        self::assertSelectorExists('[data-coverage-warning-banner]');

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // Planner enters 2 custom manual shifts + 1 employee on Urlaub in the browser (NOT saved yet)
        $draftPayload = [
            'detailLevel' => 6,
            'rows' => [
                [
                    'staffId' => $ma1->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'dayNote' => 'Urlaub'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:15', 'block1End' => '16:45'],
                    ],
                ],
                [
                    'staffId' => $ma2->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '07:45', 'block1End' => '16:15'],
                    ],
                ],
                [
                    'staffId' => $ma3->id->toString(),
                    'days' => [],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/5/fill-remaining', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($draftPayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, assignedShiftsCount: int, preservedManualShiftsCount: int, preservedAbsencesCount: int, summaryMessage: string, schedule: array<string, mixed>} $fillData */
        $fillData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($fillData['ok']);
        self::assertGreaterThan(0, $fillData['assignedShiftsCount']);
        self::assertSame(2, $fillData['preservedManualShiftsCount']);
        self::assertGreaterThanOrEqual(1, $fillData['preservedAbsencesCount']);
        self::assertStringContainsString('manuelle Dienste beibehalten', $fillData['summaryMessage']);

        /** @var array<string, array<string, mixed>> $rowsById */
        $rowsById = [];
        foreach ($fillData['schedule']['rows'] as $row) {
            $rowsById[$row['staffId']] = $row;
        }

        // Assert MA1 Mon Urlaub untouched and Tue 08:15-16:45 untouched
        self::assertSame('Urlaub', $rowsById[$ma1->id->toString()]['days']['1']['dayNote']);
        self::assertNull($rowsById[$ma1->id->toString()]['days']['1']['block1']);
        self::assertSame('08:15', $rowsById[$ma1->id->toString()]['days']['2']['block1']['start']);
        self::assertSame('16:45', $rowsById[$ma1->id->toString()]['days']['2']['block1']['end']);

        // Assert MA2 Mon 07:45-16:15 untouched
        self::assertSame('07:45', $rowsById[$ma2->id->toString()]['days']['1']['block1']['start']);
        self::assertSame('16:15', $rowsById[$ma2->id->toString()]['days']['1']['block1']['end']);

        // Assert open employee MA3 was automatically scheduled
        self::assertNotNull($rowsById[$ma3->id->toString()]['days']['1']['block1']);

        // Assert DB was NOT mutated by /fill-remaining until explicit /save!
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
    }

    public function testFillRemainingPromotesEditedAutoCellToManualWhileKeepingUnchangedUnpinAuto(): void
    {
        $facility = $this->createFacility('Kita Fill M3', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA M3 Eins', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA M3 Zwei', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $earlyTypeId = $baseConfig->shiftTypes[0]->id;
        $lateTypeId = $baseConfig->shiftTypes[4]->id;
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord('rule-early', 'Fruehdienst', null, [1, 2, 3, 4, 5], $earlyTypeId, 6, 15, 7, 30, 1, null, 1, 1),
            new StaffingRuleRecord('rule-late', 'Spaetdienst', null, [1, 2, 3, 4, 5], $lateTypeId, 16, 30, 17, 30, 1, null, 1, 1),
        ]);

        // Pre-existing saved week 5 with Auto shifts for MA1 on Mon & Tue (06:15-14:45)
        $existingWeek5 = new WeekScheduleRecord(
            weekNumber: 5,
            employeeRows: [
                new EmployeeWeekRecord($ma1->id, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(6, 15, 14, 45),
                        autoGenerated: true,
                        planningState: PlanningCellState::Auto,
                    ),
                    2 => new DayEntryRecord(
                        dayOfWeek: 2,
                        block1: new ShiftBlockRecord(6, 15, 14, 45),
                        autoGenerated: true,
                        planningState: PlanningCellState::Auto,
                    ),
                ]),
            ],
        );
        $workspaceRepo->save($snapshot->withAutomationConfig($config)->withWeeks([$existingWeek5]));

        $leitung = $this->createUser('leitung-fill-m3@example.test', 'Leitung M3', 'PasswordFillM3!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/5?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // Mon: user edited cell (09:15-17:15) while payload carries stale planningStatus: "auto" and autoGenerated: false -> MUST promote to Manual and NOT be overwritten!
        // Tue: user explicitly unpinned without editing (same 06:15-14:45, planningStatus: "auto", autoGenerated: false) -> MUST remain Auto and replaceable!
        $payload = [
            'detailLevel' => 6,
            'replaceAutoGenerated' => true,
            'rows' => [
                [
                    'staffId' => $ma1->id->toString(),
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '09:15',
                            'block1End' => '17:15',
                            'planningStatus' => 'auto',
                            'autoGenerated' => false,
                        ],
                        '2' => [
                            'dayOfWeek' => 2,
                            'block1Start' => '06:15',
                            'block1End' => '14:45',
                            'planningStatus' => 'auto',
                            'autoGenerated' => false,
                        ],
                    ],
                ],
                [
                    'staffId' => $ma2->id->toString(),
                    'days' => [],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/5/fill-remaining', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, preservedManualShiftsCount: int, schedule: array{rows: list<array<string, mixed>>}} $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data['ok']);
        self::assertSame(1, $data['preservedManualShiftsCount'], 'Only the edited Monday cell should count as manual; unchanged Tuesday unpin stays auto.');

        $rowsById = [];
        foreach ($data['schedule']['rows'] as $row) {
            $rowsById[$row['staffId']] = $row;
        }

        // Edited Monday cell promoted to manual and preserved verbatim
        self::assertSame('09:15', $rowsById[$ma1->id->toString()]['days']['1']['block1']['start']);
        self::assertSame('17:15', $rowsById[$ma1->id->toString()]['days']['1']['block1']['end']);
        self::assertSame('manual', $rowsById[$ma1->id->toString()]['days']['1']['planningStatus']);
        self::assertFalse($rowsById[$ma1->id->toString()]['days']['1']['autoGenerated']);

        // Unchanged Tuesday cell stayed auto (not promoted to manual)
        self::assertSame('auto', $rowsById[$ma1->id->toString()]['days']['2']['planningStatus']);
    }

    public function testLegacySchemaSnapshotWithoutMonthlyLimitsDecodesCleanly(): void
    {
        $facility = $this->createFacility('Kita Fill Legacy', FacilityType::Kita, 2026);

        // Verify legacy schema 1.0 snapshot WITHOUT monthly limit fields decodes cleanly
        $serializer = new WorkspaceSnapshotSerializer();
        $legacyPayload = [
            'schema_version' => '1.0',
            'facility_id' => $facility->getIdString(),
            'planning_year' => 2026,
            'facility_name' => 'Legacy Kita',
            'facility_type' => 'kita',
            'break_calculation_setting' => 'minute_exact',
            'areas' => [],
            'staff_members' => [],
            'weeks' => [],
            'automation' => [
                'shift_types' => [
                    [
                        'id' => 'st-1',
                        'code' => 'spaetdienst',
                        'name' => 'Spaetdienst',
                        'start_hour' => 16,
                        'start_minute' => 30,
                        'end_hour' => 17,
                        'end_minute' => 30,
                        'sort_order' => 1,
                    ],
                ],
                'staffing_rules' => [],
                'week_templates' => [],
                'recurring_patterns' => [],
                'rolling_rotations' => [],
                'employee_profiles' => [
                    [
                        'staff_id' => '0195b6a0-0000-7000-8000-000000000999',
                        'auto_schedule_enabled' => true,
                        'allowed_weekdays' => [1, 2, 3, 4, 5],
                        'shift_allowances' => [
                            [
                                'shift_type_id' => 'st-1',
                                'allowed_weekdays' => [1, 2],
                                'preferred_weekdays' => [],
                                'min_per_week' => 0,
                                'target_per_week' => 1,
                                'max_per_week' => 2,
                            ],
                        ],
                    ],
                ],
                'fairness_policy' => [
                    'default_target_late_shifts_per_week' => 1,
                    'default_max_late_shifts_per_week' => 2,
                ],
            ],
        ];

        $decodedLegacy = $serializer->fromArray($legacyPayload);
        self::assertNotNull($decodedLegacy->automationConfig);
        self::assertNull($decodedLegacy->automationConfig->effectiveFairnessPolicy()->defaultMaxLateShiftsPerMonth);
        self::assertSame([], $decodedLegacy->automationConfig->effectiveFairnessPolicy()->defaultMaxLateShiftsPerWeekdayInMonth);
        self::assertNull($decodedLegacy->automationConfig->employeeProfiles[0]->shiftAllowances[0]->maxPerMonth);
        self::assertSame([], $decodedLegacy->automationConfig->employeeProfiles[0]->shiftAllowances[0]->maxPerWeekdayInMonth);
    }
}
