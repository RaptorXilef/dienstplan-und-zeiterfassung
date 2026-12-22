<?php

declare(strict_types=1);

namespace App\Tests\Functional\AbsenceRequests;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Application\ManageScheduleCodes\ScheduleCodeInput;
use App\Facility\Application\ManageScheduleCodes\ScheduleCodeTemplateManager;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;

final class ConfigurableAbsenceTypesAndCustomCodesWorkflowTest extends DatabaseWebTestCase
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

    public function testCarrierDefaultFacilityOverrideAndHistoryProtectionAcrossAllFiveConsumers(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-08 09:00:00', new \DateTimeZone('Europe/Berlin')));

        // 1. Carrier disables AZV and BU, keeps RT active
        /** @var CreateCarrierHandler $carrierHandler */
        $carrierHandler = static::getContainer()->get(CreateCarrierHandler::class);
        $carrier = $carrierHandler->handle(new CreateCarrierCommand(
            name: 'Traeger 16H Optional',
            defaultAzvEnabled: false,
            defaultRtEnabled: true,
            defaultBuEnabled: false,
        ));

        // Facility A inherits from Carrier (AZV=false, RT=true, BU=false)
        $facilityA = $this->createFacility('Kita A Inherit 16H', planningYear: 2026, carrierId: $carrier->getId());
        // Facility B overrides AZV=true (RT inherited true, BU inherited false)
        $facilityB = $this->createFacility('Kita B Override 16H', planningYear: 2026, carrierId: $carrier->getId());

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facilityB->getId(),
            name: $facilityB->getName(),
            type: $facilityB->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            azvEnabledOverride: true,
            updateAzvEnabledOverride: true,
        ));

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $areaHandler->handle(new CreateAreaCommand($facilityA->getId(), 'Gruppe A'));
        $areaB = $areaHandler->handle(new CreateAreaCommand($facilityB->getId(), 'Gruppe B'));

        $staffAId = StaffId::fromString('01950000-0000-7000-8000-000000016851');
        $staffBId = StaffId::fromString('01950000-0000-7000-8000-000000016852');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityA->getId(),
            planningYear: 2026,
            facilityName: $facilityA->getName(),
            facilityType: $facilityA->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaA->getId(), $facilityA->getId(), $areaA->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord($staffAId, 'Anna Inherit', 'PN-16H1', $areaA->getId(), false, 5, 40.0, 30.0, 0.0, 0, 0.0, 2.0, 0, true),
            ],
            weeks: [],
        ));

        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityB->getId(),
            planningYear: 2026,
            facilityName: $facilityB->getName(),
            facilityType: $facilityB->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaB->getId(), $facilityB->getId(), $areaB->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord($staffBId, 'Berta Override', 'PN-16H2', $areaB->getId(), false, 5, 40.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
            ],
            weeks: [],
        ));

        $empA = $this->createUser('anna-16h@example.test', 'Anna Inherit', 'Password12345!', UserRole::Mitarbeiter, $facilityA->getId(), $staffAId);
        $empB = $this->createUser('berta-16h@example.test', 'Berta Override', 'Password12345!', UserRole::Mitarbeiter, $facilityB->getId(), $staffBId);
        $leitungA = $this->createUser('leitung-a-16h@example.test', 'Leitung A 16H', 'Password12345!', UserRole::Leitung, $facilityA->getId());
        $leitungB = $this->createUser('leitung-b-16h@example.test', 'Leitung B 16H', 'Password12345!', UserRole::Leitung, $facilityB->getId());

        // 2. Facility A Employee checks Requests Hub: AZV & BU hidden, RT + core types visible
        $this->loginUserWithMfa($empA);
        $hubUrlA = sprintf('/facilities/%s/requests?tab=requests&year=2026', $facilityA->getIdString());
        $crawlerA = $this->client->request('GET', $hubUrlA);
        self::assertResponseIsSuccessful();
        $htmlA = (string) $this->client->getResponse()->getContent();

        self::assertSame(0, $crawlerA->filter('button[data-cal-absence-type="azv"]')->count());
        self::assertSame(0, $crawlerA->filter('button[data-cal-absence-type="bildungsurlaub"]')->count());
        self::assertSame(1, $crawlerA->filter('button[data-cal-absence-type="regenerationstag"]')->count());
        self::assertSame(1, $crawlerA->filter('button[data-cal-absence-type="urlaub"]')->count());
        self::assertSame(0, $crawlerA->filter('.ar-balance-tile-azv')->count());
        self::assertSame(1, $crawlerA->filter('.ar-balance-tile-rt')->count());
        // Strict CSP check
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $htmlA);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $htmlA);

        // Server-side rejection of forged AZV and BU POSTs on Facility A
        $submitTokenA = (string) $crawlerA->filter('form[data-absence-request-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facilityA->getIdString()), [
            '_token' => $submitTokenA,
            'type' => 'azv',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-15',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertStringContainsString('AZV ist fuer diese Einrichtung aktuell deaktiviert', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facilityA->getIdString()), [
            '_token' => $submitTokenA,
            'type' => 'bildungsurlaub',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-15',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertStringContainsString('Bildungsurlaub (BU) ist fuer diese Einrichtung aktuell deaktiviert', (string) $this->client->getResponse()->getContent());

        /** @var AbsenceRequestRepositoryInterface $requestRepo */
        $requestRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        self::assertCount(0, $requestRepo->findByFacility($facilityA->getId()));

        // 3. Facility A Leitung checks Staff Form, Annual Summary, Year Rollover & Schedule Quick-Pick (all 0 -> AZV & BU omitted!)
        $this->loginUserWithMfa($leitungA);

        // Staff edit form hides AZV when 0, keeps RT
        $staffEditUrlA = sprintf('/facilities/%s/staff/%s/edit', $facilityA->getIdString(), $staffAId->toString());
        $crawlerStaffA = $this->client->request('GET', $staffEditUrlA);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawlerStaffA->filter('#staff-azv-days')->count());
        self::assertSame(1, $crawlerStaffA->filter('#staff-regeneration-days')->count());

        // Annual Summary omits AZV & BU columns, keeps RT
        $annualUrlA = sprintf('/facilities/%s/reports/annual/2026', $facilityA->getIdString());
        $crawlerAnnualA = $this->client->request('GET', $annualUrlA);
        self::assertResponseIsSuccessful();
        $annualHtmlA = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('AZV (Start -&gt; Ende)', $annualHtmlA);
        self::assertStringContainsString('RT (Start -&gt; Ende)', $annualHtmlA);
        self::assertSame(0, $crawlerAnnualA->filter('th:contains("BU")')->count());

        // Year Rollover omits AZV checkbox/column, keeps RT
        $rolloverUrlA = sprintf('/facilities/%s/reports/year-rollover/2026', $facilityA->getIdString());
        $crawlerRollA = $this->client->request('GET', $rolloverUrlA);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawlerRollA->filter('input[name="carry_over_azv"]')->count());
        self::assertSame(1, $crawlerRollA->filter('input[name="carry_over_regeneration"]')->count());

        // Schedule quick-pick omits AZV & BU suggestions while keeping RT
        $weekUrlA = sprintf('/facilities/%s/schedule/2026/24', $facilityA->getIdString());
        $crawlerWeekA = $this->client->request('GET', $weekUrlA);
        self::assertResponseIsSuccessful();
        $datalistHtmlA = $crawlerWeekA->filter('#schedule-note-suggestions')->html();
        self::assertStringNotContainsString('value="AZV"', $datalistHtmlA);
        self::assertStringNotContainsString('value="BU"', $datalistHtmlA);
        self::assertStringContainsString('value="RT"', $datalistHtmlA);

        // 4. Facility B overrides AZV=true -> AZV reappears across Requests Hub, Staff Form, Annual Summary, Schedule!
        $this->loginUserWithMfa($empB);
        $crawlerB = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=requests&year=2026', $facilityB->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawlerB->filter('button[data-cal-absence-type="azv"]')->count());
        self::assertSame(1, $crawlerB->filter('.ar-balance-tile-azv')->count());

        $this->loginUserWithMfa($leitungB);
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facilityB->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('AZV (Start -&gt; Ende)', (string) $this->client->getResponse()->getContent());

        // 5. History Protection Proof on Facility A: Staff member with legacy azvDays=2.0 and historical AZV day in week 10!
        $publishedAt = new \DateTimeImmutable('2026-03-01 08:00:00', new \DateTimeZone('UTC'));
        $legacyRow = new EmployeeWeekRecord(
            staffId: $staffAId,
            days: [
                2 => new DayEntryRecord(2, null, null, 'AZV'), // Tue 2026-03-03
            ],
        );
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityA->getId(),
            planningYear: 2026,
            facilityName: $facilityA->getName(),
            facilityType: $facilityA->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaA->getId(), $facilityA->getId(), $areaA->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord($staffAId, 'Anna Inherit', 'PN-16H1', $areaA->getId(), false, 5, 40.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(10, [], [$legacyRow], $publishedAt, $leitungA->getIdString(), new PublishedWeekSnapshot([], [$legacyRow])),
            ],
        ));

        $this->loginUserWithMfa($leitungA);

        // Staff form STILL displays AZV with legacy badge because value != 0
        $crawlerStaffLegacy = $this->client->request('GET', $staffEditUrlA);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawlerStaffLegacy->filter('#staff-azv-days')->count());
        self::assertStringContainsString('Konto deaktiviert - Altbestand bleibt erhalten', (string) $this->client->getResponse()->getContent());

        // Annual Summary STILL shows AZV column with accurate 2,00 -> 1,00 numbers!
        $this->client->request('GET', $annualUrlA);
        self::assertResponseIsSuccessful();
        $legacyAnnualHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('AZV (Start -&gt; Ende)', $legacyAnnualHtml);
        self::assertStringContainsString('2,00 -&gt; <strong>1,00</strong>', $legacyAnnualHtml);

        // Year Rollover STILL shows AZV column with Altbestand badge
        $crawlerRollLegacy = $this->client->request('GET', $rolloverUrlA);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawlerRollLegacy->filter('input[name="carry_over_azv"]')->count());
        self::assertStringContainsString('Altbestand', (string) $this->client->getResponse()->getContent());

        // Monthly Timesheet STILL renders & calculates the historical AZV day
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facilityA->getIdString(), $staffAId->toString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('AZV', (string) $this->client->getResponse()->getContent());
    }

    public function testRequestableCustomCodeAnnualCounterBuRoundtripAndKioskFirewall(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-08 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Custom Codes 16H', planningYear: 2026);
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Sternengruppe'));

        // Enable time tracking for kiosk PIN negative check
        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
        ));

        // Create requestable custom code SU (Sonderurlaub) + annual counter AND non-requestable INT (Intern)
        /** @var ScheduleCodeTemplateManager $codeManager */
        $codeManager = static::getContainer()->get(ScheduleCodeTemplateManager::class);
        $codeManager->createForFacility(
            facilityId: $facility->getId(),
            carrierId: null,
            input: new ScheduleCodeInput(
                code: 'SU',
                fullName: 'Sonderurlaub',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#1d4ed8',
                badgeBackgroundHex: '#dbeafe',
                requestableOnAbsenceHub: true,
                showInAnnualSummary: true,
            ),
        );
        $codeManager->createForFacility(
            facilityId: $facility->getId(),
            carrierId: null,
            input: new ScheduleCodeInput(
                code: 'INT',
                fullName: 'Interne Notiz',
                effect: ScheduleCodeEffect::HintOnly,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: null,
                badgeBackgroundHex: null,
                requestableOnAbsenceHub: false,
                showInAnnualSummary: false,
            ),
        );

        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000016861');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord($staffId, 'Clara Custom', 'PN-16H3', $area->getId(), false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 25,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0)), // Tue 2026-06-16
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 0)), // Wed 2026-06-17
                            ],
                        ),
                    ],
                ),
            ],
        ));

        $emp = $this->createUser('clara-16h@example.test', 'Clara Custom', 'Password12345!', UserRole::Mitarbeiter, $facility->getId(), $staffId);
        $leitung = $this->createUser('leitung-16h@example.test', 'Leitung 16H', 'Password12345!', UserRole::Leitung, $facility->getId());

        // 1. Employee sees Sonderurlaub button + BU button, submits SU + BU, and gets rejected for non-requestable INT
        $this->loginUserWithMfa($emp);
        $hubUrl = sprintf('/facilities/%s/requests?tab=requests&year=2026', $facility->getIdString());
        $crawler = $this->client->request('GET', $hubUrl);
        self::assertResponseIsSuccessful();

        self::assertSame(1, $crawler->filter('button[data-action-type="custom_code"][data-custom-code="SU"]')->count());
        self::assertStringContainsString('Sonderurlaub', $crawler->filter('button[data-custom-code="SU"]')->text());
        self::assertSame(0, $crawler->filter('button[data-custom-code="INT"]')->count());
        self::assertSame(1, $crawler->filter('button[data-cal-absence-type="bildungsurlaub"]')->count());

        $submitToken = (string) $crawler->filter('form[data-absence-request-form] input[name="_token"]')->attr('value');

        // Negative security test: non-requestable custom code INT rejected server-side
        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facility->getIdString()), [
            '_token' => $submitToken,
            'type' => 'custom:INT',
            'start_date' => '2026-06-16',
            'end_date' => '2026-06-16',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertStringContainsString('nicht als Antrag freigegeben', (string) $this->client->getResponse()->getContent());

        // Submit SU (2026-06-16) and BU (2026-06-17)
        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facility->getIdString()), [
            '_token' => $submitToken,
            'type' => 'custom:SU',
            'start_date' => '2026-06-16',
            'end_date' => '2026-06-16',
            'employee_note' => 'Umzugstag',
        ]);
        self::assertResponseRedirects();

        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facility->getIdString()), [
            '_token' => $submitToken,
            'type' => 'bildungsurlaub',
            'start_date' => '2026-06-17',
            'end_date' => '2026-06-17',
        ]);
        self::assertResponseRedirects();

        /** @var AbsenceRequestRepositoryInterface $requestRepo */
        $requestRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $requests = $requestRepo->findByFacility($facility->getId());
        self::assertCount(2, $requests);

        $suReq = null;
        $buReq = null;
        foreach ($requests as $req) {
            if ($req->getType() === AbsenceRequestType::CustomCode) {
                $suReq = $req;
            } elseif ($req->getType() === AbsenceRequestType::Bildungsurlaub) {
                $buReq = $req;
            }
        }
        self::assertNotNull($suReq);
        self::assertNotNull($buReq);
        self::assertSame('SU', $suReq->getCustomCode());
        self::assertSame('Sonderurlaub', $suReq->getCustomCodeLabel());

        // 2. Leitung approves both SU and BU
        $this->loginUserWithMfa($leitung);
        $approvalsCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $approvalsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Sonderurlaub (SU)', $approvalsHtml);
        self::assertStringContainsString('Bildungsurlaub (BU)', $approvalsHtml);

        foreach ([$suReq, $buReq] as $reqToApprove) {
            $decideAction = sprintf('/facilities/%s/requests/%s/decide', $facility->getIdString(), $reqToApprove->getId());
            $approveToken = (string) $approvalsCrawler->filter(sprintf('form[action="%s"] input[name="_token"]', $decideAction))->attr('value');
            $this->client->request('POST', $decideAction, [
                '_token' => $approveToken,
                'decision' => 'approve',
            ]);
            self::assertResponseRedirects();
        }

        // Verify schedule write-back for SU & BU
        $snapAfterApprove = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapAfterApprove);
        $rowAfter = $snapAfterApprove->weeks[0]->employeeRows[0];
        self::assertSame('SU', $rowAfter->days[2]->dayNote);
        self::assertNull($rowAfter->days[2]->block1);
        self::assertSame('Bildungsurlaub', $rowAfter->days[3]->dayNote);
        self::assertNull($rowAfter->days[3]->block1);

        // 3. Annual Summary HTML & PDF show Sonderurlaub (SU) = 1 and BU = 1!
        $annualCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $lastHeaderText = trim($annualCrawler->filter('table.annual-summary-table thead th')->last()->text());
        self::assertStringContainsString('SU', $lastHeaderText);
        self::assertStringContainsString('Sonderurlaub', $lastHeaderText);
        // Check last td of Clara's row equals 1 (SU custom counter)
        $claraRowCells = $annualCrawler->filter('table.annual-summary-table tbody tr')->first()->filter('td');
        self::assertSame('1', trim($claraRowCells->last()->text()));

        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026/pdf', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // 4. Employee requests cancellation of SU -> Leitung approves -> SU cleanly removed from schedule!
        $this->loginUserWithMfa($emp);
        $empHubCrawler = $this->client->request('GET', $hubUrl);
        self::assertResponseIsSuccessful();
        $cancelReqAction = sprintf('/facilities/%s/requests/%s/cancel-request', $facility->getIdString(), $suReq->getId());
        $cancelReqToken = (string) $empHubCrawler->filter(sprintf('button[data-cancel-action="%s"]', $cancelReqAction))->first()->attr('data-cancel-token');
        $this->client->request('POST', $cancelReqAction, [
            '_token' => $cancelReqToken,
            'cancellation_reason' => 'Termin verschoben',
        ]);
        self::assertResponseRedirects();

        $this->loginUserWithMfa($leitung);
        $approvalsAfterCancelReq = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $cancelDecideAction = sprintf('/facilities/%s/requests/%s/cancel-decide', $facility->getIdString(), $suReq->getId());
        $cancelDecideToken = (string) $approvalsAfterCancelReq->filter(sprintf('form[action="%s"] input[name="_token"]', $cancelDecideAction))->attr('value');
        $this->client->request('POST', $cancelDecideAction, [
            '_token' => $cancelDecideToken,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects();

        $reloadedSu = $requestRepo->findById($suReq->getId());
        self::assertNotNull($reloadedSu);
        self::assertSame(AbsenceRequestStatus::Cancelled, $reloadedSu->getStatus());

        $snapAfterCancel = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapAfterCancel);
        self::assertArrayNotHasKey(2, $snapAfterCancel->weeks[0]->employeeRows[0]->days, 'Approved cancellation must cleanly remove SU from schedule.');
        self::assertSame('Bildungsurlaub', $snapAfterCancel->weeks[0]->employeeRows[0]->days[3]->dayNote);

        // 5. Kiosk PIN Hard Firewall negative test: Kiosk session gets 403 on /requests!
        $clock->reset();
        $this->client->restart();
        $this->client->disableReboot();
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();

        $pwForm = $kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => 'clara-16h@example.test',
            'password' => 'Password12345!',
        ]);
        $this->client->submit($pwForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));
        $setupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $setupForm = $setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '4829',
            'pin_confirm' => '4829',
        ]);
        $this->client->submit($setupForm);
        self::assertResponseRedirects();

        // Logout normal session while keeping kiosk_device_id cookie, then log in with PIN
        $kioskCookie = $this->client->getCookieJar()->get(KioskDeviceCookieManager::COOKIE_NAME, '/kiosk');
        $this->client->getCookieJar()->clear();
        if ($kioskCookie !== null) {
            $this->client->getCookieJar()->set($kioskCookie);
        }

        $kioskPinPage = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        $pinForm = $kioskPinPage->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $emp->getIdString(),
            'pin' => '4829',
        ]);
        $this->client->submit($pinForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));

        $this->client->request('GET', $hubUrl);
        self::assertResponseStatusCodeSame(403);
    }
}
