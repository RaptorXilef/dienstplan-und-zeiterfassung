<?php

declare(strict_types=1);

namespace App\Tests\Functional\AbsenceRequests;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Notifications\NotificationType;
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
use App\Facility\Application\ManageScheduleCodes\ScheduleCodeInput;
use App\Facility\Application\ManageScheduleCodes\ScheduleCodeTemplateManager;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;

final class RequestsUxDuplicateLockAndSickOverrideWorkflowTest extends DatabaseWebTestCase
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

    public function testUxRefinementsDirectPendingWithdrawDuplicateLockAndSickOverrideWithCreditBack(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-11-02 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Phase 16I', planningYear: 2026);
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Regenbogengruppe'));

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            maxKarenzDaysPerYearOverride: 2,
            updateMaxKarenzDaysPerYearOverride: true,
        ));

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

        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000016951');
        $publishedAt = new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC'));

        $row46 = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
            ],
        );
        $row52 = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)), // Wed 2026-12-23
            ],
        );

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
                new StaffMemberRecord($staffId, 'Lena Phase16I', 'PN-16I1', $area->getId(), false, 5, 40.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(46, [], [$row46], $publishedAt, '01950000-0000-7000-8000-000000016999', new PublishedWeekSnapshot([], [$row46])),
                new WeekScheduleRecord(52, [], [$row52], $publishedAt, '01950000-0000-7000-8000-000000016999', new PublishedWeekSnapshot([], [$row52])),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-16i@example.test',
            displayName: 'Leitung 16I',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $emp = $this->createUser(
            email: 'lena-16i@example.test',
            displayName: 'Lena Phase16I',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $hubUrl = sprintf('/facilities/%s/requests', $facility->getIdString());
        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);

        // ------------------------------------------------------------------
        // 1) Heading "Mein Kontingent & Zeitkonto" + clean "Krank (Karenz)" button + strict CSP
        // ------------------------------------------------------------------
        $this->loginUserWithMfa($emp);
        $crawler = $this->client->request('GET', $hubUrl.'?year=2026');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();

        self::assertSame('Mein Kontingent & Zeitkonto', trim($crawler->filter('#ar-own-balances-title')->text()));
        self::assertStringNotContainsString('Ihre aktuellen Konten', $html);

        $karenzBtn = $crawler->filter('button[data-cal-sick-type="sick_karenz"]');
        self::assertSame(1, $karenzBtn->count());
        self::assertSame('Krank (Karenz)', trim($karenzBtn->text()));
        self::assertSame(0, $karenzBtn->filter('.badge')->count());
        self::assertSame(1, $crawler->filter('button[data-cap-withdraw-action-btn]')->count());
        self::assertSame(1, $crawler->filter('form[data-cal-dialog-panel="withdraw"]')->count());
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);

        // ------------------------------------------------------------------
        // 2) Direct Calendar-Click Withdrawal for Pending Request on Dec 23
        // ------------------------------------------------------------------
        $submitToken = (string) $crawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/submit', [
            '_token' => $submitToken,
            'type' => 'urlaub',
            'start_date' => '2026-12-23',
            'end_date' => '2026-12-23',
            'employee_note' => 'Versehentlich beantragt',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');

        $crawlerPending = $this->client->request('GET', $hubUrl.'?year=2026');
        $dec23Cell = $crawlerPending->filter('button[data-capacity-date="2026-12-23"]');
        self::assertSame(1, $dec23Cell->count());
        $pendingReqId = (string) $dec23Cell->attr('data-pending-request-id');
        $withdrawUrl = (string) $dec23Cell->attr('data-pending-withdraw-url');
        $withdrawCsrf = (string) $dec23Cell->attr('data-pending-withdraw-csrf');
        self::assertNotSame('', $pendingReqId);
        self::assertSame('Urlaub', $dec23Cell->attr('data-pending-request-label'));
        self::assertSame('23.12.2026', $dec23Cell->attr('data-pending-request-range'));
        self::assertSame('1', $dec23Cell->attr('data-has-occupied-absence'));
        self::assertNotSame('', $withdrawUrl);
        self::assertNotSame('', $withdrawCsrf);

        // ------------------------------------------------------------------
        // 3) Strict Server-Side Duplicate Blocking while Dec 23 is Pending
        // ------------------------------------------------------------------
        $submitToken2 = (string) $crawlerPending->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        foreach (['urlaub', 'azv', 'overtime_reduction_day', 'custom:SU'] as $blockedType) {
            $this->client->request('POST', $hubUrl.'/submit', [
                '_token' => $submitToken2,
                'type' => $blockedType,
                'start_date' => '2026-12-23',
                'end_date' => '2026-12-23',
            ]);
            self::assertResponseRedirects($hubUrl.'?tab=requests');
            $flashPage = $this->client->followRedirect();
            self::assertStringContainsString('besteht bereits ein offener Antrag', $flashPage->text());
        }

        // Exactly 1 request exists (no duplicates saved!)
        self::assertCount(1, $absRepo->findByFacilityAndStaff($facility->getId(), $staffId));

        // Withdraw directly via calendar withdraw URL -> Dec 23 immediately free!
        $this->client->request('POST', $withdrawUrl, [
            '_token' => $withdrawCsrf,
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');

        $this->entityManager->clear();
        $withdrawnEntity = $absRepo->findById($pendingReqId);
        self::assertNotNull($withdrawnEntity);
        self::assertSame(AbsenceRequestStatus::Cancelled, $withdrawnEntity->getStatus());

        $crawlerAfterWithdraw = $this->client->request('GET', $hubUrl.'?year=2026');
        $dec23Freed = $crawlerAfterWithdraw->filter('button[data-capacity-date="2026-12-23"]');
        self::assertNull($dec23Freed->attr('data-pending-request-id'));
        self::assertNull($dec23Freed->attr('data-has-occupied-absence'));

        // ------------------------------------------------------------------
        // 4) Full-Overlap Sick Override over Pending Request on Dec 23 (KO)
        // ------------------------------------------------------------------
        $submitToken3 = (string) $crawlerAfterWithdraw->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/submit', [
            '_token' => $submitToken3,
            'type' => 'urlaub',
            'start_date' => '2026-12-23',
            'end_date' => '2026-12-23',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');

        $crawlerBeforeKo = $this->client->request('GET', $hubUrl.'?year=2026');
        $sickToken = (string) $crawlerBeforeKo->filter('form[action$="/requests/sick/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/sick/submit', [
            '_token' => $sickToken,
            'sick_type' => 'sick_karenz',
            'start_date' => '2026-12-23',
            'end_date' => '2026-12-23',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');
        $afterKoPage = $this->client->followRedirect();
        self::assertStringContainsString('Offener Antrag (Urlaub am 23.12.2026) wurde automatisch storniert.', $afterKoPage->text());

        // Schedule has Karenztag on Dec 23 & Leitung approval queue has 0 pending requests!
        $snapAfterDec23Ko = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapAfterDec23Ko);
        self::assertSame('Karenztag', $snapAfterDec23Ko->weeks[1]->employeeRows[0]->days[3]->dayNote ?? null);

        // Non-sick request over active sick day (Dec 23) is ALSO blocked server-side!
        $submitToken4 = (string) $afterKoPage->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/submit', [
            '_token' => $submitToken4,
            'type' => 'azv',
            'start_date' => '2026-12-23',
            'end_date' => '2026-12-23',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');
        $blockedSickPage = $this->client->followRedirect();
        self::assertStringContainsString('Krankmeldung', $blockedSickPage->text());

        $this->loginUserWithMfa($leitung);
        $approvalsAfterKo = $this->client->request('GET', $hubUrl.'?tab=approvals');
        self::assertStringContainsString('Aktuell liegen keine offenen Abwesenheitsantraege vor.', $approvalsAfterKo->text());

        // ------------------------------------------------------------------
        // 5) Partial-Overlap Sick Override (KA & KO) over Approved 5-Day Vacation + Balance Credit-Back!
        // ------------------------------------------------------------------
        $this->loginUserWithMfa($emp);
        $crawlerVac = $this->client->request('GET', $hubUrl.'?year=2026');
        $vacToken = (string) $crawlerVac->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');

        // Submit 5-day Urlaub (Mon 2026-11-09 .. Fri 2026-11-13)
        $this->client->request('POST', $hubUrl.'/submit', [
            '_token' => $vacToken,
            'type' => 'urlaub',
            'start_date' => '2026-11-09',
            'end_date' => '2026-11-13',
            'employee_note' => 'Wochenurlaub November',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');

        $allRequests = $absRepo->findByFacilityAndStaff($facility->getId(), $staffId);
        $pendingNovVac = null;
        foreach ($allRequests as $r) {
            if ($r->getStatus() === AbsenceRequestStatus::Pending && $r->getStartDateIso() === '2026-11-09') {
                $pendingNovVac = $r;
                break;
            }
        }
        self::assertNotNull($pendingNovVac);
        $novVacId = $pendingNovVac->getId();

        // Leitung approves 5-day Urlaub -> remaining leave drops from 30,00 to 25,00
        $this->loginUserWithMfa($leitung);
        $appCrawler = $this->client->request('GET', $hubUrl.'?tab=approvals');
        $approveToken = (string) $appCrawler->filter(sprintf('form[action$="/requests/%s/decide"] input[name="_token"]', $novVacId))->attr('value');
        $this->client->request('POST', sprintf('%s/%s/decide', $hubUrl, $novVacId), [
            '_token' => $approveToken,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=approvals');

        // Employee verifies 25,00 remaining vacation + duplicate lock on approved Wed 2026-11-11
        $this->loginUserWithMfa($emp);
        $crawlerApproved = $this->client->request('GET', $hubUrl.'?year=2026');
        self::assertSame('25,00', trim($crawlerApproved->filter('.ar-balance-tile-leave .ar-balance-value')->text()));
        self::assertSame('1', $crawlerApproved->filter('button[data-capacity-date="2026-11-11"]')->attr('data-has-occupied-absence'));

        $dupApprovedToken = (string) $crawlerApproved->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/submit', [
            '_token' => $dupApprovedToken,
            'type' => 'overtime_reduction_hourly',
            'start_date' => '2026-11-11',
            'end_date' => '2026-11-11',
            'start_time' => '12:00',
            'end_time' => '14:00',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');
        $dupApprovedFlash = $this->client->followRedirect();
        self::assertStringContainsString('besteht bereits eine genehmigte Abwesenheit', $dupApprovedFlash->text());

        // Employee submits 1-day KA on Wed 2026-11-11 -> automatically overrides Wed, splits Mon-Tue & Thu-Fri, credits +1 day!
        $sickTokenKa = (string) $dupApprovedFlash->filter('form[action$="/requests/sick/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/sick/submit', [
            '_token' => $sickTokenKa,
            'sick_type' => 'sick_certificate',
            'start_date' => '2026-11-11',
            'end_date' => '2026-11-11',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');
        $afterKaPage = $this->client->followRedirect();
        $afterKaText = $afterKaPage->text();
        self::assertStringContainsString('11.11.2026 wurde wieder gutgeschrieben', $afterKaText);

        // Remaining vacation balance immediately increased from 25,00 -> 26,00!
        self::assertSame('26,00', trim($afterKaPage->filter('.ar-balance-tile-leave .ar-balance-value')->text()));

        // Verify schedule (both draft & publishedSnapshot!) has U on Mon/Tue/Thu/Fri and KA on Wed!
        $snapAfterKa = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapAfterKa);
        $kw46Draft = $snapAfterKa->weeks[0]->employeeRows[0]->days;
        $kw46Pub = $snapAfterKa->weeks[0]->publishedSnapshot?->employeeRows[0]->days ?? [];
        self::assertSame('Urlaub', $kw46Draft[1]->dayNote);
        self::assertSame('Urlaub', $kw46Draft[2]->dayNote);
        self::assertSame('Krank mit Attest', $kw46Draft[3]->dayNote);
        self::assertSame('Urlaub', $kw46Draft[4]->dayNote);
        self::assertSame('Urlaub', $kw46Draft[5]->dayNote);
        self::assertSame('Krank mit Attest', $kw46Pub[3]->dayNote);

        // Verify original Mon-Fri request is Cancelled with encrypted reason, replaced by 2 Approved segments!
        $this->entityManager->clear();
        $origNovVac = $absRepo->findById($novVacId);
        self::assertNotNull($origNovVac);
        self::assertSame(AbsenceRequestStatus::Cancelled, $origNovVac->getStatus());
        $rawCancelDecisionReason = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT cancellation_decision_reason FROM absence_requests WHERE id = ?',
            [$novVacId],
        );
        self::assertStringStartsWith('v2:', $rawCancelDecisionReason);

        $activeKw46 = $absRepo->findActiveOverlappingForStaff(
            $facility->getId(),
            $staffId,
            new \DateTimeImmutable('2026-11-09'),
            new \DateTimeImmutable('2026-11-13'),
        );
        self::assertCount(2, $activeKw46);
        self::assertSame('2026-11-09', $activeKw46[0]->getStartDateIso());
        self::assertSame('2026-11-10', $activeKw46[0]->getEndDateIso());
        self::assertSame(AbsenceRequestStatus::Approved, $activeKw46[0]->getStatus());
        self::assertSame('2026-11-12', $activeKw46[1]->getStartDateIso());
        self::assertSame('2026-11-13', $activeKw46[1]->getEndDateIso());
        self::assertSame(AbsenceRequestStatus::Approved, $activeKw46[1]->getStatus());

        // Verify Leitung received SickReportSubmitted notification mentioning automatic adjustment & credit-back!
        /** @var NotificationRepositoryInterface $notifRepo */
        $notifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        $leitungNotifs = $notifRepo->findForUser($leitung->getId(), false, 20);
        $kaNotif = null;
        foreach ($leitungNotifs as $notif) {
            if ($notif->getType() === NotificationType::SickReportSubmitted && str_contains($notif->getBody(), '11.11.2026')) {
                $kaNotif = $notif;
                break;
            }
        }
        self::assertInstanceOf(NotificationEntity::class, $kaNotif);
        self::assertStringContainsString('gutgeschrieben', $kaNotif->getBody());

        // Verify Monthly Timesheet (as Employee) shows 4 Urlaub days + 1 Krank mit Attest day, and Annual Summary (as Leitung) shows 26,00 remaining vacation!
        $timesheetCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/11', $facility->getIdString(), $staffId->toString()));
        self::assertResponseIsSuccessful();
        $timesheetHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Krank mit Attest', $timesheetHtml);
        self::assertSame(4, $timesheetCrawler->filter('tr.timesheet-row-leave')->count());
        self::assertSame(1, $timesheetCrawler->filter('tr.timesheet-row-sick')->count());

        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('26,00', (string) $this->client->getResponse()->getContent());

        // ------------------------------------------------------------------
        // 6) Also test KO overriding Thu 2026-11-12 (2nd Karenztag -> quota hits 2/2 -> button disabled!)
        // ------------------------------------------------------------------
        $this->loginUserWithMfa($emp);
        $crawlerBeforeThuKo = $this->client->request('GET', $hubUrl.'?year=2026');
        $sickTokenThuKo = (string) $crawlerBeforeThuKo->filter('form[action$="/requests/sick/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/sick/submit', [
            '_token' => $sickTokenThuKo,
            'sick_type' => 'sick_karenz',
            'start_date' => '2026-11-12',
            'end_date' => '2026-11-12',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');
        $afterThuKoPage = $this->client->followRedirect();
        self::assertSame('27,00', trim($afterThuKoPage->filter('.ar-balance-tile-leave .ar-balance-value')->text()));
        // Now 2/2 Karenztage used -> "Krank (Karenz)" button cleanly disabled with hint & no embedded badge!
        $disabledKarenzBtn = $afterThuKoPage->filter('button[data-cal-sick-type="sick_karenz"]');
        self::assertSame('Krank (Karenz)', trim($disabledKarenzBtn->text()));
        self::assertNotNull($disabledKarenzBtn->attr('disabled'));
    }
}
