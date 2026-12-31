<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\IdleTimeoutClockInterface;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;

final class Milestone10C3TimeTrackingWorkflowTest extends DatabaseWebTestCase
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

    public function testEarlyCheckInReasonPersistsShowsInOverviewAndTriggersManagementAlert(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 07:30:00', $utc));

        [$facility, $staffId, $leitung, $employee] = $this->seedFacility(
            plannedBlock: new ShiftBlockRecord(8, 0, 14, 0),
            weeklyHours: 30.0,
            spontaneousOvertimeAlertThresholdMinutes: 50,
            breakGracePeriodMinutes: 0,
        );

        // Day 1: Employee arrives 30 min early (07:30 vs 08:00), picks physical start with preset + note
        $this->loginUserWithMfa($employee);
        $crawler1 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-early-checkin-reason-box]');
        self::assertSelectorExists('#tt-checkin-choice-dialog [data-early-reason-note-wrap][hidden]');
        self::assertSelectorNotExists('#tt-checkin-choice-dialog [data-early-reason-note][required]');
        self::assertSelectorTextContains('#tt-checkin-choice-dialog', 'Fruehdienst / Kind uebernommen');
        self::assertSelectorTextContains('#tt-checkin-choice-dialog', 'Elterngespraech vor Dienstbeginn');
        $token1 = $crawler1->filter('#tt-checkin-choice-dialog input[name="_token"]')->attr('value');

        // Reject early check-in with "Sonstiges" and empty/too-short explanation
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $token1,
            'action' => 'check_in',
            'billing_start_choice' => 'physical',
            'early_start_reason_preset' => 'Sonstiges',
            'early_start_reason' => 'ab',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $token1,
            'action' => 'check_in',
            'billing_start_choice' => 'physical',
            'early_start_reason_preset' => 'Spontane Vertretung',
            'early_start_reason' => 'Fruehdienst Krippe uebernommen',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Checkout on time at 14:00 (no checkout reason -> early start reason must remain intact!)
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 14:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $token1,
            'action' => 'check_out',
            'billing_combination' => 'physical:physical',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Day 2: Employee arrives 25 min early (07:35 vs 08:00) with preset -> cumulative 55 min >= 50 min threshold!
        $testClock->setNow(new \DateTimeImmutable('2026-06-16 07:35:00', $utc));
        $this->loginUserWithMfa($employee);
        $crawler2 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $token2 = $crawler2->filter('#tt-checkin-choice-dialog input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $token2,
            'action' => 'check_in',
            'billing_start_choice' => 'physical',
            'early_start_reason_preset' => 'Vorbereitung / Dienstuebergabe',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $day1 = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        $day2 = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-16', $utc));

        self::assertNotNull($day1);
        self::assertSame(30, $day1->getEarlyStartMinutes());
        self::assertSame('Spontane Vertretung: Fruehdienst Krippe uebernommen', $day1->getEarlyStartReason());

        self::assertNotNull($day2);
        self::assertSame(25, $day2->getEarlyStartMinutes());
        self::assertSame('Vorbereitung / Dienstuebergabe', $day2->getEarlyStartReason());

        // Leitung overview displays both early-start reasons AND fires spontaneous overtime alert symmetrically!
        $this->loginUserWithMfa($leitung);
        $overviewCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06&status=all');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-management-alerts]');

        $overviewHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Spontane Vertretung: Fruehdienst Krippe uebernommen', $overviewHtml);
        self::assertStringContainsString('Vorbereitung / Dienstuebergabe', $overviewHtml);
        self::assertStringContainsString('Frueher Beginn: +30 min', $overviewHtml);

        $alertsText = $overviewCrawler->filter('[data-management-alerts]')->text();
        self::assertStringContainsString('55 Minuten spontane Mehrzeit', $alertsText);
    }

    public function testSmartDeficitHintAndRevisionSafeSameDayAdjustmentWithinPhysicalBounds(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 07:15:00', $utc));

        [$facility, $staffId, $leitung, $employee] = $this->seedFacility(
            plannedBlock: new ShiftBlockRecord(7, 30, 16, 0),
            weeklyHours: 40.0,
            spontaneousOvertimeAlertThresholdMinutes: 120,
            breakGracePeriodMinutes: 0,
        );

        // 1. Arrive early at 07:15, pick planned start 07:30 out of goodwill
        $this->loginUserWithMfa($employee);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $punchToken = $crawler->filter('#tt-checkin-choice-dialog input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'check_in',
            'billing_start_choice' => 'planned',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // 2. Take a 45-minute break (12:00 - 12:45) instead of 30 min
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 12:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'start_break',
        ]);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 12:45:00', $utc));
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'end_break',
        ]);

        // 3. At 16:00 (deficit = -15m): both punch screen AND checkout dialog display the calm early-arrival deficit hint!
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 16:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $coCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();

        self::assertSelectorExists('[data-early-arrival-deficit-hint]');
        self::assertSelectorNotExists('[data-early-arrival-deficit-hint][hidden]');
        self::assertSelectorTextContains(
            '[data-early-arrival-deficit-hint]',
            'Ihr physischer Check-in war bereits um 07:15 Uhr (Abrechnungsbeginn aktuell 07:30 Uhr)',
        );
        self::assertSelectorExists('#tt-checkout-choice-dialog [data-checkout-deficit-hint]');
        self::assertSelectorExists('#tt-checkout-choice-dialog [data-checkout-reason-note-wrap][hidden]');
        self::assertSelectorNotExists('#tt-checkout-choice-dialog [data-checkout-reason][required]');
        self::assertSelectorTextContains('#tt-checkout-choice-dialog', 'Kind akut betreut / Uebergabe');
        self::assertSelectorTextContains('#tt-checkout-choice-dialog', 'Elterngespraech ging laenger');
        self::assertSelectorTextContains('#tt-checkout-choice-dialog', 'Eltern spaet abgeholt / Aufsichtspflicht');
        self::assertSelectorTextContains('#tt-checkout-choice-dialog', 'Team- / Dienstbesprechung');
        self::assertSelectorExists('#tt-same-day-adjust-dialog');
        self::assertSelectorExists('#tt-same-day-adjust-dialog [data-adjust-reason-note-wrap][hidden]');
        self::assertSelectorNotExists('#tt-same-day-adjust-dialog [data-adjust-reason-note][required]');
        self::assertSelectorTextContains('#tt-same-day-adjust-dialog', 'Kind akut betreut / Uebergabe');
        self::assertSelectorTextContains('#tt-same-day-adjust-dialog', 'Elterngespraech ging laenger');

        // Check out at 16:00 keeping 07:30-16:00 initially
        $coToken = $coCrawler->filter('#tt-checkout-choice-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $coToken,
            'action' => 'check_out',
            'billing_combination' => 'planned:physical',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // 4. Reject attempt to set billing start BEFORE physical arrival (07:00 < 07:15)
        $afterCoCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $adjustToken = $afterCoCrawler->filter('#tt-same-day-adjust-dialog input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $adjustToken,
            'action' => 'adjust_same_day_billing',
            'new_billing_start' => '07:00',
            'new_billing_end' => '16:00',
            'adjustment_reason_preset' => 'Vorbereitung / Dienstuebergabe',
            'truthfulness_confirmed' => '1',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'physischen Check-in (07:15 Uhr)');

        // 5. Reject attempt without truthfulness confirmation checkbox
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $adjustToken,
            'action' => 'adjust_same_day_billing',
            'new_billing_start' => '07:15',
            'new_billing_end' => '16:00',
            'adjustment_reason_preset' => 'Vorbereitung / Dienstuebergabe',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'tatsaechlich gearbeitet');

        // 5b. Reject "Sonstiges" without custom explanation (< 3 chars)
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $adjustToken,
            'action' => 'adjust_same_day_billing',
            'new_billing_start' => '07:15',
            'new_billing_end' => '16:00',
            'adjustment_reason_preset' => 'Sonstiges',
            'adjustment_reason_note' => '',
            'truthfulness_confirmed' => '1',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich');

        // 6. Valid same-day adjustment within physical bounds [07:15, 16:00] with reason + confirmation
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $adjustToken,
            'action' => 'adjust_same_day_billing',
            'new_billing_start' => '07:15',
            'new_billing_end' => '16:00',
            'adjustment_reason_preset' => 'Vorbereitung / Dienstuebergabe',
            'adjustment_reason_note' => 'Fruehstueck vorbereitet',
            'truthfulness_confirmed' => '1',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'revisionssicher protokolliert');

        // Verify DB record: physical timestamps untouched, billed updated to 07:15-16:00 (net 480m), immutable revision written!
        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        /** @var TimeRecordRevisionRepositoryInterface $revisionRepo */
        $revisionRepo = static::getContainer()->get(TimeRecordRevisionRepositoryInterface::class);

        $record = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($record);
        self::assertSame('07:15', $record->getSegments()[0]->startAt->format('H:i'));
        self::assertSame('16:00', $record->getSegments()[0]->endAt?->format('H:i'));
        self::assertSame('07:15', $record->getPhysicalSegments()[0]->startAt->format('H:i'));
        self::assertSame('16:00', $record->getPhysicalSegments()[0]->endAt?->format('H:i'));
        self::assertSame(480, $record->getNetMinutes());
        self::assertFalse($record->wasRetroactivelyEdited());
        self::assertSame(TimeEntryConfirmationStatus::NotModified, $record->getConfirmationStatus());

        $revisions = $revisionRepo->findByTimeRecordIds([$record->getId()])[$record->getId()] ?? [];
        self::assertCount(1, $revisions);
        self::assertSame(TimeRecordRevisionEntity::TYPE_EMPLOYEE_SAME_DAY_ADJUSTMENT, $revisions[0]->getRevisionType());
        self::assertSame('Vorbereitung / Dienstuebergabe: Fruehstueck vorbereitet', $revisions[0]->getReason());
        self::assertSame(TimeRecordRevisionEntity::DECISION_CONFIRMED, $revisions[0]->getEmployeeDecision());

        // Leitung sees both the badge and the immutable self-adjustment revision in /time-tracking/overview!
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06&status=all');
        self::assertResponseIsSuccessful();
        $overviewHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Eigenanpassung (tagesgleich)', $overviewHtml);
        self::assertStringContainsString('Tagesgleiche Eigenanpassung innerhalb Anwesenheit', $overviewHtml);
        self::assertStringContainsString('Vorbereitung / Dienstuebergabe: Fruehstueck vorbereitet', $overviewHtml);

        // 7. Next day (2026-06-16): same-day adjustment cannot modify yesterday's record
        $testClock->setNow(new \DateTimeImmutable('2026-06-16 08:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $nextDayCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertSelectorNotExists('#tt-same-day-adjust-dialog');

        $nextDayToken = $nextDayCrawler->filter('form[action$="/punch"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $nextDayToken,
            'action' => 'adjust_same_day_billing',
            'new_billing_start' => '07:20',
            'adjustment_reason_preset' => 'Spontane Vertretung',
            'truthfulness_confirmed' => '1',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'heute noch kein physischer Check-in');
    }

    public function testKioskPunchOnlySessionSupportsSameDayAdjustmentWithoutFirewallDrift(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 07:15:00', $utc));

        [$facility, $staffId, , $employee] = $this->seedFacility(
            plannedBlock: new ShiftBlockRecord(7, 30, 16, 0),
            weeklyHours: 40.0,
            spontaneousOvertimeAlertThresholdMinutes: 120,
            breakGracePeriodMinutes: 0,
        );

        // Authenticate employee and mark session as Kiosk punch-only
        $this->loginUserWithMfa($employee);
        $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        self::assertResponseIsSuccessful();

        $session = $this->client->getRequest()->getSession();
        $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facility->getIdString());
        $session->save();

        // Reload kiosk punch screen and check in with planned start 07:30 (physical 07:15)
        $kioskCrawler = $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#tt-checkin-choice-dialog [data-early-reason-note-wrap][hidden]');
        self::assertSelectorNotExists('#tt-checkin-choice-dialog [data-early-reason-note][required]');
        self::assertSelectorTextContains('#tt-checkin-choice-dialog', 'Fruehdienst / Kind uebernommen');
        self::assertSelectorTextContains('#tt-checkin-choice-dialog', 'Elterngespraech vor Dienstbeginn');
        $kioskToken = $kioskCrawler->filter('#tt-checkin-choice-dialog input[name="_token"]')->attr('value');

        $this->client->request('POST', '/kiosk/'.$facility->getIdString().'/punch', [
            '_token' => $kioskToken,
            'action' => 'check_in',
            'billing_start_choice' => 'planned',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facility->getIdString().'/punch');

        // At 09:00, employee taps their card again (fresh Kiosk punch-only session timestamp) and adjusts billing start to 07:20
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 09:00:00', $utc));
        /** @var IdleTimeoutClockInterface $idleClock */
        $idleClock = static::getContainer()->get(IdleTimeoutClockInterface::class);
        $idleNow = $idleClock->nowTimestamp();
        $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $idleNow);
        $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, $idleNow + 60);
        $session->save();

        // Confirm Kiosk firewall still strictly blocks non-punch routes (403)
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseStatusCodeSame(403);

        $afterInCrawler = $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#tt-same-day-adjust-dialog');
        self::assertSelectorExists('#tt-same-day-adjust-dialog [data-adjust-reason-note-wrap][hidden]');
        self::assertSelectorNotExists('#tt-same-day-adjust-dialog [data-adjust-reason-note][required]');
        self::assertSelectorTextContains('#tt-same-day-adjust-dialog', 'Kind akut betreut / Uebergabe');
        self::assertSelectorTextContains('#tt-same-day-adjust-dialog', 'Elterngespraech ging laenger');

        $adjustToken = $afterInCrawler->filter('#tt-same-day-adjust-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', '/kiosk/'.$facility->getIdString().'/punch', [
            '_token' => $adjustToken,
            'action' => 'adjust_same_day_billing',
            'new_billing_start' => '07:20',
            'adjustment_reason_preset' => 'Elterngespraech ging laenger',
            'truthfulness_confirmed' => '1',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facility->getIdString().'/punch');

        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $record = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($record);
        self::assertSame('07:20', $record->getSegments()[0]->startAt->format('H:i'));
        self::assertSame('07:15', $record->getPhysicalSegments()[0]->startAt->format('H:i'));
    }

    public function testKioskCheckoutSpontaneousOvertimeWithoutBreakOffersAndSavesExpandedKitaPresets(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 08:00:00', $utc));

        [$facility, $staffId, , $employee] = $this->seedFacility(
            plannedBlock: new ShiftBlockRecord(8, 0, 14, 0),
            weeklyHours: 30.0,
            spontaneousOvertimeAlertThresholdMinutes: 120,
            breakGracePeriodMinutes: 0,
        );

        $this->loginUserWithMfa($employee);
        $inCrawler = $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        self::assertResponseIsSuccessful();
        $inToken = $inCrawler->filter('form[action$="/punch"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/kiosk/'.$facility->getIdString().'/punch', [
            '_token' => $inToken,
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facility->getIdString().'/punch');

        // At 14:25 without break -> crosses 6h statutory threshold -> spontaneous_overtime_without_break + expanded Kita presets!
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 14:25:00', $utc));
        $this->loginUserWithMfa($employee);
        $coCrawler = $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#tt-checkout-choice-dialog input[name="spontaneous_overtime_without_break"]');
        self::assertSelectorExists('#tt-checkout-choice-dialog [data-checkout-reason-note-wrap][hidden]');
        self::assertSelectorNotExists('#tt-checkout-choice-dialog [data-checkout-reason][required]');
        self::assertSelectorTextContains('#tt-checkout-choice-dialog', 'Kind akut betreut / Uebergabe');
        self::assertSelectorTextContains('#tt-checkout-choice-dialog', 'Elterngespraech ging laenger');

        $coToken = $coCrawler->filter('#tt-checkout-choice-dialog input[name="_token"]')->attr('value');

        // Reject "Sonstiges" without custom explanation on check-out
        $this->client->request('POST', '/kiosk/'.$facility->getIdString().'/punch', [
            '_token' => $coToken,
            'action' => 'check_out',
            'billing_combination' => 'planned:physical',
            'spontaneous_overtime_without_break' => '1',
            'spontaneous_overtime_reason_preset' => 'Sonstiges',
            'spontaneous_overtime_reason' => '',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facility->getIdString().'/punch');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich');

        // Standard preset without free text succeeds cleanly
        $this->client->request('POST', '/kiosk/'.$facility->getIdString().'/punch', [
            '_token' => $coToken,
            'action' => 'check_out',
            'billing_combination' => 'planned:physical',
            'spontaneous_overtime_without_break' => '1',
            'spontaneous_overtime_reason_preset' => 'Kind akut betreut / Uebergabe',
            'spontaneous_overtime_reason' => '',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facility->getIdString().'/punch');

        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $record = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($record);
        self::assertTrue($record->isSpontaneousOvertimeWithoutBreak());
        self::assertSame('Kind akut betreut / Uebergabe', $record->getSpontaneousOvertimeReason());
        self::assertSame(385, $record->getNetMinutes());
        self::assertSame(0, $record->getEffectiveBreakMinutes());

        // Same-day adjustment with "Sonstiges" + valid custom explanation succeeds cleanly
        $afterOutCrawler = $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        $adjustToken = $afterOutCrawler->filter('#tt-same-day-adjust-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', '/kiosk/'.$facility->getIdString().'/punch', [
            '_token' => $adjustToken,
            'action' => 'adjust_same_day_billing',
            'new_billing_start' => '08:00',
            'new_billing_end' => '14:20',
            'adjustment_reason_preset' => 'Sonstiges',
            'adjustment_reason_note' => 'Abholung nach Gewitter verzoegert',
            'truthfulness_confirmed' => '1',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facility->getIdString().'/punch');

        $this->entityManager->clear();
        /** @var TimeRecordRevisionRepositoryInterface $revisionRepo */
        $revisionRepo = static::getContainer()->get(TimeRecordRevisionRepositoryInterface::class);
        $updated = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($updated);
        self::assertSame('14:20', $updated->getSegments()[0]->endAt?->format('H:i'));
        $revisions = $revisionRepo->findByTimeRecordIds([$updated->getId()])[$updated->getId()] ?? [];
        self::assertCount(1, $revisions);
        self::assertSame('Abholung nach Gewitter verzoegert', $revisions[0]->getReason());
    }

    /**
     * @return array{
     *     FacilityEntity,
     *     StaffId,
     *     UserEntity,
     *     UserEntity
     * }
     */
    private function seedFacility(
        ShiftBlockRecord $plannedBlock,
        float $weeklyHours,
        int $spontaneousOvertimeAlertThresholdMinutes,
        int $breakGracePeriodMinutes,
    ): array {
        $facility = $this->createFacility(
            name: 'Kita Milestone 10C3',
            planningYear: 2026,
        );

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 4,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            punchDeviationPromptThresholdMinutes: 5,
            breakGracePeriodMinutes: $breakGracePeriodMinutes,
            alertWindowDays: 30,
            breakWarningAlertThresholdCount: 3,
            spontaneousOvertimeAlertThresholdMinutes: $spontaneousOvertimeAlertThresholdMinutes,
        ));

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c301');
        $isoWeek = IsoWeek::fromDate(new \DateTimeImmutable('2026-06-15'));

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
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Test Fachkraft 10C3',
                    personnelNumber: 'PN-10C3',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: $weeklyHours,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(dayOfWeek: 1, block1: $plannedBlock),
                                2 => new DayEntryRecord(dayOfWeek: 2, block1: $plannedBlock),
                                3 => new DayEntryRecord(dayOfWeek: 3, block1: $plannedBlock),
                                4 => new DayEntryRecord(dayOfWeek: 4, block1: $plannedBlock),
                                5 => new DayEntryRecord(dayOfWeek: 5, block1: $plannedBlock),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'))),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-10c3-'.bin2hex(random_bytes(3)).'@example.test',
            displayName: 'Leitung 10C3',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'ma-10c3-'.bin2hex(random_bytes(3)).'@example.test',
            displayName: 'Test Fachkraft 10C3',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        return [$facility, $staffId, $leitung, $employee];
    }
}
