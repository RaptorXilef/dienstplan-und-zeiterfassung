<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\FacilityAutomationConfigEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class AutoScheduleRerollAndStaffingRuleEditWorkflowTest extends DatabaseWebTestCase
{
    public function testWeeklyPlannerRerollManualEditProtectionDiscardAndPublishLifecycle(): void
    {
        $facility = $this->createFacility('Kita Reroll DB', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Sonne'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Alpha',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staffB = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Beta',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staffC = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Gamma',
            areaId: $areaA->getId(),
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
            new StaffingRuleRecord('rule-rr-early', 'Fruehdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 1, 1, true),
            new StaffingRuleRecord('rule-rr-late', 'Spaetdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[4]->id, 16, 30, 17, 30, 1, null, 1, 1, true),
        ]);
        $workspaceRepo->save($snapshot->withAutomationConfig($config));

        $leitung = $this->createUser('leitung-reroll@example.test', 'Leitung Reroll', 'PasswordReroll1!', UserRole::Leitung, $facility->getId());
        $mitarbeiter = $this->createUser(
            email: 'anna-reroll@example.test',
            displayName: 'Anna Alpha',
            plainPassword: 'PasswordReroll1!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffA->id,
        );
        $this->client->loginUser($leitung);

        $facilityId = $facility->getIdString();
        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facilityId);
        $saveUrl = sprintf('/facilities/%s/schedule/2026/10/save', $facilityId);
        $fillUrl = sprintf('/facilities/%s/schedule/2026/10/fill-remaining', $facilityId);
        $discardUrl = sprintf('/facilities/%s/schedule/2026/10/discard-auto', $facilityId);
        $publishUrl = sprintf('/facilities/%s/schedule/2026/10/publish', $facilityId);

        // 1. Load KW 10 -> initially no auto-generated cells
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('0', (string) $crawler->filter('[data-schedule-matrix]')->attr('data-auto-generated-count'));
        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // 2. Manually enter Staff A Monday (07:30 - 15:30) and save -> autoGenerated = false
        $this->client->request(
            'POST',
            $saveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'rows' => [
                    [
                        'staffId' => $staffA->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => '15:30'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $afterManualSave = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterManualSave);
        $manualWeek = $afterManualSave->weeks[0];
        self::assertFalse($manualWeek->isPublished());
        self::assertFalse($manualWeek->employeeRows[0]->days[1]->autoGenerated);

        // 3. Run "Rest automatisch ergaenzen" -> fills open slots with autoGenerated = true, keeps Monday untouched
        $this->client->request(
            'POST',
            $fillUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'rows' => [
                    [
                        'staffId' => $staffA->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => '15:30', 'autoGenerated' => false],
                        ],
                    ],
                    ['staffId' => $staffB->id->toString(), 'days' => []],
                    ['staffId' => $staffC->id->toString(), 'days' => []],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, assignedShiftsCount: int, preservedManualShiftsCount: int, autoGeneratedCount: int, schedule: array<string, mixed>} $fillData */
        $fillData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($fillData['ok']);
        self::assertGreaterThan(0, $fillData['assignedShiftsCount']);
        self::assertSame(1, $fillData['preservedManualShiftsCount']);
        self::assertGreaterThan(0, $fillData['autoGeneratedCount']);

        $rowsById = [];
        foreach ($fillData['schedule']['rows'] as $row) {
            $rowsById[$row['staffId']] = $row;
        }
        self::assertFalse($rowsById[$staffA->id->toString()]['days']['1']['autoGenerated']);
        self::assertSame('07:30', $rowsById[$staffA->id->toString()]['days']['1']['block1']['start']);
        self::assertSame('15:30', $rowsById[$staffA->id->toString()]['days']['1']['block1']['end']);
        self::assertTrue($rowsById[$staffA->id->toString()]['days']['2']['autoGenerated']);
        self::assertTrue($rowsById[$staffB->id->toString()]['days']['1']['autoGenerated']);

        // Save filled draft -> persists autoGenerated = true on auto-filled cells, week remains Draft, 0 notifications!
        $saveRowsAfterFill = $this->rowsPayloadFromScheduleDto($fillData['schedule']['rows']);
        $this->client->request(
            'POST',
            $saveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode(['rows' => $saveRowsAfterFill], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(NotificationEntity::class)->count([]));
        $persistedAfterFill = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($persistedAfterFill);
        self::assertFalse($persistedAfterFill->weeks[0]->isPublished());

        // Reload week UI -> re-roll button, discard button, info pill, .cell-auto-generated, and Legend entry visible!
        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-schedule-reroll-auto]');
        self::assertSelectorExists('[data-schedule-discard-auto]');
        self::assertSelectorExists('.cell-auto-generated');
        self::assertSelectorTextContains('[data-schedule-auto-info]', 'automatisch ergaenzte Dienste im Entwurf (Vorschlag #1)');
        self::assertSelectorTextContains('[data-schedule-legend]', 'Auto (automatisch ergaenzt)');

        // 4. Manually edit Staff A Tuesday (change to 08:45 - 16:45) and click "Woche speichern"
        // Even if payload omits autoGenerated, SaveWeekScheduleHandler detects the edit and flips Tue to false!
        $editedRows = $this->rowsPayloadFromScheduleDto($fillData['schedule']['rows'], includeAutoFlag: false);
        foreach ($editedRows as &$rowPayload) {
            if ($rowPayload['staffId'] === $staffA->id->toString()) {
                $rowPayload['days']['2']['block1Start'] = '08:45';
                $rowPayload['days']['2']['block1End'] = '16:45';
            }
        }
        unset($rowPayload);

        $this->client->request(
            'POST',
            $saveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode(['rows' => $editedRows], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $afterTueEdit = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterTueEdit);
        $afterTueRowsById = [];
        foreach ($afterTueEdit->weeks[0]->employeeRows as $row) {
            $afterTueRowsById[$row->staffId->toString()] = $row;
        }
        // Monday & manually edited Tuesday are now protected (autoGenerated === false)
        self::assertFalse($afterTueRowsById[$staffA->id->toString()]->days[1]->autoGenerated);
        self::assertFalse($afterTueRowsById[$staffA->id->toString()]->days[2]->autoGenerated);
        $tueBlock = $afterTueRowsById[$staffA->id->toString()]->days[2]->block1;
        self::assertNotNull($tueBlock);
        self::assertSame(8, $tueBlock->startHour);
        self::assertSame(45, $tueBlock->startMinute);
        // Untouched auto-generated cells remain autoGenerated === true
        self::assertTrue($afterTueRowsById[$staffA->id->toString()]->days[3]->autoGenerated);
        self::assertTrue($afterTueRowsById[$staffB->id->toString()]->days[1]->autoGenerated);

        // 5. Click "Rest neu auswuerfeln" (variation_seed = 1, replace_auto_generated = 1)
        $this->client->request(
            'POST',
            $fillUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'variation_seed' => 1,
                'replace_auto_generated' => 1,
                'rows' => [],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, variationSeed: int, preservedManualShiftsCount: int, assignedShiftsCount: int, schedule: array<string, mixed>} $rerollData */
        $rerollData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($rerollData['ok']);
        self::assertSame(1, $rerollData['variationSeed']);
        self::assertSame(2, $rerollData['preservedManualShiftsCount']);
        self::assertGreaterThan(0, $rerollData['assignedShiftsCount']);

        $rerollRowsById = [];
        foreach ($rerollData['schedule']['rows'] as $row) {
            $rerollRowsById[$row['staffId']] = $row;
        }
        // Monday (07:30-15:30) AND manually edited Tuesday (08:45-16:45) stayed 100% untouched!
        self::assertFalse($rerollRowsById[$staffA->id->toString()]['days']['1']['autoGenerated']);
        self::assertSame('07:30', $rerollRowsById[$staffA->id->toString()]['days']['1']['block1']['start']);
        self::assertFalse($rerollRowsById[$staffA->id->toString()]['days']['2']['autoGenerated']);
        self::assertSame('08:45', $rerollRowsById[$staffA->id->toString()]['days']['2']['block1']['start']);
        self::assertSame('16:45', $rerollRowsById[$staffA->id->toString()]['days']['2']['block1']['end']);
        // Remaining days were freshly auto-generated
        self::assertTrue($rerollRowsById[$staffA->id->toString()]['days']['3']['autoGenerated']);
        self::assertTrue($rerollRowsById[$staffB->id->toString()]['days']['1']['autoGenerated']);

        // 6. Click "Auto-Dienste verwerfen" -> clears ONLY autoGenerated = true cells; Mon & Tue remain intact!
        $this->client->request(
            'POST',
            $discardUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode(['detailLevel' => 6], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, discardedCount: int, schedule: array<string, mixed>} $discardData */
        $discardData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($discardData['ok']);
        self::assertGreaterThan(0, $discardData['discardedCount']);
        self::assertSame(0, $discardData['schedule']['autoGeneratedCellCount']);

        $this->entityManager->clear();
        $afterDiscard = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterDiscard);
        $afterDiscardRows = [];
        foreach ($afterDiscard->weeks[0]->employeeRows as $row) {
            $afterDiscardRows[$row->staffId->toString()] = $row;
        }
        // Only Staff A's Mon & Tue manual shifts remain
        self::assertArrayHasKey($staffA->id->toString(), $afterDiscardRows);
        self::assertSame([1, 2], array_keys($afterDiscardRows[$staffA->id->toString()]->days));
        self::assertSame('07:30', sprintf('%02d:%02d', $afterDiscardRows[$staffA->id->toString()]->days[1]->block1?->startHour, $afterDiscardRows[$staffA->id->toString()]->days[1]->block1?->startMinute));
        self::assertSame('08:45', sprintf('%02d:%02d', $afterDiscardRows[$staffA->id->toString()]->days[2]->block1?->startHour, $afterDiscardRows[$staffA->id->toString()]->days[2]->block1?->startMinute));
        self::assertArrayNotHasKey($staffB->id->toString(), $afterDiscardRows);
        self::assertArrayNotHasKey($staffC->id->toString(), $afterDiscardRows);

        // 7. Re-fill, save, and PUBLISH -> autoGenerated cleared to false on draft & publishedSnapshot;
        // subsequent discard-auto removes 0 cells and Mitarbeiter never sees any auto badge!
        $this->client->request(
            'POST',
            $saveUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode(['rows' => $this->rowsPayloadFromScheduleDto($rerollData['schedule']['rows'])], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $prePublishCrawler = $this->client->request('GET', $weekUrl);
        $publishToken = (string) $prePublishCrawler->filter(sprintf('form[action="%s"] input[name="_token"]', $publishUrl))->attr('value');
        $this->client->request('POST', $publishUrl, ['_token' => $publishToken]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $afterPublish = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterPublish);
        self::assertTrue($afterPublish->weeks[0]->isPublished());
        foreach ($afterPublish->weeks[0]->employeeRows as $row) {
            foreach ($row->days as $dayEntry) {
                self::assertFalse($dayEntry->autoGenerated, 'Published shifts must have autoGenerated === false');
            }
        }
        self::assertNotNull($afterPublish->weeks[0]->publishedSnapshot);
        foreach ($afterPublish->weeks[0]->publishedSnapshot->employeeRows as $row) {
            foreach ($row->days as $dayEntry) {
                self::assertFalse($dayEntry->autoGenerated);
            }
        }

        // Discard-auto after publish removes 0 shifts (published shifts are protected!)
        $this->client->request(
            'POST',
            $discardUrl,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, discardedCount: int} $postPublishDiscard */
        $postPublishDiscard = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $postPublishDiscard['discardedCount']);

        // Employee viewer NEVER sees auto-generated badges or classes
        $this->client->loginUser($mitarbeiter);
        $empCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $empCrawler->filter('.cell-auto-generated')->count());
        self::assertSame(0, $empCrawler->filter('[data-auto-badge]')->count());
    }

    public function testAutoPlanerAlternativeGenerationAndAdoptPreservesManualShifts(): void
    {
        $facility = $this->createFacility('Kita Auto-Planer Alt', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Stern'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff1 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Planer',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staff2 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Planer',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staff3 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Planer',
            areaId: $areaA->getId(),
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
            new StaffingRuleRecord('rule-ap-early', 'Fruehdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 1, 1, true),
            new StaffingRuleRecord('rule-ap-late', 'Spaetdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[4]->id, 16, 30, 17, 30, 1, null, 1, 1, true),
        ]);

        // Seed manual Monday shift for Staff 1 in KW 12
        $manualWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staff1->id,
                    days: [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30), autoGenerated: false),
                    ],
                ),
            ],
        );
        $workspaceRepo->save($snapshot->withAutomationConfig($config)->withWeeks([$manualWeek]));

        $leitung = $this->createUser('leitung-ap-alt@example.test', 'Leitung AP Alt', 'PasswordApAlt1!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);

        $autoUrl = sprintf('/facilities/%s/automation/auto-schedule?week=12', $facility->getIdString());
        $crawler = $this->client->request('GET', $autoUrl);
        self::assertResponseIsSuccessful();

        // Generate Vorschlag #1 (variation_seed = 0)
        $genForm = $crawler->selectButton('Vorschlag berechnen')->form([
            'from_week' => '12',
            'to_week' => '12',
            'conflict_mode' => 'preserve_absences_and_existing',
        ]);
        $this->client->submit($genForm);
        self::assertResponseRedirects();
        $preview1 = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-auto-proposal-badge]', 'Vorschlag #1');
        self::assertSelectorExists('[data-auto-reroll-draft]');

        // Click "Alternative berechnen (neu auswuerfeln)" -> generates Vorschlag #2 (variation_seed = 1)
        $rerollForm = $preview1->selectButton('Alternative berechnen (neu auswuerfeln)')->form();
        self::assertSame('1', (string) $rerollForm->get('variation_seed')->getValue());
        $this->client->submit($rerollForm);
        self::assertResponseRedirects();
        $preview2 = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-auto-proposal-badge]', 'Vorschlag #2');
        self::assertSelectorTextContains('body', 'Optimal');

        // Adopt Vorschlag #2 into schedule
        $adoptForm = $preview2->selectButton('Entwurf in Dienstplan uebernehmen')->form();
        $this->client->submit($adoptForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/schedule/2026/12', $facility->getIdString()));

        $this->entityManager->clear();
        $reloaded = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloaded);
        $kw12Rows = [];
        foreach ($reloaded->weeks[0]->employeeRows as $row) {
            $kw12Rows[$row->staffId->toString()] = $row;
        }
        // Staff 1 Monday manual shift preserved with autoGenerated === false
        self::assertFalse($kw12Rows[$staff1->id->toString()]->days[1]->autoGenerated);
        $monBlock = $kw12Rows[$staff1->id->toString()]->days[1]->block1;
        self::assertNotNull($monBlock);
        self::assertSame(8, $monBlock->startHour);
        self::assertSame(0, $monBlock->startMinute);

        // Newly generated shifts marked autoGenerated === true
        self::assertTrue($kw12Rows[$staff1->id->toString()]->days[2]->autoGenerated);
        self::assertTrue($kw12Rows[$staff2->id->toString()]->days[1]->autoGenerated);
        self::assertTrue($kw12Rows[$staff3->id->toString()]->days[1]->autoGenerated);

        // Revisiting Auto-Planer for KW 12 clearly informs planner that existing auto-generated shifts will be cleanly replaced
        $this->client->request('GET', $autoUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-auto-existing-notice]');
        self::assertSelectorTextContains('[data-auto-existing-notice]', 'automatisch erzeugte Dienste im Entwurf');
    }

    public function testStaffingRuleEditValidationOwnershipRbacAndPersistence(): void
    {
        $facility1 = $this->createFacility('Kita Rules Edit 1', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $facility2 = $this->createFacility('Kita Rules Edit 2', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createArea->handle(new CreateAreaCommand($facility1->getId(), 'Krippe'));
        $areaB = $createArea->handle(new CreateAreaCommand($facility1->getId(), 'Elementar'));

        $leitung1 = $this->createUser('leitung-re1@example.test', 'Leitung RE1', 'PasswordRe123!', UserRole::Leitung, $facility1->getId());
        $leitung2 = $this->createUser('leitung-re2@example.test', 'Leitung RE2', 'PasswordRe123!', UserRole::Leitung, $facility2->getId());
        $mitarbeiter1 = $this->createUser('ma-re1@example.test', 'MA RE1', 'PasswordRe123!', UserRole::Mitarbeiter, $facility1->getId());

        $this->client->loginUser($leitung1);
        $autoUrl1 = sprintf('/facilities/%s/automation', $facility1->getIdString());

        // 1. Create a staffing rule via Section 2 form
        $crawler = $this->client->request('GET', $autoUrl1);
        self::assertResponseIsSuccessful();

        $createToken = (string) $crawler->filter('form[action$="/staffing-rules/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $autoUrl1.'/staffing-rules/save', [
            '_token' => $createToken,
            'name' => 'Kernzeit Krippe',
            'area_id' => $areaA->getIdString(),
            'shift_type_id' => '',
            'start_time' => '08:00',
            'end_time' => '14:00',
            'weekdays' => ['1', '2', '3', '4', '5'],
            'min_staff' => '2',
            'ideal_staff' => '3',
            'max_staff' => '4',
            'min_qualified_adults' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Kernzeit Krippe');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility1->getId(), 2026);
        self::assertNotNull($snapshot);
        self::assertNotNull($snapshot->automationConfig);
        self::assertCount(1, $snapshot->automationConfig->staffingRules);
        $ruleId = $snapshot->automationConfig->staffingRules[0]->id;

        // Verify "Bearbeiten" button and prefilled edit dialog exist
        self::assertSelectorExists(sprintf('button[data-dialog-open="edit-rule-%s"]', $ruleId));
        self::assertSelectorExists(sprintf('#edit-rule-%s', $ruleId));
        $editToken = (string) $crawler->filter(sprintf('#edit-rule-%s input[name="_token"]', $ruleId))->attr('value');

        // 2. Edit the rule (time window, area, min/ideal/max, qualified adults, key holder, weekdays)
        $updateUrl1 = sprintf('/facilities/%s/automation/staffing-rules/%s/update', $facility1->getIdString(), $ruleId);
        $this->client->request('POST', $updateUrl1, [
            '_token' => $editToken,
            'name' => 'Kernzeit Elementar Angepasst',
            'area_id' => $areaB->getIdString(),
            'shift_type_id' => '',
            'start_time' => '08:30',
            'end_time' => '15:00',
            'weekdays' => ['1', '2', '3', '4'],
            'min_staff' => '3',
            'ideal_staff' => '4',
            'max_staff' => '5',
            'min_qualified_adults' => '2',
            'require_key_holder' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Besetzungsregel aktualisiert.');
        self::assertSelectorTextContains('#staffing-rules', 'Kernzeit Elementar Angepasst');
        self::assertSelectorTextContains('#staffing-rules', 'Elementar');
        self::assertSelectorTextContains('#staffing-rules', '08:30-15:00');
        self::assertSelectorTextContains('#staffing-rules', 'Schluessel erforderlich');

        $this->entityManager->clear();
        $reloaded = $workspaceRepo->load($facility1->getId(), 2026);
        self::assertNotNull($reloaded?->automationConfig);
        self::assertCount(1, $reloaded->automationConfig->staffingRules);
        $updatedRule = $reloaded->automationConfig->staffingRules[0];
        self::assertSame($ruleId, $updatedRule->id);
        self::assertSame('Kernzeit Elementar Angepasst', $updatedRule->name);
        self::assertTrue($updatedRule->areaId !== null && $updatedRule->areaId->equals($areaB->getId()));
        self::assertSame([1, 2, 3, 4], $updatedRule->weekdays);
        self::assertSame('08:30-15:00', $updatedRule->timeRangeLabel());
        self::assertSame(3, $updatedRule->minStaff);
        self::assertSame(4, $updatedRule->idealStaff);
        self::assertSame(5, $updatedRule->maxStaff);
        self::assertSame(2, $updatedRule->minQualifiedAdults);
        self::assertTrue($updatedRule->requireKeyHolder);

        // 3. Invalid edit: min_staff > max_staff -> rejected cleanly with German error message
        $this->client->request('POST', $updateUrl1, [
            '_token' => $editToken,
            'name' => 'Ungueltige Grenzen',
            'area_id' => '',
            'shift_type_id' => '',
            'start_time' => '08:00',
            'end_time' => '14:00',
            'weekdays' => ['1', '2'],
            'min_staff' => '5',
            'ideal_staff' => '',
            'max_staff' => '2',
            'min_qualified_adults' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Hoechstbesetzung darf nicht kleiner als die Mindestbesetzung sein.');

        // 4. Invalid edit: start_time >= end_time -> rejected cleanly with German error message
        $this->client->request('POST', $updateUrl1, [
            '_token' => $editToken,
            'name' => 'Ungueltiges Zeitfenster',
            'area_id' => '',
            'shift_type_id' => '',
            'start_time' => '15:00',
            'end_time' => '14:00',
            'weekdays' => ['1', '2'],
            'min_staff' => '1',
            'ideal_staff' => '',
            'max_staff' => '',
            'min_qualified_adults' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Endzeit einer Besetzungsregel muss nach der Startzeit liegen.');

        // 5. Cross-facility ownership check: editing Facility 1's ruleId under Facility 2 -> 404 Not Found
        $this->client->loginUser($leitung2);
        $this->client->request('GET', sprintf('/facilities/%s/automation', $facility2->getIdString()));
        self::assertResponseIsSuccessful();
        // Seed a dummy rule in facility 2 to make sure automation config exists, then attempt to edit facility 1's ruleId
        $this->client->request('POST', sprintf('/facilities/%s/automation/staffing-rules/%s/update', $facility2->getIdString(), $ruleId), [
            '_token' => $editToken,
            'name' => 'Fremd-Regel',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'weekdays' => ['1'],
            'min_staff' => '1',
            'min_qualified_adults' => '0',
            'is_active' => '1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // 6. RBAC check: Mitarbeiter attempting to edit a staffing rule -> 403 Forbidden
        $this->client->loginUser($mitarbeiter1);
        $this->client->request('POST', $updateUrl1, [
            '_token' => $editToken,
            'name' => 'Mitarbeiter Hack',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'weekdays' => ['1'],
            'min_staff' => '1',
            'min_qualified_adults' => '0',
            'is_active' => '1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFileZipRoundtripPreservesAutoGeneratedFlagsEditedStaffingRulesAndLegacyCompatibility(): void
    {
        $facility = $this->createFacility('Kita 14D FileZip', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $leitung = $this->createUser('leitung-14d-zip@example.test', 'Leitung 14D ZIP', 'PasswordZip14D!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);
        $facilityId = $facility->getIdString();

        // Initialize empty FileZip workspace
        $wsCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityId));
        $this->client->submit($wsCrawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();

        // Add 2 employees
        foreach (['Anna Zip14D', 'Ben Zip14D'] as $name) {
            $staffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facilityId));
            $this->client->submit($staffCrawler->selectButton('Mitarbeiter speichern')->form([
                'display_name' => $name,
                'weekly_work_days' => '5',
                'weekly_hours' => '40.0',
                'annual_leave_days' => '30.0',
            ]));
            self::assertResponseRedirects();
        }

        // Create and edit a staffing rule in FileZip mode
        $autoCrawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityId));
        $createRuleToken = (string) $autoCrawler->filter('form[action$="/staffing-rules/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/automation/staffing-rules/save', $facilityId), [
            '_token' => $createRuleToken,
            'name' => 'Zip Regel Alt',
            'start_time' => '07:30',
            'end_time' => '12:00',
            'weekdays' => ['1', '2', '3', '4', '5'],
            'min_staff' => '1',
            'min_qualified_adults' => '0',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $autoAfterCreate = $this->client->followRedirect();
        $editAction = (string) $autoAfterCreate->filter('dialog.automation-edit-dialog form')->attr('action');
        $editToken = (string) $autoAfterCreate->filter('dialog.automation-edit-dialog input[name="_token"]')->attr('value');

        $this->client->request('POST', $editAction, [
            '_token' => $editToken,
            'name' => 'Zip Regel Bearbeitet',
            'start_time' => '08:00',
            'end_time' => '13:30',
            'weekdays' => ['1', '2', '3'],
            'min_staff' => '1',
            'ideal_staff' => '2',
            'max_staff' => '2',
            'min_qualified_adults' => '0',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();

        // Fill remaining + save in KW 6 with 1 manual shift + auto-generated shifts
        $schedCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/6', $facilityId));
        $csrfToken = (string) $schedCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $staffIds = $schedCrawler->filter('[data-employee-row]')->each(static fn ($node): string => (string) $node->attr('data-staff-id'));
        self::assertCount(2, $staffIds);

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/6/fill-remaining', $facilityId),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'rows' => [
                    [
                        'staffId' => $staffIds[0],
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '16:30', 'autoGenerated' => false],
                        ],
                    ],
                    ['staffId' => $staffIds[1], 'days' => []],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, schedule: array<string, mixed>} $fillData */
        $fillData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/6/save', $facilityId),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode(['rows' => $this->rowsPayloadFromScheduleDto($fillData['schedule']['rows'])], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // Verify zero rows in operational DB tables
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(FacilityAutomationConfigEntity::class)->count([]));

        // Download ZIP, clear session, re-upload ZIP
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download', $facilityId));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotSame('', $zipBinary);

        $wsCrawler2 = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityId));
        $clearToken = (string) $wsCrawler2->filter(sprintf('form[action="/facilities/%s/workspace/clear"] input[name="_token"]', $facilityId))->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/workspace/clear', $facilityId), ['_token' => $clearToken]);
        self::assertResponseRedirects();

        $tmpZip = tempnam(sys_get_temp_dir(), 'dpz_14d_');
        self::assertIsString($tmpZip);
        file_put_contents($tmpZip, $zipBinary);
        try {
            $wsCrawler3 = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityId));
            $uploadToken = (string) $wsCrawler3->filter(sprintf('form[action="/facilities/%s/workspace/upload"] input[name="_token"]', $facilityId))->attr('value');
            $uploaded = new UploadedFile($tmpZip, 'workspace.zip', 'application/zip', null, true);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facilityId),
                ['_token' => $uploadToken],
                ['workspace_archive' => $uploaded],
            );
            self::assertResponseRedirects();
        } finally {
            if (is_file($tmpZip)) {
                unlink($tmpZip);
            }
        }

        // Verify edited staffing rule survived ZIP roundtrip
        $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityId));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#staffing-rules', 'Zip Regel Bearbeitet');
        self::assertSelectorTextContains('#staffing-rules', '08:00-13:30');

        // Verify autoGenerated flags survived ZIP roundtrip (manual Mon = 0, auto cells = 1)
        $schedReload = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/6', $facilityId));
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, (int) $schedReload->filter('[data-schedule-matrix]')->attr('data-auto-generated-count'));
        self::assertSame(
            '0',
            (string) $schedReload->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="1"]', $staffIds[0]))->attr('data-auto-generated'),
        );
        self::assertSame(
            '1',
            (string) $schedReload->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="2"]', $staffIds[0]))->attr('data-auto-generated'),
        );

        // Verify legacy .zip JSON payload WITHOUT auto_generated decodes cleanly with autoGenerated === false
        $serializer = new WorkspaceSnapshotSerializer();
        $legacyDays = $serializer->daysFromArray([
            [
                'day_of_week' => 1,
                'block1' => ['start_hour' => 8, 'start_minute' => 0, 'end_hour' => 16, 'end_minute' => 0],
                'block2' => null,
                'day_note' => null,
                'manual_break_correction_minutes' => 0,
                'manual_overtime_correction_decimal' => 0.0,
                'manual_overtime_correction_minutes' => 0,
                'weekly_hours_override' => null,
                'timesheet_remark_override' => null,
            ],
        ]);
        self::assertArrayHasKey(1, $legacyDays);
        self::assertFalse($legacyDays[1]->autoGenerated);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function rowsPayloadFromScheduleDto(array $rows, bool $includeAutoFlag = true): array
    {
        $payloadRows = [];
        foreach ($rows as $row) {
            $daysOut = [];
            foreach ($row['days'] as $dayKey => $dayDto) {
                $dayItem = [
                    'dayOfWeek' => (int) $dayKey,
                    'block1Start' => $dayDto['block1']['start'] ?? null,
                    'block1End' => $dayDto['block1']['end'] ?? null,
                    'dayNote' => $dayDto['dayNote'] ?? null,
                ];
                if ($includeAutoFlag) {
                    $dayItem['autoGenerated'] = (bool) ($dayDto['autoGenerated'] ?? false);
                }
                $daysOut[$dayKey] = $dayItem;
            }
            $payloadRows[] = [
                'staffId' => $row['staffId'],
                'days' => $daysOut,
            ];
        }

        return $payloadRows;
    }
}
