<?php

declare(strict_types=1);

namespace App\Tests\Functional\Automation;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffQualification;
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

final class AutomationWorkflowTest extends DatabaseWebTestCase
{
    public function testDatabaseModeFullAutomationAndLiveScheduleCoverageWorkflow(): void
    {
        $facility = $this->createFacility('Kita Automation DB', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaKrippe = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
        $areaHort = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Hort'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Fachkraft',
            areaId: $areaKrippe->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
            secondaryAreaIds: [$areaHort->getId()],
        ));
        $staffB = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Ben Azubi',
            areaId: $areaKrippe->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            qualification: StaffQualification::Auszubildender,
            isKeyHolder: false,
        ));

        // Seed KW 1 with Monday shift for Anna and KW 3 Monday Urlaub for Ben
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $workspaceRepo->save($snapshot->withWeeks([
            new WeekScheduleRecord(1, [], [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 14, 15)),
                ]),
            ]),
            new WeekScheduleRecord(3, [], [
                new EmployeeWeekRecord($staffB->id, [
                    1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                ]),
            ]),
        ]));

        $leitung = $this->createUser(
            email: 'leitung-auto-db@example.test',
            displayName: 'Leitung Auto',
            plainPassword: 'PasswordAuto123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $baseUrl = sprintf('/facilities/%s/automation', $facility->getIdString());

        // 1. Open Automation Hub and create custom shift type
        $crawler = $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Fruehdienst');

        $shiftTypeForm = $crawler->selectButton('Schichttyp speichern')->form([
            'code' => 'MIT',
            'name' => 'Mittagsband',
            'start_time' => '11:30',
            'end_time' => '13:30',
            'sort_order' => '5',
        ]);
        $this->client->submit($shiftTypeForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Mittagsband');

        // 2. Create a Staffing Rule (Fruehdienst 06:15-07:30 Mon, minStaff=1, minQualifiedAdults=1, requireKeyHolder=true)
        $ruleToken = (string) $crawler->filter('form[action$="/staffing-rules/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $baseUrl.'/staffing-rules/save', [
            '_token' => $ruleToken,
            'name' => 'Fruehdienst Montag',
            'area_id' => '',
            'shift_type_id' => '',
            'start_time' => '06:15',
            'end_time' => '07:30',
            'weekdays' => ['1'],
            'min_staff' => '1',
            'ideal_staff' => '2',
            'max_staff' => '',
            'min_qualified_adults' => '1',
            'require_key_holder' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Fruehdienst Montag');

        // 3. Save KW 1 as Week Template and apply to KW 2
        $saveTplForm = $crawler->selectButton('Als Wochenvorlage speichern')->form([
            'source_week' => '1',
            'name' => 'Kita Regelwoche',
            'description' => 'Standardplan',
        ]);
        $this->client->submit($saveTplForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Kita Regelwoche');

        $applyTplForm = $crawler->selectButton('Vorlage anwenden')->form([
            'from_week' => '2',
            'to_week' => '2',
            'conflict_mode' => 'preserve_absences_and_existing',
        ]);
        $this->client->submit($applyTplForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Wochenvorlage angewendet');

        // 4. Create Recurring Pattern for Ben and apply to KW 2..3 (KW 3 Mon Urlaub must be protected!)
        $patternToken = (string) $crawler->filter('form[action$="/patterns/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $baseUrl.'/patterns/save', [
            '_token' => $patternToken,
            'name' => 'Ben Montag',
            'staff_id' => $staffB->id->toString(),
            'day_1_start' => '06:15',
            'day_1_end' => '12:00',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Ben Montag');

        $applyPatternForm = $crawler->selectButton('Muster anwenden')->form([
            'from_week' => '2',
            'to_week' => '3',
            'conflict_mode' => 'preserve_absences_and_existing',
        ]);
        $this->client->submit($applyPatternForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', '1 Tage uebernommen, 1 Abwesenheiten geschuetzt');

        // 5. Create Rolling Rotation across Anna & Ben and apply KW 4..5
        $rotationToken = (string) $crawler->filter('form[action$="/rotations/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $baseUrl.'/rotations/save', [
            '_token' => $rotationToken,
            'name' => 'Frueh-Rotation',
            'start_time' => '06:15',
            'end_time' => '07:30',
            'day_note' => 'Schluessel',
            'weekdays' => ['1'],
            'participant_staff_ids' => [$staffA->id->toString(), $staffB->id->toString()],
            'anchor_week' => '4',
            'rotation_interval_weeks' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Frueh-Rotation');

        $applyRotationForm = $crawler->selectButton('Rotation anwenden')->form([
            'from_week' => '4',
            'to_week' => '5',
        ]);
        $this->client->submit($applyRotationForm);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Rollender Dienst angewendet');

        // 6. Verify Live Coverage on Weekly Schedule KW 2 (Anna + Ben both work 06:15-07:30 -> Optimal!)
        $scheduleUrl = sprintf('/facilities/%s/schedule/2026/2', $facility->getIdString());
        $scheduleCrawler = $this->client->request('GET', $scheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-coverage-panel]', 'Optimal');

        // 7. Verify Live Preview JSON updates coverage immediately when Anna's shift is removed (only Ben Azubi remains -> Violation!)
        $csrfToken = (string) $scheduleCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $this->client->request(
            'POST',
            $scheduleUrl.'/preview',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            json_encode([
                'selectedAreaId' => null,
                'detailLevel' => 3,
                'rows' => [
                    [
                        'staffId' => $staffA->id->toString(),
                        'weeklyWorkDaysOverride' => null,
                        'extraRowVisible' => false,
                        'days' => [
                            '1' => [
                                'dayOfWeek' => 1,
                                'block1Start' => null,
                                'block1End' => null,
                                'block2Start' => null,
                                'block2End' => null,
                                'dayNote' => 'Urlaub',
                                'manualBreakCorrectionMinutes' => 0,
                                'manualOvertimeCorrectionDecimal' => 0,
                                'manualOvertimeCorrectionMinutes' => 0,
                                'weeklyHoursOverride' => null,
                            ],
                        ],
                    ],
                ],
            ], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, schedule: array{coverageReport: array{overallStatus: string, violationCount: int}}} $previewData */
        $previewData = json_decode((string) $this->client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR);
        self::assertTrue($previewData['ok']);
        self::assertSame('violation', $previewData['schedule']['coverageReport']['overallStatus']);
        self::assertSame(1, $previewData['schedule']['coverageReport']['violationCount']);
    }

    public function testFileZipModePersistsZeroDbRowsAndRoundtripsAutomationAndQualifications(): void
    {
        $facility = $this->createFacility('Kita Automation ZIP', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createArea->handle(new CreateAreaCommand($facility->getId(), 'EG Krippe'));
        $areaB = $createArea->handle(new CreateAreaCommand($facility->getId(), 'OG Hort'));

        $leitung = $this->createUser(
            email: 'leitung-auto-zip@example.test',
            displayName: 'Leitung ZIP',
            plainPassword: 'PasswordZip123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $facilityIdString = $facility->getIdString();

        // Empty state before workspace loaded
        $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityIdString));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein Arbeitsbereich geladen');

        // Initialize session workspace
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityIdString));
        $this->client->submit($crawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();

        // Create staff member with qualification, key holder, and secondary area via HTTP
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facilityIdString));
        $staffToken = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facilityIdString), [
            '_token' => $staffToken,
            'display_name' => 'Clara Springerin',
            'personnel_number' => 'SP-1',
            'area_id' => $areaA->getIdString(),
            'qualification' => StaffQualification::Ergaenzungskraft->value,
            'is_key_holder' => '1',
            'secondary_area_ids' => [$areaB->getIdString()],
            'weekly_work_days' => '5',
            'weekly_hours' => '35.0',
            'annual_leave_days' => '30',
            'carryover_leave_days' => '0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0',
            'regeneration_days' => '0',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facilityIdString));

        // Load Kita/Hort default staffing rules & create custom shift type in session
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityIdString));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Kita/Hort Standard-Regelwerk laden')->form());
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Fruehdienst (Mindestbesetzung)');
        self::assertSelectorTextContains('body', 'Ungespeicherte Aenderungen im Datei-/ZIP-Modus');

        // Create a Week Template from KW 1 in session
        $this->client->submit($crawler->selectButton('Als Wochenvorlage speichern')->form([
            'source_week' => '1',
            'name' => 'ZIP-Vorlage',
        ]));
        self::assertResponseRedirects();
        $this->client->followRedirect();

        // CRITICAL PRIVACY ASSERTION: 0 rows in all operational DB tables
        $this->assertZeroOperationalRowsInDatabase();

        // Download .zip archive
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download', $facilityIdString));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotSame('', $zipBinary);

        // Clear session workspace
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityIdString));
        $this->client->submit($crawler->selectButton('Sitzung schliessen')->form());
        self::assertResponseRedirects();

        // Confirm automation hub is empty after clear
        $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityIdString));
        self::assertSelectorTextContains('body', 'Kein Arbeitsbereich geladen');

        // Re-import downloaded .zip
        $tmpZip = tempnam(sys_get_temp_dir(), 'dpz_auto_zip_');
        self::assertIsString($tmpZip);
        try {
            file_put_contents($tmpZip, $zipBinary);
            $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityIdString));
            $uploadToken = (string) $crawler->filter('form[action$="/workspace/upload"] input[name="_token"]')->attr('value');
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facilityIdString),
                ['_token' => $uploadToken],
                ['workspace_archive' => new UploadedFile($tmpZip, 'workspace.zip', 'application/zip', null, true)],
            );
            self::assertResponseRedirects();
        } finally {
            @unlink($tmpZip);
        }

        // Verify staff qualifications & secondary area survived ZIP roundtrip
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facilityIdString));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Clara Springerin');
        self::assertSelectorTextContains('body', 'Ergaenzungskraft');
        self::assertSelectorTextContains('body', 'Schluessel');
        self::assertSelectorTextContains('body', 'Springer: OG Hort');

        // Verify rules & templates survived ZIP roundtrip
        $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityIdString));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Fruehdienst (Mindestbesetzung)');
        self::assertSelectorTextContains('body', 'ZIP-Vorlage');

        // STILL ZERO operational DB rows!
        $this->assertZeroOperationalRowsInDatabase();
    }

    private function assertZeroOperationalRowsInDatabase(): void
    {
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(StaffMemberEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(FacilityAutomationConfigEntity::class)->count([]));
    }
}
