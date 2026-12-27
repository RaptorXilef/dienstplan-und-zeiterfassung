<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DailyDistributionMode;
use App\ShiftPlanning\Domain\ShiftValidationErrorCode;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;

final class ScheduleWorkflowTest extends DatabaseWebTestCase
{
    public function testDatabaseModePreviewSaveReloadAndMultiWeekCarryover(): void
    {
        $facility = $this->createFacility('Kita Wochenplan DB', FacilityType::Kita, 2026);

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

    public function testPlanningCellStatesWeekdayProfileCrossWeekRestAndPublishWithWarnings(): void
    {
        $facility = $this->createFacility('Kita Phase 24A', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Teilzeit',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 32.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
        ));

        $leitung = $this->createUser(
            email: 'leitung-24a@example.test',
            displayName: 'Leitung 24A',
            plainPassword: 'Password24a123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // 1. Configure custom weekday target profile (Mo-Do 6h, Fr 8h = 32h) via staff edit form
        $editCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseIsSuccessful();
        $staffEditToken = (string) $editCrawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staff->id->toString()), [
            '_token' => $staffEditToken,
            'display_name' => 'Clara Teilzeit',
            'weekly_work_days' => '5',
            'weekly_hours' => '32.0',
            'default_distribution_mode' => DailyDistributionMode::CustomFixed->value,
            'default_fixed_weekday_hours' => [
                '1' => '6.0',
                '2' => '6.0',
                '3' => '6.0',
                '4' => '6.0',
                '5' => '8.0',
            ],
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();

        // 2. Load KW 10/2026: verify planning toolbar, live <progress> bar, and exact per-weekday targets
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-planning-toolbar]');
        self::assertSelectorExists('[data-planning-tool="select"]');
        self::assertSelectorExists('[data-planning-tool="pin"]');
        self::assertSelectorExists('[data-planning-tool="eraser"]');
        self::assertSelectorExists('[data-auto-duration-toggle]');
        self::assertSelectorExists('[data-planning-undo]');
        self::assertSelectorExists('[data-planning-redo]');
        self::assertSelectorExists('[data-live-warning-panel]');
        self::assertSelectorExists('[data-hours-progress]');
        self::assertSelectorExists('#schedule-publish-warnings-dialog');

        $dailyTargetsJson = (string) $crawler->filter('[data-employee-row]')->attr('data-daily-targets');
        /** @var array<int, int> $dailyTargets */
        $dailyTargets = json_decode($dailyTargetsJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(360, $dailyTargets[1]);
        self::assertSame(360, $dailyTargets[4]);
        self::assertSame(480, $dailyTargets[5]);

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // 3. Save manual (Mon), pinned (Tue), auto (Wed), empty (Thu/Fri) and verify reload & protection
        $savePayload = [
            'detailLevel' => 6,
            'rows' => [
                [
                    'staffId' => $staff->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '07:00', 'block1End' => '13:00', 'planningStatus' => 'manual'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '09:00', 'block1End' => '15:00', 'planningStatus' => 'pinned'],
                        '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '14:00', 'autoGenerated' => true, 'planningStatus' => 'auto'],
                    ],
                ],
            ],
        ];
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/10/save', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $reloaded = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('manual', $reloaded->filter('[data-day-cell][data-day="1"]')->attr('data-planning-status'));
        self::assertSame('pinned', $reloaded->filter('[data-day-cell][data-day="2"]')->attr('data-planning-status'));
        self::assertSame('auto', $reloaded->filter('[data-day-cell][data-day="3"]')->attr('data-planning-status'));
        self::assertSame('auto', $reloaded->filter('[data-day-cell][data-day="4"]')->attr('data-planning-status'));

        // Re-roll auto shifts must NEVER overwrite manual (Mon 07:00) or pinned (Tue 09:00)
        $fillPayload = [
            'detailLevel' => 6,
            'replaceAutoGenerated' => true,
            'variationSeed' => 1,
            'rows' => $savePayload['rows'],
        ];
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/10/fill-remaining', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($fillPayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, schedule: array<string, mixed>} $fillData */
        $fillData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($fillData['ok']);
        $filledRow = $fillData['schedule']['rows'][0];
        self::assertSame('07:00', $filledRow['days']['1']['block1']['start']);
        self::assertSame('manual', $filledRow['days']['1']['planningStatus']);
        self::assertSame('09:00', $filledRow['days']['2']['block1']['start']);
        self::assertSame('pinned', $filledRow['days']['2']['planningStatus']);

        // Clearing Tue resets cell back to auto
        $clearPayload = [
            'detailLevel' => 6,
            'rows' => [
                [
                    'staffId' => $staff->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '07:00', 'block1End' => '13:00', 'planningStatus' => 'manual'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => null, 'block1End' => null, 'planningStatus' => 'auto'],
                    ],
                ],
            ],
        ];
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/10/save', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($clearPayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{saved: bool, schedule: array<string, mixed>} $clearData */
        $clearData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('auto', $clearData['schedule']['rows'][0]['days']['2']['planningStatus']);

        // 4. Cross-week rest violation across year boundary: Sun KW 53/2026 ends 22:00 -> Mon KW 1/2027 starts 07:30 (< 11h)
        $kw53Crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/53?detail=6&weekend=1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $kw53Token = (string) $kw53Crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/53/save', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $kw53Token],
            content: json_encode([
                'detailLevel' => 6,
                'showWeekend' => true,
                'rows' => [
                    [
                        'staffId' => $staff->id->toString(),
                        'days' => [
                            '7' => ['dayOfWeek' => 7, 'block1Start' => '14:00', 'block1End' => '22:00'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $kw1Crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $kw1Token = (string) $kw1Crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2027/1/save', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $kw1Token],
            content: json_encode([
                'detailLevel' => 6,
                'rows' => [
                    [
                        'staffId' => $staff->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => '13:30', 'planningStatus' => 'pinned'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $kw1Reloaded = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('warnings', $kw1Reloaded->filter('[data-live-warning-panel]')->attr('data-warning-state'));
        self::assertSelectorTextContains('[data-live-warning-panel]', 'Vorwoche So -> Mo');

        // 5. Publish with active warnings using confirm_warnings=1 succeeds and freezes pinned -> manual
        $publishToken = (string) $kw1Reloaded->filter('#schedule-publish-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/schedule/2027/1/publish', $facility->getIdString()), [
            '_token' => $publishToken,
            'confirm_warnings' => '1',
            'detail' => '6',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $afterPublish = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('manual', $afterPublish->filter('[data-day-cell][data-day="1"]')->attr('data-planning-status'));
    }

    public function testPlanningIntelligenceCoverageFairnessGhostHintsAndRoleIsolation(): void
    {
        $facility = $this->createFacility('Kita Phase 24B-2', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Intelligenz',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
        ));

        $leitung = $this->createUser(
            email: 'leitung-24b2@example.test',
            displayName: 'Leitung 24B-2',
            plainPassword: 'Password24b2!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'mitarbeiter-24b2@example.test',
            displayName: 'Berta Intelligenz',
            plainPassword: 'Password24b2!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
        );

        $this->client->loginUser($leitung);

        // Save KW 53/2026: Mon early shift (06:00-14:00), Tue sick leave (must NOT leak ghost), Wed late shift (09:30-17:30)
        $kw53Crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/53?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $kw53Token = (string) $kw53Crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/53/save', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $kw53Token],
            content: json_encode([
                'detailLevel' => 6,
                'rows' => [
                    [
                        'staffId' => $staff->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '06:00', 'block1End' => '14:00'],
                            '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '16:00', 'dayNote' => 'Krank'],
                            '3' => ['dayOfWeek' => 3, 'block1Start' => '09:30', 'block1End' => '17:30'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // Load KW 01/2027 in editable Planungsmodus
        $this->entityManager->clear();
        $kw1Crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $matrix = $kw1Crawler->filter('[data-schedule-matrix]');
        self::assertNotSame('', (string) $matrix->attr('data-coverage-slots'));
        self::assertNotSame('', (string) $matrix->attr('data-coverage-rules'));
        self::assertStringContainsString('2026', (string) $matrix->attr('data-fairness-window-label'));
        self::assertSelectorExists('[data-coverage-slots-bar][data-day="1"]');
        self::assertSelectorExists('[data-coverage-dialog-open]');
        self::assertSelectorExists('#schedule-live-coverage-dialog');
        self::assertSelectorExists('[data-fairness-badge]');
        self::assertSelectorExists('[data-ghost-hints-toggle]');
        self::assertSelectorExists('[data-ghost-copy-week]');
        self::assertSelectorExists('[data-ghost-copy-row]');
        self::assertSelectorExists('#schedule-replacement-dialog');
        self::assertSelectorExists('[data-cell-replacement-btn]');

        // Historical fairness baseline across year boundary: 1 early + 1 late from KW 53/2026
        $rowNode = $kw1Crawler->filter('[data-employee-row]');
        self::assertSame('1', $rowNode->attr('data-fairness-base-early'));
        self::assertSame('1', $rowNode->attr('data-fairness-base-late'));
        self::assertNotSame('', (string) $rowNode->attr('data-scheduling-profile'));

        // Cross-year previous-week ghost hints: Mon populated, Tue sick day strictly omitted
        $monCell = $kw1Crawler->filter('[data-day-cell][data-day="1"]');
        self::assertSame('06:00', $monCell->attr('data-prev-block1-start'));
        self::assertSame('14:00', $monCell->attr('data-prev-block1-end'));
        self::assertCount(1, $monCell->filter('[data-ghost-hint]'));

        $tueCell = $kw1Crawler->filter('[data-day-cell][data-day="2"]');
        self::assertNull($tueCell->attr('data-prev-block1-start'));
        self::assertCount(0, $tueCell->filter('[data-ghost-hint]'));

        // Publish KW 01/2027 so ROLE_MITARBEITER can view it
        $publishToken = (string) $kw1Crawler->filter('#schedule-publish-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/schedule/2027/1/publish', $facility->getIdString()), [
            '_token' => $publishToken,
            'confirm_warnings' => '1',
            'detail' => '6',
        ]);
        self::assertResponseRedirects();

        // Aushangmodus (?view=simple) must strictly omit all 24B-2 planning intelligence controls
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1?view=simple', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-coverage-slots-bar]');
        self::assertSelectorNotExists('[data-fairness-badge]');
        self::assertSelectorNotExists('[data-ghost-hints-toggle]');
        self::assertSelectorNotExists('[data-ghost-hint]');
        self::assertSelectorNotExists('#schedule-replacement-dialog');
        self::assertSelectorNotExists('[data-cell-replacement-btn]');

        // ROLE_MITARBEITER standard view must strictly omit all 24B-2 controls and metadata
        $this->client->loginUser($employee);
        $empCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertNull($empCrawler->filter('[data-schedule-matrix]')->attr('data-coverage-slots'));
        self::assertSelectorNotExists('[data-coverage-slots-bar]');
        self::assertSelectorNotExists('[data-fairness-badge]');
        self::assertSelectorNotExists('[data-ghost-hints-toggle]');
        self::assertSelectorNotExists('[data-ghost-hint]');
        self::assertSelectorNotExists('#schedule-replacement-dialog');
        self::assertSelectorNotExists('[data-cell-replacement-btn]');
        self::assertNull($empCrawler->filter('[data-employee-row]')->attr('data-scheduling-profile'));
        self::assertNull($empCrawler->filter('[data-day-cell][data-day="1"]')->attr('data-prev-block1-start'));
    }

    public function testPhase25aThreeViewModesLiveCoveragePayloadDeclutteredLegendAndServerRevision(): void
    {
        $facility = $this->createFacility('Kita Phase 25A', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $leadStaff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Leitung',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));
        $colleagueStaff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'David Erzieher',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 35.0,
        ));

        $leitung = $this->createUser(
            email: 'leitung-25a@example.test',
            displayName: 'Clara Leitung',
            plainPassword: 'Password25a123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $leadStaff->id,
        );
        $employee = $this->createUser(
            email: 'employee-25a@example.test',
            displayName: 'David Erzieher',
            plainPassword: 'Password25a123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $colleagueStaff->id,
        );

        $this->client->loginUser($leitung);
        $baseUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());

        // 1. Planungsmodus: 3 flat modes, direct Drucken / PDF link, NO Jahr|Monat|Woche switcher in header,
        //    live coverage rules + serverRevision + userKey + live dialog + recovery banner
        $planCrawler = $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();

        $modeSwitcher = $planCrawler->filter('[data-schedule-mode-switcher]');
        self::assertCount(1, $modeSwitcher);
        self::assertStringContainsString('Planungsmodus', $modeSwitcher->text());
        self::assertStringContainsString('Einzelansicht', $modeSwitcher->text());
        self::assertStringContainsString('Druck & Aushang', $modeSwitcher->text());
        self::assertSelectorExists('[data-direct-print-pdf-link]');
        self::assertSelectorNotExists('[data-personal-period-switcher]');
        self::assertSelectorExists('[data-coverage-dialog-open]');
        self::assertSelectorExists('#schedule-live-coverage-dialog');
        self::assertSelectorExists('[data-local-draft-banner]');
        self::assertSelectorExists('[data-offline-pill]');

        $matrixEl = $planCrawler->filter('[data-schedule-matrix]');
        $initialRevision = (string) $matrixEl->attr('data-server-revision');
        self::assertNotSame('', $initialRevision);
        self::assertNotSame('', (string) $matrixEl->attr('data-user-key'));
        $rulesJson = (string) $matrixEl->attr('data-coverage-rules');
        /** @var list<array<string, mixed>> $decodedRules */
        $decodedRules = json_decode($rulesJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(3, $decodedRules);

        // Preview MUST NOT mutate persisted serverRevision; Save MUST update serverRevision and render decluttered code legend with (i) tooltip
        $csrfToken = (string) $matrixEl->attr('data-csrf-token');
        $payload = [
            'detailLevel' => 3,
            'rows' => [
                [
                    'staffId' => $leadStaff->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '16:00'],
                        '2' => ['dayOfWeek' => 2, 'dayNote' => 'U'],
                    ],
                ],
                [
                    'staffId' => $colleagueStaff->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '08:30', 'block1End' => '16:00'],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            $baseUrl.'/preview',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{schedule: array{serverRevision: string}} $previewResp */
        $previewResp = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($initialRevision, $previewResp['schedule']['serverRevision']);

        $this->client->request(
            'POST',
            $baseUrl.'/save',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{schedule: array{serverRevision: string}} $saveResp */
        $saveResp = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame($initialRevision, $saveResp['schedule']['serverRevision']);

        $reloadedCrawler = $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();
        $legend = $reloadedCrawler->filter('[data-used-codes-legend]');
        self::assertStringContainsString('= Urlaub', $legend->text());
        self::assertStringNotContainsString('Urlaub -1 | +/- 0', $legend->text());
        self::assertGreaterThanOrEqual(1, $legend->filter('[data-info-tip-panel]')->count());
        self::assertStringContainsString('Urlaubskonto: -1 Tag', $legend->filter('[data-info-tip-panel]')->first()->text());

        // 2. Einzelansicht (?view=personal&staff=...): has Woche|Monat|Jahr + employee selector, zero planning controls
        $this->client->request('GET', $baseUrl.'?view=personal&staff='.$colleagueStaff->id->toString());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-personal-schedule-view]');
        self::assertSelectorExists('[data-personal-staff-select]');
        self::assertSelectorExists('[data-personal-period-switcher]');
        self::assertSelectorTextContains('[data-personal-period-switcher]', 'Woche');
        self::assertSelectorTextContains('[data-personal-period-switcher]', 'Monat');
        self::assertSelectorTextContains('[data-personal-period-switcher]', 'Jahr');
        self::assertSelectorTextContains('h1', 'David Erzieher');
        self::assertSelectorNotExists('[data-schedule-matrix]');
        self::assertSelectorNotExists('[data-coverage-slots-bar]');
        self::assertSelectorNotExists('[data-local-draft-banner]');

        // 3. Druck & Aushang (?view=simple&layout=compact|detail): flat 2-option layout switch + Drucken + PDF speichern
        $this->client->request('GET', $baseUrl.'?view=simple&layout=detail');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-simple-schedule-view][data-print-layout="detail"]');
        self::assertSelectorExists('[data-print-layout-switcher]');
        self::assertSelectorTextContains('[data-print-layout-switcher]', 'Kompakt (Aushang)');
        self::assertSelectorTextContains('[data-print-layout-switcher]', 'Detail-Plan');
        self::assertSelectorExists('[data-detail-print-sheet]');
        self::assertSelectorExists('button[data-print-trigger]');
        self::assertSelectorExists('[data-normal-pdf-link]');
        self::assertSelectorExists('[data-simple-pdf-link]');
        self::assertSelectorNotExists('[data-coverage-slots-bar]');
        self::assertSelectorNotExists('[data-local-draft-banner]');

        // 4. ROLE_MITARBEITER: stays on simple employee view without 3-mode planner switcher or planning metadata
        $this->client->loginUser($employee);
        $empCrawler = $this->client->request('GET', $baseUrl.'?view=personal&staff='.$leadStaff->id->toString());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-schedule-mode-switcher]');
        self::assertSelectorNotExists('[data-personal-schedule-view]');
        self::assertNull($empCrawler->filter('[data-schedule-matrix]')->attr('data-coverage-rules'));
        self::assertNull($empCrawler->filter('[data-schedule-matrix]')->attr('data-server-revision'));
        self::assertSelectorNotExists('#schedule-live-coverage-dialog');
        self::assertSelectorNotExists('[data-local-draft-banner]');
    }
}
