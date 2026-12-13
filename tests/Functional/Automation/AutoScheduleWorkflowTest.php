<?php

declare(strict_types=1);

namespace App\Tests\Functional\Automation;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffQualification;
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
use Symfony\Component\HttpFoundation\Response;

final class AutoScheduleWorkflowTest extends DatabaseWebTestCase
{
    public function testDatabaseModeConfigureGeneratePreviewAndAdoptDraftWorkflow(): void
    {
        $facility = $this->createFacility('Kita Auto-Planer DB', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe A'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff1 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Plan',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));
        $staff2 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Plan',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 30.0,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $lateShiftTypeId = $baseConfig->shiftTypes[4]->id;
        $workspaceRepo->save($snapshot->withAutomationConfig($baseConfig->withStaffingRules([
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000005001',
                name: 'Fruehdienst',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $baseConfig->shiftTypes[0]->id,
                startHour: 6,
                startMinute: 15,
                endHour: 7,
                endMinute: 30,
                minStaff: 1,
                maxStaff: 1,
                minQualifiedAdults: 1,
            ),
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000005002',
                name: 'Spaetdienst',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $lateShiftTypeId,
                startHour: 16,
                startMinute: 30,
                endHour: 17,
                endMinute: 30,
                minStaff: 1,
                maxStaff: 1,
                minQualifiedAdults: 1,
            ),
        ])));

        $leitung = $this->createUser(
            email: 'leitung-autosched-db@example.test',
            displayName: 'Leitung AutoSched',
            plainPassword: 'PasswordSched123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $facilityId = $facility->getIdString();
        $baseUrl = sprintf('/facilities/%s/automation', $facilityId);

        // 1. Save Fairness Policy
        $crawler = $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();
        $fairnessForm = $crawler->selectButton('Fairness-Regeln speichern')->form([
            'default_target_late_shifts_per_week' => '1',
            'default_max_late_shifts_per_week' => '2',
            'max_friday_late_shifts_per_rolling_weeks' => '1',
            'friday_late_shift_rolling_window_weeks' => '4',
            'early_shift_type_code' => 'fruehdienst',
            'late_shift_type_code' => 'spaetdienst',
            'late_gap_shift_type_code' => 'spaetschicht',
            'enforce_min_rest_period' => '1',
            'enforce_max_daily_work_time' => '1',
        ]);
        $this->client->submit($fairnessForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Fairness- und Ruhezeit-Regeln wurden gespeichert.');

        // 2. Save Employee Scheduling Profile for Berta (Monday late shift preference)
        $profileToken = (string) $crawler->filter('form[action$="/employee-profiles/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $baseUrl.'/employee-profiles/save', [
            '_token' => $profileToken,
            'staff_id' => $staff2->id->toString(),
            'auto_schedule_enabled' => '1',
            'allowed_weekdays' => ['1', '2', '3', '4', '5'],
            'earliest_start' => '07:30',
            'latest_end' => '15:30',
            'preferred_start' => '08:00',
            'allow_secondary_areas' => '1',
            'allowance_enabled' => [$lateShiftTypeId => '1'],
            'allowance_min' => [$lateShiftTypeId => '0'],
            'allowance_target' => [$lateShiftTypeId => '1'],
            'allowance_max' => [$lateShiftTypeId => '1'],
            'allowance_allowed_weekdays' => [$lateShiftTypeId => ['1', '2', '3', '4', '5']],
            'allowance_preferred_weekdays' => [$lateShiftTypeId => ['1']],
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Mitarbeiter-Planungsprofil wurde gespeichert.');
        self::assertSelectorTextContains('body', 'Berta Plan');

        // 3. Open Auto-Schedule page and generate draft for KW 8
        $crawler = $this->client->request('GET', $baseUrl.'/auto-schedule?week=8');
        self::assertResponseIsSuccessful();
        $genForm = $crawler->selectButton('Vorschlag berechnen')->form([
            'from_week' => '8',
            'to_week' => '8',
            'conflict_mode' => 'preserve_absences_and_existing',
        ]);
        $this->client->submit($genForm);
        self::assertResponseRedirects();
        $previewCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Entwurf - noch nicht gespeichert');
        self::assertSelectorTextContains('body', 'Optimal');
        self::assertSelectorTextContains('body', '11:30 - 17:30');

        // CRITICAL: DB schedule must NOT be modified yet before adopting draft!
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));

        // 4. Adopt draft into schedule -> redirects straight to /facilities/{id}/schedule/2026/8
        $adoptForm = $previewCrawler->selectButton('Entwurf in Dienstplan uebernehmen')->form();
        $this->client->submit($adoptForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/schedule/2026/8', $facilityId));
        $scheduleCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Auto-Planer');
        self::assertSelectorTextContains('[data-coverage-panel]', 'Optimal');

        // Verify persisted in DB for both staff members!
        $this->entityManager->clear();
        $reloaded = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->weeks);
        self::assertSame(8, $reloaded->weeks[0]->weekNumber);
        self::assertCount(2, $reloaded->weeks[0]->employeeRows);
        self::assertNotNull($reloaded->automationConfig);
        self::assertNotNull($reloaded->automationConfig->fairnessPolicy);
        self::assertCount(1, $reloaded->automationConfig->employeeProfiles);
        self::assertTrue($reloaded->automationConfig->employeeProfiles[0]->staffId->equals($staff2->id));
        self::assertFalse($staff1->id->equals($staff2->id));
    }

    public function testFileZipModeAutoSchedulePersistsZeroDbRowsAndRoundtripsProfilesAndShifts(): void
    {
        $facility = $this->createFacility('Kita Auto-Planer ZIP', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);

        $leitung = $this->createUser(
            email: 'leitung-autosched-zip@example.test',
            displayName: 'Leitung AutoZIP',
            plainPassword: 'PasswordAutoZip123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $facilityId = $facility->getIdString();

        // Initialize empty session workspace
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityId));
        $this->client->submit($crawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();

        // Create two staff members in session
        foreach (['Clara ZIP', 'David ZIP'] as $name) {
            $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facilityId));
            $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
            $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facilityId), [
                '_token' => $token,
                'display_name' => $name,
                'qualification' => StaffQualification::Fachkraft->value,
                'is_key_holder' => '1',
                'weekly_work_days' => '5',
                'weekly_hours' => '40.0',
                'annual_leave_days' => '30',
                'carryover_leave_days' => '0',
                'overtime_carryover_minutes' => '0',
                'azv_days' => '0',
                'regeneration_days' => '0',
                'is_active' => '1',
            ]);
            self::assertResponseRedirects();
        }

        // Load default staffing rules, save fairness policy & employee profile
        $baseUrl = sprintf('/facilities/%s/automation', $facilityId);
        $crawler = $this->client->request('GET', $baseUrl);
        $this->client->submit($crawler->selectButton('Kita/Hort Standard-Regelwerk laden')->form());
        $crawler = $this->client->followRedirect();

        $this->client->submit($crawler->selectButton('Fairness-Regeln speichern')->form([
            'default_target_late_shifts_per_week' => '1',
            'default_max_late_shifts_per_week' => '2',
            'max_friday_late_shifts_per_rolling_weeks' => '1',
            'friday_late_shift_rolling_window_weeks' => '4',
            'enforce_min_rest_period' => '1',
            'enforce_max_daily_work_time' => '1',
        ]));
        $crawler = $this->client->followRedirect();

        $firstStaffId = (string) $crawler->filter('#prof-staff option')->first()->attr('value');
        $profileToken = (string) $crawler->filter('form[action$="/employee-profiles/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $baseUrl.'/employee-profiles/save', [
            '_token' => $profileToken,
            'staff_id' => $firstStaffId,
            'auto_schedule_enabled' => '1',
            'allowed_weekdays' => ['1', '2', '3', '4', '5'],
            'earliest_start' => '06:15',
            'latest_end' => '17:30',
            'preferred_start' => '07:30',
            'allow_secondary_areas' => '1',
        ]);
        self::assertResponseRedirects();

        // Generate & adopt draft for KW 6
        $crawler = $this->client->request('GET', $baseUrl.'/auto-schedule?week=6');
        $this->client->submit($crawler->selectButton('Vorschlag berechnen')->form([
            'from_week' => '6',
            'to_week' => '6',
            'conflict_mode' => 'preserve_absences_and_existing',
        ]));
        $previewCrawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Entwurf - noch nicht gespeichert');

        $this->client->submit($previewCrawler->selectButton('Entwurf in Dienstplan uebernehmen')->form());
        self::assertResponseRedirects(sprintf('/facilities/%s/schedule/2026/6', $facilityId));
        $this->client->followRedirect();

        // CRITICAL PRIVACY ASSERTION: 0 rows in operational DB tables!
        $this->assertZeroOperationalRowsInDatabase();

        // Download .zip, clear session, re-upload .zip
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download', $facilityId));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotSame('', $zipBinary);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityId));
        $this->client->submit($crawler->selectButton('Sitzung schliessen')->form());
        self::assertResponseRedirects();

        $tmpZip = tempnam(sys_get_temp_dir(), 'dpz_autosched_zip_');
        self::assertIsString($tmpZip);
        try {
            file_put_contents($tmpZip, $zipBinary);
            $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facilityId));
            $uploadToken = (string) $crawler->filter('form[action$="/workspace/upload"] input[name="_token"]')->attr('value');
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facilityId),
                ['_token' => $uploadToken],
                ['workspace_archive' => new UploadedFile($tmpZip, 'workspace.zip', 'application/zip', null, true)],
            );
            self::assertResponseRedirects();
        } finally {
            @unlink($tmpZip);
        }

        // Verify profiles, fairness policy, and adopted shifts survived ZIP roundtrip
        $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Wunschstart: 07:30');

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/6', $facilityId));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Clara ZIP');

        $this->assertZeroOperationalRowsInDatabase();
    }

    public function testAccessControlBlocksUnauthorizedUsersAndScopesAreaPlaner(): void
    {
        $carrier = $this->createCarrier('Traeger AutoSched');
        $facilityA = $this->createFacility('Kita AutoSched A', FacilityType::Kita, 2026, FacilityStorageMode::Database, $carrier->getId());
        $facilityB = $this->createFacility('Kita AutoSched B', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaAllowed = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Krippe'));
        $areaForbidden = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Hort'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffAllowed = $createStaff->handle(new CreateStaffMemberCommand($facilityA->getId(), 'Krippe MA', areaId: $areaAllowed->getId(), weeklyWorkDays: 5, weeklyHours: 40.0));
        $staffForbidden = $createStaff->handle(new CreateStaffMemberCommand($facilityA->getId(), 'Hort MA', areaId: $areaForbidden->getId(), weeklyWorkDays: 5, weeklyHours: 40.0));

        $baseUrlA = sprintf('/facilities/%s/automation', $facilityA->getIdString());

        // 1. ROLE_MITARBEITER gets 403 on all auto-schedule routes
        $mitarbeiter = $this->createUser(
            email: 'ma-autosched@example.test',
            displayName: 'Max MA',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staffAllowed->id,
        );
        $this->client->loginUser($mitarbeiter);

        $this->client->request('GET', $baseUrlA.'/auto-schedule');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', $baseUrlA.'/auto-schedule/generate');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', $baseUrlA.'/fairness-policy/save');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', $baseUrlA.'/employee-profiles/save');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. Read-only ROLE_CARRIER gets 403 on all auto-schedule routes
        $readOnlyCarrier = $this->createUser(
            email: 'carrier-ro-autosched@example.test',
            displayName: 'Traeger RO',
            plainPassword: 'PasswordCar123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $this->loginUserWithMfa($readOnlyCarrier);

        $this->client->request('GET', $baseUrlA.'/auto-schedule');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', $baseUrlA.'/auto-schedule/generate');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', $baseUrlA.'/fairness-policy/save');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Cross-tenant user gets 403
        $leitungB = $this->createUser(
            email: 'leitung-b-autosched@example.test',
            displayName: 'Leitung B',
            plainPassword: 'PasswordLb123!',
            role: UserRole::Leitung,
            facilityId: $facilityB->getId(),
        );
        $this->client->loginUser($leitungB);
        $this->client->request('GET', $baseUrlA.'/auto-schedule');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 4. Area-scoped ROLE_PLANER can generate & adopt ONLY for staff inside allowedAreaIds
        $planer = $this->createUser(
            email: 'planer-scoped-autosched@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'PasswordPl123!',
            role: UserRole::Planer,
            facilityId: $facilityA->getId(),
            allowedAreaIds: [$areaAllowed->getId()],
        );
        $this->client->loginUser($planer);

        // Cannot modify facility-wide fairness policy
        $this->client->request('POST', $baseUrlA.'/fairness-policy/save');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Can generate & adopt auto-schedule draft
        $crawler = $this->client->request('GET', $baseUrlA.'/auto-schedule?week=4');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Vorschlag berechnen')->form([
            'from_week' => '4',
            'to_week' => '4',
            'conflict_mode' => 'preserve_absences_and_existing',
        ]));
        $previewCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($previewCrawler->selectButton('Entwurf in Dienstplan uebernehmen')->form());
        self::assertResponseRedirects(sprintf('/facilities/%s/schedule/2026/4', $facilityA->getIdString()));

        // Verify ONLY Krippe MA (allowed area) was scheduled, Hort MA untouched!
        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $reloaded = $workspaceRepo->load($facilityA->getId(), 2026);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->weeks);
        self::assertCount(1, $reloaded->weeks[0]->employeeRows);
        self::assertTrue($reloaded->weeks[0]->employeeRows[0]->staffId->equals($staffAllowed->id));
        self::assertFalse($reloaded->weeks[0]->employeeRows[0]->staffId->equals($staffForbidden->id));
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
