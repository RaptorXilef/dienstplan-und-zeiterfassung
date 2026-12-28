<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class AutomationModeAndLiveRecalcWorkflowTest extends DatabaseWebTestCase
{
    public function testRollingRosterConfigPersistenceRotationSkipAndLiveRecalculateLifecycle(): void
    {
        $facility = $this->createFacility('Kita Phase24D Live', FacilityType::Kita, 2026);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Nord'));
        $areaB = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Sued'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Nord',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staffB = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Nord',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staffC = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Sued',
            areaId: $areaB->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord('rule-24d-fd', 'Fruehdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 2, 1, true),
            new StaffingRuleRecord('rule-24d-sd', 'Spaetdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[4]->id, 16, 30, 17, 30, 1, null, 2, 1, true),
        ]);
        $workspaceRepo->save($snapshot->withAutomationConfig($config));

        $leitung = $this->createUser('leitung-24d@example.test', 'Leitung 24D', 'Password24D1!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);

        $facilityId = $facility->getIdString();

        // 1. Configure rolling roster track & default planning mode through Automation UI
        $autoCrawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityId));
        self::assertResponseIsSuccessful();

        $rotationToken = (string) $autoCrawler->filter('#rolling-rotations form[action$="/rotations/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/automation/rotations/save', $facilityId), [
            '_token' => $rotationToken,
            'name' => 'Fruehdienst-Rotation',
            'shift_type_id' => $baseConfig->shiftTypes[0]->id,
            'day_note' => 'FD-Roll',
            'anchor_week' => '20',
            'anchor_year' => '2026',
            'rotation_interval_weeks' => '1',
            'weekdays' => ['1', '2'],
            'participant_staff_ids' => [$staffA->id->toString(), $staffB->id->toString(), $staffC->id->toString()],
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();

        $modeToken = (string) $autoCrawler->filter('#rolling-rotations form[action$="/planning-mode/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/automation/planning-mode/save', $facilityId), [
            '_token' => $modeToken,
            'default_planning_mode' => 'rolling',
        ]);
        self::assertResponseRedirects();

        // Confirm DB persistence of anchorYear and defaultPlanningMode without migration
        $this->entityManager->clear();
        $reloaded = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloaded);
        self::assertNotNull($reloaded->automationConfig);
        self::assertSame(AutoPlanningMode::Rolling, $reloaded->automationConfig->defaultPlanningMode);
        self::assertCount(1, $reloaded->automationConfig->rollingRotations);
        self::assertSame(2026, $reloaded->automationConfig->rollingRotations[0]->anchorYear);
        self::assertSame(20, $reloaded->automationConfig->rollingRotations[0]->anchorWeek);

        // 2. Load KW 20 week UI -> toolbar exposes planning mode selector (default rolling), live toggle (OFF by default), reroll button
        $week20Url = sprintf('/facilities/%s/schedule/2026/20', $facilityId);
        $weekCrawler = $this->client->request('GET', $week20Url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-planning-mode-select]');
        self::assertSelectorExists('[data-live-auto-toggle]');
        self::assertSame('false', (string) $weekCrawler->filter('[data-live-auto-toggle]')->attr('aria-pressed'));
        self::assertSame('rolling', (string) $weekCrawler->filter('[data-schedule-matrix]')->attr('data-default-planning-mode'));
        $csrfKw20 = (string) $weekCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // 3. Call live-recalculate on KW 20 with Anna on Urlaub (Mon) and Anna Pinned (Tue 09:00-17:30) and Berta Manual (Wed 08:00-16:30)
        $liveUrl20 = sprintf('/facilities/%s/schedule/2026/20/live-recalculate', $facilityId);
        $this->client->request(
            'POST',
            $liveUrl20,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfKw20],
            content: json_encode([
                'planningMode' => 'rolling',
                'variationSeed' => 0,
                'rows' => [
                    [
                        'staffId' => $staffA->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'dayNote' => 'Urlaub', 'planningStatus' => 'manual'],
                            '2' => ['dayOfWeek' => 2, 'block1Start' => '09:00', 'block1End' => '17:30', 'planningStatus' => 'pinned', 'autoGenerated' => false],
                        ],
                    ],
                    [
                        'staffId' => $staffB->id->toString(),
                        'days' => [
                            '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '16:30', 'planningStatus' => 'manual', 'autoGenerated' => false],
                        ],
                    ],
                    ['staffId' => $staffC->id->toString(), 'days' => []],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $response20 = $this->client->getResponse();
        $cacheControl = strtolower((string) $response20->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);

        /** @var array{ok: bool, planningMode: string, changedCells: list<array{staffId: string, dayOfWeek: int}>, infoNotes: list<string>, schedule: array{rows: list<array<string, mixed>>}} $data20 */
        $data20 = json_decode((string) $response20->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data20['ok']);
        self::assertSame('rolling', $data20['planningMode']);
        self::assertNotEmpty($data20['changedCells']);
        self::assertNotEmpty($data20['infoNotes']);
        $joinedNotes = implode("\n", $data20['infoNotes']);
        self::assertStringContainsString('Anna Nord uebersprungen (Urlaub) -> Berta Nord zugeteilt', $joinedNotes);

        $rows20 = [];
        foreach ($data20['schedule']['rows'] as $row) {
            $rows20[$row['staffId']] = $row;
        }
        // Manual & Pinned cells remained 100% untouched!
        self::assertSame('Urlaub', $rows20[$staffA->id->toString()]['days']['1']['dayNote']);
        self::assertSame('09:00', $rows20[$staffA->id->toString()]['days']['2']['block1']['start']);
        self::assertSame('pinned', $rows20[$staffA->id->toString()]['days']['2']['planningStatus']);
        self::assertSame('08:00', $rows20[$staffB->id->toString()]['days']['3']['block1']['start']);
        self::assertSame('manual', $rows20[$staffB->id->toString()]['days']['3']['planningStatus']);
        // Berta took over KW 20 Monday rolling early track!
        self::assertSame('06:15', $rows20[$staffB->id->toString()]['days']['1']['block1']['start']);
        self::assertSame('FD-Roll', $rows20[$staffB->id->toString()]['days']['1']['dayNote']);
        self::assertTrue($rows20[$staffB->id->toString()]['days']['1']['autoGenerated']);

        // Strictly in-memory: DB MUST NOT be mutated before explicit Save!
        $this->entityManager->clear();
        $afterLiveRecalc = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterLiveRecalc);
        self::assertCount(0, $afterLiveRecalc->weeks, 'live-recalculate must NEVER persist to the database.');

        // 4. Verify KW 21 fair next-week progression (Berta primary in KW 21, no double-punishment)
        $week21Crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/21', $facilityId));
        self::assertResponseIsSuccessful();
        $csrfKw21 = (string) $week21Crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/21/live-recalculate', $facilityId),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfKw21],
            content: json_encode(['planningMode' => 'rolling', 'rows' => []], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{schedule: array{rows: list<array<string, mixed>>}} $data21 */
        $data21 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $rows21 = [];
        foreach ($data21['schedule']['rows'] as $row) {
            $rows21[$row['staffId']] = $row;
        }
        self::assertSame('FD-Roll', $rows21[$staffB->id->toString()]['days']['1']['dayNote']);
        self::assertSame('06:15', $rows21[$staffB->id->toString()]['days']['1']['block1']['start']);

        // 5. Simple view (?view=simple) omits all live-mode / planning toolbar controls!
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/20?view=simple', $facilityId));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-planning-toolbar]');
        self::assertSelectorNotExists('[data-live-auto-toggle]');
        self::assertSelectorNotExists('[data-planning-mode-select]');
    }

    public function testLiveRecalculateEnforcesStrictRbacAreaScopingCsrfValidationAndKioskIsolation(): void
    {
        $facilityA = $this->createFacility('Kita Sec A', FacilityType::Kita, 2026);
        /** @var UpdateFacilitySettingsHandler $updateFacilitySettings */
        $updateFacilitySettings = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $facilityA = $updateFacilitySettings->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facilityA->getId(),
            name: $facilityA->getName(),
            type: $facilityA->getType(),
            planningYear: $facilityA->getPlanningYear(),
            breakCalculationMode: $facilityA->getBreakCalculationMode(),
            defaultViewDetailLevel: $facilityA->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            punchDeviationPromptThresholdMinutes: 5,
            breakGracePeriodMinutes: 10,
            kioskCode: 'sec-24d-kiosk',
            updateKioskCode: true,
        ));
        $facilityB = $this->createFacility('Kita Sec B', FacilityType::Kita, 2026);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaNorth = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Nord'));
        $areaSouth = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Sued'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $northStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Nora Nord',
            areaId: $areaNorth->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));
        $southStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Sven Sued',
            areaId: $areaSouth->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));

        // Pre-seed a shift for southStaff in DB so we verify area-scoped planer cannot alter it!
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshotA = $workspaceRepo->load($facilityA->getId(), 2026);
        self::assertNotNull($snapshotA);
        $workspaceRepo->save($snapshotA->withWeeks([
            new WeekScheduleRecord(15, employeeRows: [
                new EmployeeWeekRecord($southStaff->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 15, 16, 45), autoGenerated: true, planningState: PlanningCellState::Auto),
                ]),
            ]),
        ]));

        $leitungA = $this->createUser('leitung-sec-a@example.test', 'Leitung A', 'PasswordSec1!', UserRole::Leitung, $facilityA->getId());
        $leitungB = $this->createUser('leitung-sec-b@example.test', 'Leitung B', 'PasswordSec1!', UserRole::Leitung, $facilityB->getId());
        $mitarbeiterA = $this->createUser('ma-sec-a@example.test', 'Nora Nord', 'PasswordSec1!', UserRole::Mitarbeiter, $facilityA->getId(), $northStaff->id);
        $planerNorth = $this->createUser(
            email: 'planer-nord@example.test',
            displayName: 'Planer Nord',
            plainPassword: 'PasswordSec1!',
            role: UserRole::Planer,
            facilityId: $facilityA->getId(),
            allowedAreaIds: [$areaNorth->getId()],
        );

        $liveUrl = sprintf('/facilities/%s/schedule/2026/15/live-recalculate', $facilityA->getIdString());
        $weekUrl = sprintf('/facilities/%s/schedule/2026/15', $facilityA->getIdString());

        // 1. Invalid / missing CSRF -> strictly 403 + Cache-Control: no-store, private
        $this->client->loginUser($leitungA);
        $crawlerA = $this->client->request('GET', $weekUrl);
        $csrfA = (string) $crawlerA->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'invalid-token'],
            content: json_encode(['rows' => []], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringContainsString('no-store', strtolower((string) $this->client->getResponse()->headers->get('Cache-Control')));

        // 2. 422 on malformed JSON, invalid planningMode, and incomplete shift time pair
        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfA],
            content: '{not-valid-json',
        );
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfA],
            content: json_encode(['planningMode' => 'unknown_mode', 'rows' => []], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfA],
            content: json_encode([
                'rows' => [
                    [
                        'staffId' => $northStaff->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => ''],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // 3. ROLE_MITARBEITER -> strictly 403
        $this->client->loginUser($mitarbeiterA);
        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfA],
            content: json_encode(['rows' => []], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 4. Cross-tenant Leitung (Facility B) -> strictly 403
        $this->client->loginUser($leitungB);
        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfA],
            content: json_encode(['rows' => []], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 5. Area-scoped ROLE_PLANER (Nord only):
        //    - Submitting foreign-area staff row -> 403
        //    - Submitting own-area staff row -> 200, and foreign-area Sven Sued's auto shift stays 100% immutable!
        $this->client->loginUser($planerNorth);
        $planerCrawler = $this->client->request('GET', $weekUrl);
        $csrfPlaner = (string) $planerCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfPlaner],
            content: json_encode([
                'rows' => [
                    ['staffId' => $southStaff->id->toString(), 'days' => []],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfPlaner],
            content: json_encode([
                'rows' => [
                    ['staffId' => $northStaff->id->toString(), 'days' => []],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{changedCells: list<array{staffId: string, dayOfWeek: int}>, schedule: array{rows: list<array<string, mixed>>}} $planerData */
        $planerData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        foreach ($planerData['changedCells'] as $coord) {
            self::assertNotSame($southStaff->id->toString(), $coord['staffId'], 'Foreign-area staff must never be modified by area-scoped planer.');
        }
        foreach ($planerData['schedule']['rows'] as $row) {
            if ($row['staffId'] === $southStaff->id->toString()) {
                self::assertSame('08:15', $row['days']['1']['block1']['start']);
                self::assertSame('16:45', $row['days']['1']['block1']['end']);
            }
        }

        // 6. Kiosk PIN session -> strictly 403 via Kiosk Hard Firewall!
        $this->client->restart();
        $kioskUrl = sprintf('/kiosk/%s', $facilityA->getIdString());
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $mitarbeiterA->getEmail(),
            'password' => 'PasswordSec1!',
        ]));
        $pinSetupCrawler = $this->client->followRedirect();
        $this->client->submit($pinSetupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '3579',
            'pin_confirm' => '3579',
        ]));
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        $pinFormCrawler = $this->client->followRedirect();
        $this->client->submit($pinFormCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $mitarbeiterA->getIdString(),
            'pin' => '3579',
        ]));
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facilityA->getIdString()));

        $this->client->request(
            'POST',
            $liveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode(['rows' => []], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testSickLeaveWaveReturns200WithGermanShortfallInfoNotesOnFillRemainingAndLiveRecalculate(): void
    {
        $facility = $this->createFacility('Kita Krankheitswelle HTTP', FacilityType::Kita, 2026);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Ost'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Ost',
            areaId: $area->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staffB = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Ost',
            areaId: $area->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord('rule-wave-fd', 'Fruehdienst', null, [2, 3], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 2, null, 2, 1, true),
        ]);
        $workspaceRepo->save($snapshot->withAutomationConfig($config));

        $leitung = $this->createUser('leitung-wave@example.test', 'Leitung Welle', 'PasswordWave1!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);

        $facilityId = $facility->getIdString();
        $weekCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/18', $facilityId));
        self::assertResponseIsSuccessful();
        $csrf = (string) $weekCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // Tue: Anna sick (Krank | Grippe), Berta available -> 1/2 besetzt; Wed: both sick -> 0/2 besetzt
        $payload = json_encode([
            'planningMode' => 'rules',
            'variationSeed' => 0,
            'rows' => [
                [
                    'staffId' => $staffA->id->toString(),
                    'days' => [
                        '2' => ['dayOfWeek' => 2, 'dayNote' => 'Krank | Grippe', 'planningStatus' => 'manual'],
                        '3' => ['dayOfWeek' => 3, 'dayNote' => 'Krank', 'planningStatus' => 'manual'],
                    ],
                ],
                [
                    'staffId' => $staffB->id->toString(),
                    'days' => [
                        '3' => ['dayOfWeek' => 3, 'dayNote' => 'Kindkrank', 'planningStatus' => 'manual'],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        foreach (['fill-remaining', 'live-recalculate'] as $endpoint) {
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/schedule/2026/18/%s', $facilityId, $endpoint),
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
                content: $payload,
            );
            self::assertResponseIsSuccessful();

            $response = $this->client->getResponse();
            self::assertStringContainsString('no-store', strtolower((string) $response->headers->get('Cache-Control')));

            /** @var array{ok: bool, infoNotes: list<string>, schedule: array{rows: list<array<string, mixed>>}} $data */
            $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($data['ok']);
            self::assertContains(
                'Di Fruehdienst (1/2 besetzt): Muss-Besetzung nicht vollstaendig erfuellbar - keine weiteren konfliktfreien Mitarbeitenden verfuegbar (1 abwesend/gesperrt).',
                $data['infoNotes'],
            );
            self::assertContains(
                'Mi Fruehdienst (0/2 besetzt): Muss-Besetzung nicht vollstaendig erfuellbar - keine weiteren konfliktfreien Mitarbeitenden verfuegbar (2 abwesend/gesperrt).',
                $data['infoNotes'],
            );

            $joined = implode("\n", $data['infoNotes']);
            self::assertStringNotContainsString('Krank', $joined);
            self::assertStringNotContainsString('Grippe', $joined);
            self::assertStringNotContainsString('Kindkrank', $joined);
        }

        // In-memory only: DB stays untouched before explicit Save
        $this->entityManager->clear();
        $reloaded = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloaded);
        self::assertCount(0, $reloaded->weeks);
    }
}
