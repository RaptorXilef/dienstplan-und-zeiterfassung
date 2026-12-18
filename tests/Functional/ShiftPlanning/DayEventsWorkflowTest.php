<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\FacilityAutomationConfigEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffMemberEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class DayEventsWorkflowTest extends DatabaseWebTestCase
{
    public function testTemplatesPlannerPreviewSaveEmployeeSelfEntryAndPrivacyMasking(): void
    {
        $facility = $this->createFacility('Kita Ereignisse', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area1 = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe 1', 1));
        $area2 = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe 2', 2));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'MA Eins',
            areaId: $area1->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
        ));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'MA Zwei',
            areaId: $area2->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
        ));

        // Seed staffing rules for Group 1 (10:00-12:00 min 1) and Group 2 (13:00-15:00 min 1) on Mon (KW 8 = 2026-02-16)
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $config = AutomationConfigRecord::withDefaultShiftTypes()->withStaffingRules([
            new StaffingRuleRecord(
                id: 'rule-g1-1012',
                name: 'Gruppe 1 Vormittag',
                areaId: $area1->getId(),
                weekdays: [1],
                shiftTypeId: null,
                startHour: 10,
                startMinute: 0,
                endHour: 12,
                endMinute: 0,
                minStaff: 1,
            ),
            new StaffingRuleRecord(
                id: 'rule-g2-1315',
                name: 'Gruppe 2 Nachmittag',
                areaId: $area2->getId(),
                weekdays: [1],
                shiftTypeId: null,
                startHour: 13,
                startMinute: 0,
                endHour: 15,
                endMinute: 0,
                minStaff: 1,
            ),
        ]);

        $workspaceRepo->save(
            $snapshot
                ->withAutomationConfig($config)
                ->withWeeks([
                    new WeekScheduleRecord(
                        weekNumber: 8,
                        employeeRows: [
                            new EmployeeWeekRecord($ma1->id, [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            ]),
                        ],
                    ),
                ]),
        );

        $leitung = $this->createUser('leitung-ev@example.test', 'Leitung Ev', 'PasswordEv1!', UserRole::Leitung, $facility->getId());
        $planer = $this->createUser('planer-ev@example.test', 'Planer Ev', 'PasswordEv2!', UserRole::Planer, $facility->getId());
        $userMa1 = $this->createUser('ma1-ev@example.test', 'MA Eins', 'PasswordEv3!', UserRole::Mitarbeiter, $facility->getId(), $ma1->id);
        $userMa2 = $this->createUser('ma2-ev@example.test', 'MA Zwei', 'PasswordEv4!', UserRole::Mitarbeiter, $facility->getId(), $ma2->id);

        // 1. Leitung customizes event templates (adds custom template + toggles self-entry on MPA)
        $this->client->loginUser($leitung);
        $autoCrawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Tagesereignis-Vorlagen');

        $addTplForm = $autoCrawler->selectButton('Vorlage speichern')->form([
            'name' => 'Konzeptarbeit',
            'code' => 'konzeptarbeit',
            'sort_order' => '90',
        ]);
        $this->client->submit($addTplForm);
        self::assertResponseRedirects();
        $autoCrawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Konzeptarbeit');

        // Toggle allowEmployeeSelfEntry on MPA template
        $mpaTemplateId = '01950000-0000-7000-8100-000000000002';
        $toggleAction = sprintf('/facilities/%s/automation/event-templates/%s/toggle-self-entry', $facility->getIdString(), $mpaTemplateId);
        $toggleFormNode = $autoCrawler->filter(sprintf('form[action="%s"]', $toggleAction));
        self::assertCount(1, $toggleFormNode);
        $this->client->submit($toggleFormNode->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'auf "erlaubt" gestellt');

        // Reload and verify persisted templates
        $this->entityManager->clear();
        $reloadedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloadedSnapshot?->automationConfig);
        $mpaTpl = $reloadedSnapshot->automationConfig->findDayEventTemplateById($mpaTemplateId);
        self::assertNotNull($mpaTpl);
        self::assertTrue($mpaTpl->allowEmployeeSelfEntry);

        // 2. Planner adds MPA 10:00-12:00 and Springen -> Gruppe 2 (13:00-15:00) on Mon via /preview and /save
        $this->client->loginUser($planer);
        $weekUrl = sprintf('/facilities/%s/schedule/2026/8', $facility->getIdString());
        $weekCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $csrfToken = $weekCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        self::assertNotNull($csrfToken);

        $payload = [
            'selectedAreaId' => null,
            'detailLevel' => 3,
            'rows' => [
                [
                    'staffId' => $ma1->id->toString(),
                    'weeklyWorkDaysOverride' => null,
                    'extraRowVisible' => false,
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '08:00',
                            'block1End' => '16:30',
                            'dayNote' => null,
                            'manualBreakCorrectionMinutes' => 0,
                            'manualOvertimeCorrectionDecimal' => 0,
                            'manualOvertimeCorrectionMinutes' => 0,
                            'weeklyHoursOverride' => null,
                            'dayEvents' => [
                                [
                                    'id' => null,
                                    'templateId' => $mpaTemplateId,
                                    'code' => 'mpa',
                                    'title' => 'MPA',
                                    'start' => '10:00',
                                    'end' => '12:00',
                                    'countsInGroupCoverage' => false,
                                    'targetAreaId' => null,
                                    'note' => 'Vorbereitung',
                                    'privateNote' => null,
                                    'enteredByEmployee' => false,
                                ],
                                [
                                    'id' => null,
                                    'templateId' => '01950000-0000-7000-8100-000000000001',
                                    'code' => 'springen',
                                    'title' => 'Aushelfen / Springen',
                                    'start' => '13:00',
                                    'end' => '15:00',
                                    'countsInGroupCoverage' => true,
                                    'targetAreaId' => $area2->getIdString(),
                                    'note' => null,
                                    'privateNote' => null,
                                    'enteredByEmployee' => false,
                                ],
                            ],
                        ],
                        '2' => [
                            'dayOfWeek' => 2,
                            'block1Start' => '08:00',
                            'block1End' => '16:30',
                            'dayNote' => null,
                            'manualBreakCorrectionMinutes' => 0,
                            'manualOvertimeCorrectionDecimal' => 0,
                            'manualOvertimeCorrectionMinutes' => 0,
                            'weeklyHoursOverride' => null,
                            'dayEvents' => [],
                        ],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/8/preview', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $previewData */
        $previewData = json_decode((string) $this->client->getResponse()->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        self::assertTrue($previewData['ok']);

        // Group 1 10:00-12:00 MUST show Violation (MPA subtracted), Group 2 13:00-15:00 MUST show Optimal (Springen credited)!
        /** @var list<array<string, mixed>> $findings */
        $findings = $previewData['schedule']['coverageReport']['findings'];
        $findingsByRule = [];
        foreach ($findings as $finding) {
            $findingsByRule[(string) $finding['ruleId']] = $finding;
        }
        self::assertSame('violation', $findingsByRule['rule-g1-1012']['status']);
        self::assertSame(0, $findingsByRule['rule-g1-1012']['minObservedStaff']);
        self::assertSame('optimal', $findingsByRule['rule-g2-1315']['status']);
        self::assertSame(1, $findingsByRule['rule-g2-1315']['minObservedStaff']);

        // Weekly net hours remain unchanged (2 days * 8:00 net = 16:00 = 960 min)
        self::assertSame(960, $previewData['schedule']['rows'][0]['weeklyActualMinutes']);

        // Save via /save and publish KW 8 so employees see the released schedule
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/8/save', $facility->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $publishWeekCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($publishWeekCrawler->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();

        // 3. Employee MA1 self-enters Elterngespraech 10:00-10:45 (privateNote = "Familie M.") AND spontaneous Springen -> Gruppe 2 (14:00-15:00) on Tue (2026-02-17)
        $this->client->loginUser($userMa1);
        $myEventsUrl = sprintf('/facilities/%s/schedule/my-events?year=2026&week=8', $facility->getIdString());
        $myCrawler = $this->client->request('GET', $myEventsUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Datenschutz-Hinweis');

        $talkTplId = '01950000-0000-7000-8100-000000000004';
        $springenTplId = '01950000-0000-7000-8100-000000000001';
        $homeofficeTplId = '01950000-0000-7000-8100-000000000003';

        $talkForm = $myCrawler->selectButton('Ereignis eintragen')->form([
            'date' => '2026-02-17',
            'template_id' => $talkTplId,
            'start_time' => '10:00',
            'end_time' => '10:45',
            'note' => 'Raum 1',
            'private_note' => 'Familie M.',
        ]);
        $this->client->submit($talkForm);
        self::assertResponseRedirects();
        $myCrawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Elterngespraech 10:00-10:45');
        self::assertSelectorTextContains('body', 'Familie M.');

        $springenForm = $myCrawler->selectButton('Ereignis eintragen')->form([
            'date' => '2026-02-17',
            'template_id' => $springenTplId,
            'start_time' => '14:00',
            'end_time' => '15:00',
            'target_area_id' => $area2->getIdString(),
        ]);
        $this->client->submit($springenForm);
        self::assertResponseRedirects();
        $myCrawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Springen -> Gruppe 2 14:00-15:00');

        // Attempting forged POST for disabled template (Homeoffice has allowEmployeeSelfEntry = false) MUST return 403!
        $addCsrf = $myCrawler->filter('form[data-my-events-form] input[name="_token"]')->attr('value');
        self::assertIsString($addCsrf);
        $this->client->request('POST', sprintf('/facilities/%s/schedule/my-events/add', $facility->getIdString()), [
            '_token' => $addCsrf,
            'return_year' => '2026',
            'return_week' => '8',
            'date' => '2026-02-17',
            'template_id' => $homeofficeTplId,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 4. Privacy check: MA2 (another ROLE_MITARBEITER) sees neutral labels, NEVER "Familie M."!
        $this->client->loginUser($userMa2);
        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $ma2WeekHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Elterngespraech 10:00-10:45', $ma2WeekHtml);
        self::assertStringContainsString('Springen -&gt; Gruppe 2 14:00-15:00', $ma2WeekHtml);
        self::assertStringNotContainsString('Familie M.', $ma2WeekHtml);

        $areaReportUrl = sprintf('/facilities/%s/reports/areas/2026/8', $facility->getIdString());
        $this->client->request('GET', $areaReportUrl);
        self::assertResponseIsSuccessful();
        $ma2AreaHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Elterngespraech 10:00-10:45', $ma2AreaHtml);
        self::assertStringContainsString('Aushilfe in Gruppe 2: 14:00-15:00', $ma2AreaHtml);
        self::assertStringContainsString('Aushilfe aus Gruppe 1: 14:00-15:00', $ma2AreaHtml);
        self::assertStringNotContainsString('Familie M.', $ma2AreaHtml);

        // Leitung DOES see "Familie M." on schedule and area report
        $this->client->loginUser($leitung);
        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Familie M.', (string) $this->client->getResponse()->getContent());
    }

    public function testFileZipModeRoundtripZeroOperationalDbRowsAndCrossTenantIsolation(): void
    {
        $facilityZip = $this->createFacility('Kita ZIP Events', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $otherFacility = $this->createFacility('Kita Fremd', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area1 = $createArea->handle(new CreateAreaCommand($facilityZip->getId(), 'Gruppe A', 1));
        $area2 = $createArea->handle(new CreateAreaCommand($facilityZip->getId(), 'Gruppe B', 2));

        $leitungZip = $this->createUser('leitung-zip-ev@example.test', 'Leitung ZIP', 'PasswordZip1!', UserRole::Leitung, $facilityZip->getId());
        $this->client->loginUser($leitungZip);

        // Start empty FileZip workspace
        $wsCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityZip->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->submit($wsCrawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();

        // Add staff in FileZip mode
        $newStaffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facilityZip->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->submit($newStaffCrawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'ZIP Kraft',
            'area_id' => $area1->getIdString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '39',
            'annual_leave_days' => '30',
        ]));
        self::assertResponseRedirects();
        $this->client->followRedirect();

        // Open KW 5 and save a Springen event via JSON /save
        $weekUrl = sprintf('/facilities/%s/schedule/2026/5', $facilityZip->getIdString());
        $weekCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $csrfToken = $weekCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $staffId = $weekCrawler->filter('[data-employee-row]')->attr('data-staff-id');
        self::assertIsString($csrfToken);
        self::assertIsString($staffId);

        $savePayload = [
            'selectedAreaId' => null,
            'detailLevel' => 3,
            'rows' => [
                [
                    'staffId' => $staffId,
                    'weeklyWorkDaysOverride' => null,
                    'extraRowVisible' => false,
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '08:00',
                            'block1End' => '16:00',
                            'dayNote' => null,
                            'manualBreakCorrectionMinutes' => 0,
                            'manualOvertimeCorrectionDecimal' => 0,
                            'manualOvertimeCorrectionMinutes' => 0,
                            'weeklyHoursOverride' => null,
                            'dayEvents' => [
                                [
                                    'id' => null,
                                    'templateId' => '01950000-0000-7000-8100-000000000001',
                                    'code' => 'springen',
                                    'title' => 'Aushelfen / Springen',
                                    'start' => '10:00',
                                    'end' => '12:00',
                                    'countsInGroupCoverage' => true,
                                    'targetAreaId' => $area2->getIdString(),
                                    'note' => null,
                                    'privateNote' => null,
                                    'enteredByEmployee' => false,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/5/save', $facilityZip->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode($savePayload, \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // Zero rows in operational DB tables!
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(FacilityAutomationConfigEntity::class)->count([]));

        // Download .zip, clear session workspace, re-upload .zip, verify event survives roundtrip
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download?year=2026', $facilityZip->getIdString()));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotSame('', $zipBinary);

        $wsCrawler2 = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityZip->getIdString()));
        $clearToken = (string) $wsCrawler2->filter(sprintf('form[action="/facilities/%s/workspace/clear"] input[name="_token"]', $facilityZip->getIdString()))->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/workspace/clear', $facilityZip->getIdString()), ['_token' => $clearToken]);
        self::assertResponseRedirects();
        $wsCrawler3 = $this->client->followRedirect();

        $tmpZip = tempnam(sys_get_temp_dir(), 'dpz_ev_zip_');
        self::assertIsString($tmpZip);
        file_put_contents($tmpZip, $zipBinary);
        try {
            $uploadCsrf = $wsCrawler3->filter('form[action$="/upload"] input[name="_token"]')->attr('value');
            self::assertIsString($uploadCsrf);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facilityZip->getIdString()),
                ['_token' => $uploadCsrf],
                ['workspace_archive' => new UploadedFile($tmpZip, 'workspace.zip', 'application/zip', null, true)],
            );
            self::assertResponseRedirects();
            $this->client->followRedirect();
        } finally {
            @unlink($tmpZip);
        }

        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Springen -&gt; Gruppe B 10:00-12:00', (string) $this->client->getResponse()->getContent());

        // Still 0 operational DB rows
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));

        // Cross-tenant isolation: Leitung of facilityZip gets 403 on otherFacility event-templates & my-events
        $this->client->request('GET', sprintf('/facilities/%s/schedule/my-events', $otherFacility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/automation/event-templates/save', $otherFacility->getIdString()), [
            '_token' => $this->generateCsrfTokenForSession('automation_event_template_save_'.$otherFacility->getIdString()),
            'name' => 'Cross Tenant Hack',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function generateCsrfTokenForSession(string $tokenId): string
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        static::getContainer()->get('request_stack')->push($request);

        /** @var CsrfTokenManagerInterface $tokenManager */
        $tokenManager = static::getContainer()->get('security.csrf.token_manager');

        return $tokenManager->getToken($tokenId)->getValue();
    }
}
