<?php

declare(strict_types=1);

namespace App\Tests\Functional\Automation;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\FairnessLimitTargetMode;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class RuleStudioWorkflowTest extends DatabaseWebTestCase
{
    public function testUnifiedRuleStudioTemplatesNonDestructiveAssignRemoveAndStaffFocusLink(): void
    {
        $facility = $this->createFacility('Kita Regel-Studio', FacilityType::Kita, 2026);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaKrippe = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $anna = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Anna Studio', areaId: $areaKrippe->getId()));
        $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Berta Standard', areaId: $areaKrippe->getId()));

        $leitung = $this->createUser(
            email: 'leitung-studio@example.test',
            displayName: 'Leitung Studio',
            plainPassword: 'PasswordStudio123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        // 1. Staff edit form links directly into the Regel-Studio with ?staff=<id>
        $staffEditCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $anna->id->toString()));
        self::assertResponseIsSuccessful();
        $studioLink = $staffEditCrawler->selectLink('Regeln im Regel-Studio oeffnen');
        self::assertCount(1, $studioLink);
        $studioHref = (string) $studioLink->attr('href');
        self::assertStringContainsString('staff='.$anna->id->toString(), $studioHref);

        // 2. Load unified Regel-Studio with ?staff=<id> focused
        $crawler = $this->client->request('GET', $studioHref);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Regel-Studio', $html);
        self::assertStringContainsString('Muss - Harte Grenze', $html);
        self::assertStringContainsString('Soll/Kann - Wunsch/Richtwert', $html);
        self::assertStringContainsString('Anna Studio', $html);
        self::assertStringContainsString('Berta Standard', $html);
        self::assertCount(1, $crawler->filter(sprintf('[data-studio-staff-card][data-staff-id="%s"].rule-studio-staff-card--focused', $anna->id->toString())));

        $studioRoot = $crawler->filter('[data-rule-studio]');
        self::assertCount(1, $studioRoot);
        $csrfToken = (string) $studioRoot->attr('data-csrf-token');
        self::assertNotSame('', $csrfToken);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes();
        $workspaceRepo->save($snapshot->withAutomationConfig($config));
        $earlyShiftTypeId = $config->shiftTypes[0]->id;
        $lateShiftTypeId = $config->shiftTypes[count($config->shiftTypes) - 1]->id;

        // 3. Create direct custom personal rule for Anna (e.g. latest end 16:00 + custom rolling limit 2 Monate)
        $profileCsrf = (string) $crawler->filter('#employee-profiles form input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/automation/employee-profiles/save', $facility->getIdString()), [
            '_token' => $profileCsrf,
            'staff_id' => $anna->id->toString(),
            'auto_schedule_enabled' => '1',
            'allowed_weekdays' => ['1', '2', '3', '4'],
            'earliest_start' => '07:30',
            'latest_end' => '16:00',
            'preferred_start' => '08:00',
            'allow_secondary_areas' => '1',
            'allowance_enabled' => [$lateShiftTypeId => '1'],
            'allowance_min' => [$lateShiftTypeId => '0'],
            'allowance_target' => [$lateShiftTypeId => '0'],
            'allowance_max' => [$lateShiftTypeId => '2'],
            'allowance_rolling_count' => [$lateShiftTypeId => '3'],
            'allowance_rolling_period_value' => [$lateShiftTypeId => '2'],
            'allowance_rolling_period_unit' => [$lateShiftTypeId => 'months'],
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        // 4. Create 2 reusable facility rule templates via JSON API (one with 60 Tage rolling limit!)
        $saveUrl = sprintf('/facilities/%s/automation/rule-templates/save', $facility->getIdString());
        $this->postJson($saveUrl, $csrfToken, [
            'name' => 'Kein Fruehdienst',
            'priority' => RulePriority::Must->value,
            'excludedShiftTypeIds' => [$earlyShiftTypeId],
            'earliestStartTime' => '08:00',
        ]);
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $tpl1Resp */
        $tpl1Resp = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($tpl1Resp['ok']);
        $tpl1Id = (string) $tpl1Resp['template']['id'];

        $this->postJson($saveUrl, $csrfToken, [
            'name' => 'Max. 4 Spaetdienste / 60 Tage',
            'priority' => RulePriority::Must->value,
            'maxShiftTypeId' => $lateShiftTypeId,
            'maxShiftCount' => 4,
            'maxShiftPeriod' => ['value' => 60, 'unit' => 'days'],
        ]);
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $tpl2Resp */
        $tpl2Resp = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($tpl2Resp['ok']);
        $tpl2Id = (string) $tpl2Resp['template']['id'];
        self::assertStringContainsString('60 Tage', (string) $tpl2Resp['template']['summary']);

        // 5. Assign BOTH templates to Anna (non-destructively!)
        $assignUrl = sprintf('/facilities/%s/automation/rule-templates/assign', $facility->getIdString());
        $this->postJson($assignUrl, $csrfToken, ['staffId' => $anna->id->toString(), 'templateId' => $tpl1Id]);
        self::assertResponseIsSuccessful();

        $this->postJson($assignUrl, $csrfToken, ['staffId' => $anna->id->toString(), 'templateId' => $tpl2Id]);
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $assignResp */
        $assignResp = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$tpl1Id, $tpl2Id], $assignResp['assignedTemplateIds']);

        // 6. Remove ONLY template #1 -> template #2 AND Anna's custom rules (07:30-16:00, Mo-Do, 2 Monate rolling cap) MUST survive 100% intact!
        $unassignUrl = sprintf('/facilities/%s/automation/rule-templates/unassign', $facility->getIdString());
        $this->postJson($unassignUrl, $csrfToken, ['staffId' => $anna->id->toString(), 'templateId' => $tpl1Id]);
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $unassignResp */
        $unassignResp = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$tpl2Id], $unassignResp['assignedTemplateIds']);

        $reloaded = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloaded);
        $annaProfile = $reloaded->automationConfig?->findEmployeeProfile($anna->id);
        self::assertNotNull($annaProfile);
        self::assertSame([$tpl2Id], $annaProfile->assignedRuleTemplateIds);
        self::assertSame([1, 2, 3, 4], $annaProfile->allowedWeekdays);
        self::assertSame('07:30', $annaProfile->earliestStartFormatted());
        self::assertSame('16:00', $annaProfile->latestEndFormatted());
        self::assertSame('08:00', $annaProfile->preferredStartFormatted());
        $lateAllowance = $annaProfile->findShiftAllowance($lateShiftTypeId);
        self::assertNotNull($lateAllowance);
        self::assertSame(3, $lateAllowance->rollingLimitCount);
        self::assertTrue($lateAllowance->rollingLimitPeriod?->equals(RollingRulePeriod::months(2)));

        // 7. Re-saving Anna's custom rules MUST preserve her assigned template ID ($tpl2Id)!
        $this->client->request('POST', sprintf('/facilities/%s/automation/employee-profiles/save', $facility->getIdString()), [
            '_token' => $profileCsrf,
            'staff_id' => $anna->id->toString(),
            'auto_schedule_enabled' => '1',
            'allowed_weekdays' => ['1', '2', '3', '4'],
            'earliest_start' => '07:45',
            'latest_end' => '16:15',
            'allow_secondary_areas' => '1',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $reloadedAfterProfileSave = $workspaceRepo->load($facility->getId(), 2026);
        $annaProfileAfter = $reloadedAfterProfileSave?->automationConfig?->findEmployeeProfile($anna->id);
        self::assertSame([$tpl2Id], $annaProfileAfter?->assignedRuleTemplateIds);

        // 8. Delete template #2 -> facility templates shrink and stale reference on Anna is pruned cleanly
        $deleteUrl = sprintf('/facilities/%s/automation/rule-templates/delete', $facility->getIdString());
        $this->postJson($deleteUrl, $csrfToken, ['id' => $tpl2Id]);
        self::assertResponseIsSuccessful();
        /** @var FacilityDirectoryInterface $facilityDir */
        $facilityDir = static::getContainer()->get(FacilityDirectoryInterface::class);
        $summaryAfterDelete = $facilityDir->findSummaryById($facility->getId());
        self::assertNotNull($summaryAfterDelete);
        self::assertCount(1, $summaryAfterDelete->ruleTemplates);
        /** @var PlanningWorkspaceRepositoryInterface $freshWorkspaceRepo */
        $freshWorkspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $annaProfilePruned = $freshWorkspaceRepo->load($facility->getId(), 2026)?->automationConfig?->findEmployeeProfile($anna->id);
        self::assertSame([], $annaProfilePruned?->assignedRuleTemplateIds);
    }

    public function testFlexibleRollingPeriodsPersistAndReturn422OnOutOfRangeValues(): void
    {
        $facility = $this->createFacility('Kita Perioden', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-perioden@example.test',
            displayName: 'Leitung Perioden',
            plainPassword: 'PasswordPeriod123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $fairnessCsrf = (string) $crawler->filter('#fairness-policy form input[name="_token"]')->attr('value');
        $studioCsrf = (string) $crawler->filter('[data-rule-studio]')->attr('data-csrf-token');

        $fairnessUrl = sprintf('/facilities/%s/automation/fairness-policy/save', $facility->getIdString());

        // Valid save: 60 Tage for late shifts, 2 Monate for early shifts, 45 Tage for Friday late fairness
        $this->client->request('POST', $fairnessUrl, [
            '_token' => $fairnessCsrf,
            'default_target_late_shifts_per_week' => '1',
            'default_max_late_shifts_per_week' => '2',
            'max_friday_late_shifts_per_rolling_weeks' => '1',
            'friday_late_shift_rolling_window_weeks' => '4',
            'friday_late_shift_period_value' => '45',
            'friday_late_shift_period_unit' => 'days',
            'default_max_late_shifts_limit' => '4',
            'default_late_shift_period_value' => '60',
            'default_late_shift_period_unit' => 'days',
            'default_max_early_shifts' => '5',
            'default_early_shift_period_value' => '2',
            'default_early_shift_period_unit' => 'months',
            'enforce_min_rest_period' => '1',
            'enforce_max_daily_work_time' => '1',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $savedPolicy = $workspaceRepo->load($facility->getId(), 2026)?->automationConfig?->fairnessPolicy;
        self::assertNotNull($savedPolicy);
        self::assertSame('60 Tage', $savedPolicy->defaultLateShiftPeriod?->formatGerman());
        self::assertSame('2 Monate', $savedPolicy->defaultEarlyShiftPeriod?->formatGerman());
        self::assertSame('45 Tage', $savedPolicy->effectiveFridayLatePeriod()->formatGerman());

        // Out-of-range rolling period on fairness -> HTTP 422
        $this->client->request('POST', $fairnessUrl, [
            '_token' => $fairnessCsrf,
            'default_target_late_shifts_per_week' => '1',
            'default_max_late_shifts_per_week' => '2',
            'max_friday_late_shifts_per_rolling_weeks' => '1',
            'friday_late_shift_rolling_window_weeks' => '4',
            'default_max_late_shifts_limit' => '4',
            'default_late_shift_period_value' => '366',
            'default_late_shift_period_unit' => 'days',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // Out-of-range rolling period on rule template (13 Monate) -> HTTP 422
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        $shiftTypeId = $snapshot?->automationConfig?->shiftTypes[0]->id ?? 'st-1';
        $this->postJson(sprintf('/facilities/%s/automation/rule-templates/save', $facility->getIdString()), $studioCsrf, [
            'name' => 'Ungueltig 13 Monate',
            'priority' => RulePriority::Must->value,
            'maxShiftTypeId' => $shiftTypeId,
            'maxShiftCount' => 3,
            'maxShiftPeriod' => ['value' => 13, 'unit' => 'months'],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testStrictRbacCsrfCrossTenantAndKioskIsolation(): void
    {
        $facilityA = $this->createFacility('Kita RBAC A', FacilityType::Kita, 2026);
        $facilityB = $this->createFacility('Kita RBAC B', FacilityType::Kita, 2026);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaAllowed = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Krippe'));
        $areaForeign = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Hort'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffAllowed = $createStaff->handle(new CreateStaffMemberCommand($facilityA->getId(), 'Eigener Bereich MA', areaId: $areaAllowed->getId()));
        $staffForeign = $createStaff->handle(new CreateStaffMemberCommand($facilityA->getId(), 'Fremder Bereich MA', areaId: $areaForeign->getId()));

        // Seed 1 facility rule template
        $facilityA->replaceRuleTemplates([
            new RuleTemplateRecord(
                id: 'tpl-rbac-1',
                name: 'Mittwoch frei',
                priority: RulePriority::Must,
                blockedWeekdays: [3],
            ),
        ]);
        $this->entityManager->flush();

        // 1. Area-restricted ROLE_PLANER: blocked 403 on facility templates & foreign area staff; allowed 200 on own area staff!
        $planer = $this->createUser(
            email: 'planer-studio-rbac@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $facilityA->getId(),
            allowedAreaIds: [$areaAllowed->getId()],
        );
        $this->client->loginUser($planer);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();
        $planerCsrf = (string) $crawler->filter('[data-rule-studio]')->attr('data-csrf-token');

        // Facility template save -> 403
        $this->postJson(sprintf('/facilities/%s/automation/rule-templates/save', $facilityA->getIdString()), $planerCsrf, [
            'name' => 'Verboten',
            'priority' => RulePriority::Must->value,
            'blockedWeekdays' => [5],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Assign to foreign area staff -> 403
        $this->postJson(sprintf('/facilities/%s/automation/rule-templates/assign', $facilityA->getIdString()), $planerCsrf, [
            'staffId' => $staffForeign->id->toString(),
            'templateId' => 'tpl-rbac-1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Assign to own area staff with invalid CSRF -> 403
        $this->postJson(sprintf('/facilities/%s/automation/rule-templates/assign', $facilityA->getIdString()), 'invalid-csrf-token', [
            'staffId' => $staffAllowed->id->toString(),
            'templateId' => 'tpl-rbac-1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Assign to own area staff with valid CSRF -> 200
        $this->postJson(sprintf('/facilities/%s/automation/rule-templates/assign', $facilityA->getIdString()), $planerCsrf, [
            'staffId' => $staffAllowed->id->toString(),
            'templateId' => 'tpl-rbac-1',
        ]);
        self::assertResponseIsSuccessful();

        // 2. ROLE_MITARBEITER -> 403 on all Studio endpoints
        $mitarbeiter = $this->createUser(
            email: 'ma-studio-rbac@example.test',
            displayName: 'Mitarbeiter Block',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staffAllowed->id,
        );
        $this->client->loginUser($mitarbeiter);

        $this->postJson(sprintf('/facilities/%s/automation/rule-templates/assign', $facilityA->getIdString()), $planerCsrf, [
            'staffId' => $staffAllowed->id->toString(),
            'templateId' => 'tpl-rbac-1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Cross-tenant Leitung B -> 403 on Facility A Studio endpoints
        $leitungB = $this->createUser(
            email: 'leitung-b-rbac@example.test',
            displayName: 'Leitung B',
            plainPassword: 'PasswordB123!',
            role: UserRole::Leitung,
            facilityId: $facilityB->getId(),
        );
        $this->loginUserWithMfa($leitungB);

        $this->postJson(sprintf('/facilities/%s/automation/rule-templates/save', $facilityA->getIdString()), $planerCsrf, [
            'name' => 'Cross Tenant',
            'priority' => RulePriority::Must->value,
            'blockedWeekdays' => [1],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 4. Kiosk PIN session -> strictly blocked from Regel-Studio & JSON endpoints
        $leitungA = $this->createUser(
            email: 'leitung-a-kiosk-block@example.test',
            displayName: 'Leitung Kiosk Test',
            plainPassword: 'PasswordKiosk123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $this->client->loginUser($leitungA);
        $this->client->request('GET', '/login');
        $session = $this->client->getRequest()->getSession();
        $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facilityA->getIdString());
        $session->save();

        $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityA->getIdString()));
        $kioskStatus = $this->client->getResponse()->getStatusCode();
        self::assertTrue(
            in_array($kioskStatus, [Response::HTTP_FORBIDDEN, Response::HTTP_FOUND], true),
            sprintf('Expected Kiosk session to be blocked (403 or redirect to kiosk punch), got %d.', $kioskStatus),
        );
    }

    public function testPhase25bFiveCalmTabsEachAreaUnifiedFairnessAndTagesvorlagen(): void
    {
        $facility = $this->createFacility('Kita Phase 25B', FacilityType::Kita, 2026);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
        $createArea->handle(new CreateAreaCommand($facility->getId(), 'Hort'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Clara 25B'));

        $leitung = $this->createUser(
            email: 'leitung-25b@example.test',
            displayName: 'Leitung 25B',
            plainPassword: 'Password25b123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        // 1. Legacy ?tab=abdeckung redirects cleanly to the weekly schedule
        $this->client->request('GET', sprintf('/facilities/%s/automation?tab=abdeckung', $facility->getIdString()));
        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringContainsString('/schedule/2026/', $location);

        // 2. Verify 5 calm flat configuration tabs (NO obsolete "Live-Abdeckung" tab!)
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $tabs = $crawler->filter('[data-section-tabs="automation-hub"] [role="tab"]');
        self::assertCount(5, $tabs);
        $tabKeys = $tabs->each(static fn ($node): string => (string) $node->attr('data-tab-key'));
        self::assertSame(
            ['mitarbeiter-regeln', 'besetzungsregeln', 'fairness-grenzen', 'schichten', 'vorlagen'],
            $tabKeys,
        );
        self::assertCount(0, $crawler->filter('#automation-tab-coverage, #live-coverage'));
        self::assertCount(1, $crawler->filter('#automation-unsaved-dialog'));

        // 3. Verify 3 separate (i) tooltips for Min/Ideal/Max & Sa/So checkboxes (Mo-Fr checked, Sa/So unchecked)
        self::assertCount(1, $crawler->filter('#info-tip-automation-rule-min-tip'));
        self::assertCount(1, $crawler->filter('#info-tip-automation-rule-ideal-tip'));
        self::assertCount(1, $crawler->filter('#info-tip-automation-rule-max-tip'));
        $checkedCreateDays = $crawler->filter('#staffing-rules form[data-track-unsaved] input[name="weekdays[]"][checked]');
        self::assertCount(5, $checkedCreateDays);
        $allCreateDays = $crawler->filter('#staffing-rules form[data-track-unsaved] input[name="weekdays[]"]');
        self::assertCount(7, $allCreateDays);

        // 4. Save an "each_area" staffing rule with Saturday enabled
        $staffingCsrf = (string) $crawler->filter('#staffing-rules form[data-track-unsaved] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/automation/staffing-rules/save', $facility->getIdString()), [
            '_token' => $staffingCsrf,
            'name' => 'Kernzeit je Gruppe',
            'scope_mode' => StaffingRuleScopeMode::EachArea->value,
            'area_id' => '',
            'start_time' => '09:00',
            'end_time' => '14:00',
            'weekdays' => ['1', '2', '3', '4', '5', '6'],
            'min_staff' => '2',
            'ideal_staff' => '3',
            'min_qualified_adults' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $afterStaffing = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterStaffing?->automationConfig);
        $savedRule = $afterStaffing->automationConfig->staffingRules[0] ?? null;
        self::assertNotNull($savedRule);
        self::assertSame(StaffingRuleScopeMode::EachArea, $savedRule->scopeMode);
        self::assertNull($savedRule->areaId);
        self::assertSame([1, 2, 3, 4, 5, 6], $savedRule->weekdays);

        // 5. Save unified fairness shift-limit rules (shift_type + manual_range) and verify 422 on invalid bounds
        $fairnessCsrf = (string) $crawler->filter('#fairness-policy form input[name="_token"]')->attr('value');
        $fairnessUrl = sprintf('/facilities/%s/automation/fairness-policy/save', $facility->getIdString());

        $this->client->request('POST', $fairnessUrl, [
            '_token' => $fairnessCsrf,
            'limit_rules_submitted' => '1',
            'limit_rules_json' => json_encode([
                [
                    'id' => 'fl-st-late',
                    'label' => 'Spaetdienst Woche',
                    'target_mode' => FairnessLimitTargetMode::ShiftType->value,
                    'shift_type_code' => 'spaetdienst',
                    'weekdays' => [1, 2, 3, 4, 5],
                    'max_must' => 2,
                    'max_should' => 1,
                    'period' => ['value' => 1, 'unit' => 'weeks'],
                ],
                [
                    'id' => 'fl-manual-sat',
                    'label' => 'Samstag Nachmittag',
                    'target_mode' => FairnessLimitTargetMode::ManualRange->value,
                    'start_time' => '14:00',
                    'end_time' => '17:00',
                    'weekdays' => [6],
                    'max_must' => 1,
                    'max_should' => null,
                    'period' => ['value' => 4, 'unit' => 'weeks'],
                ],
            ], JSON_THROW_ON_ERROR),
            'enforce_min_rest_period' => '1',
            'enforce_max_daily_work_time' => '1',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        $afterFairness = $workspaceRepo->load($facility->getId(), 2026);
        $savedLimits = $afterFairness?->automationConfig?->fairnessPolicy?->effectiveLimitRules() ?? [];
        self::assertCount(2, $savedLimits);
        self::assertSame(FairnessLimitTargetMode::ManualRange, $savedLimits[1]->targetMode);
        self::assertSame([6], $savedLimits[1]->weekdays);

        // Invalid unified rule (maxShould > maxMust) -> 422
        $this->client->request('POST', $fairnessUrl, [
            '_token' => $fairnessCsrf,
            'limit_rules_submitted' => '1',
            'limit_rules_json' => json_encode([
                [
                    'id' => 'fl-bad',
                    'label' => 'Ungueltig',
                    'target_mode' => FairnessLimitTargetMode::ShiftType->value,
                    'shift_type_code' => 'spaetdienst',
                    'weekdays' => [],
                    'max_must' => 1,
                    'max_should' => 3,
                    'period' => ['value' => 1, 'unit' => 'weeks'],
                ],
            ], JSON_THROW_ON_ERROR),
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // 6. Tagesvorlagen in Tab 5 reuse 24B-1 endpoint & immediately appear in weekly schedule
        $dayTplRoot = $crawler->filter('[data-automation-day-templates]');
        self::assertCount(1, $dayTplRoot);
        $dayTplCsrf = (string) $dayTplRoot->attr('data-csrf-token');
        $dayTplSaveUrl = (string) $dayTplRoot->attr('data-facility-save-url');

        $this->postJson($dayTplSaveUrl, $dayTplCsrf, [
            'label' => 'Frueh 25B',
            'mode' => 'start_only',
            'startTime' => '06:30',
            'endTime' => null,
        ]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Frueh 25B', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postJson(string $url, string $csrfToken, array $body): void
    {
        $this->client->request(
            method: 'POST',
            uri: $url,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
    }
}
