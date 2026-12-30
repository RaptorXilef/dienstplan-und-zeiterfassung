<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\Uid\Uuid;

final class Phase30CClockWithoutScheduleWorkflowTest extends DatabaseWebTestCase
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

    public function testPersonalClockAndKioskFallbackDay1VsDay6WithWeeklyProgressAndParity(): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');
        $utc = new \DateTimeZone('UTC');

        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-11 14:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger Phase 30C');
        $facility = $this->createFacility('Kita Ohne Plan 30C', planningYear: 2027, carrierId: $carrier->getId());
        $targetFacility = $this->createFacility('Kita Ziel Abordnung 30C', planningYear: 2027, carrierId: $carrier->getId());
        $facility->updateSettings(
            name: 'Kita Ohne Plan 30C',
            type: FacilityType::Kita,
            planningYear: 2027,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            timeTrackingEnabledFrom: new \DateTimeImmutable('2027-01-01'),
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        $this->entityManager->flush();

        $staffId = StaffId::fromString('019530cf-0000-7000-8000-000000000010');
        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Nora Normalkraft',
            personnelNumber: 'NN-30C',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 30.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            isScheduledInRoster: true,
            defaultDistributionMode: DailyDistributionMode::Even,
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: 'Kita Ohne Plan 30C',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staff],
            weeks: [],
        );
        $workspaceRepo->save($snapshot);

        $employee = $this->createUser(
            email: 'nora-30c@example.test',
            displayName: 'Nora Normalkraft',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $trackedCalc = new TrackedWorkTimeCalculator();

        // Day 1 (Mon 2027-01-11, KW 02): worked 08:00 - 14:00 (6:00 net, 0 break) without ANY weekly schedule
        $this->saveCheckedOutDay($timeRecordRepo, $trackedCalc, $facility->getId(), $staffId, '2027-01-11', '08:00', '14:00', $berlin);

        // 1a. Personal Clock Dashboard on Day 1
        $this->loginUserWithMfa($employee);
        $personalDay1 = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $summaryDay1 = $personalDay1->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('Vertrags-Soll', $summaryDay1);
        self::assertStringContainsString('Tages-Soll (Vertrag): 06:00', $summaryDay1);
        self::assertStringContainsString('Richtwert aus Wochenvertrag (kein Dienstplan)', $summaryDay1);
        self::assertStringContainsString('+00:00 h', $summaryDay1);
        self::assertStringNotContainsString('+06:00 h', $summaryDay1);

        $weeklyDay1 = $personalDay1->filter('[data-weekly-progress-strip]')->text();
        self::assertStringContainsString('Wochenstand (KW 02)', $weeklyDay1);
        self::assertStringContainsString('06:00', $weeklyDay1);
        self::assertStringContainsString('30:00 h', $weeklyDay1);
        self::assertStringContainsString('-24:00 h', $weeklyDay1);
        self::assertStringContainsString('1 / 5', $weeklyDay1);

        // 1b. Kiosk Punch screen on Day 1 (enroll PIN first, verify Kiosk Hard-Firewall 0 links)
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($crawler->filter('[data-kiosk-password-card] form')->form([
            'email' => 'nora-30c@example.test',
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '4321',
            'pin_confirm' => '4321',
        ]));
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());

        $pinCrawler = $this->client->followRedirect();
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '4321',
        ]));
        self::assertResponseRedirects($punchUrl);
        $kioskDay1 = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Kiosk Hard-Firewall: ZERO <a href> links inside <main> on PIN punch session!
        self::assertSame(0, $kioskDay1->filter('main a[href]')->count());
        foreach ($kioskDay1->filter('a[href]')->extract(['href']) as $href) {
            self::assertContains($href, ['#main-content', '/impressum', '/datenschutz']);
        }
        $kioskSummaryDay1 = $kioskDay1->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('Tages-Soll (Vertrag): 06:00', $kioskSummaryDay1);
        self::assertStringContainsString('Richtwert aus Wochenvertrag (kein Dienstplan)', $kioskSummaryDay1);
        self::assertStringContainsString('+00:00 h', $kioskSummaryDay1);
        $kioskWeeklyDay1 = $kioskDay1->filter('[data-weekly-progress-strip]')->text();
        self::assertStringContainsString('Wochenstand (KW 02)', $kioskWeeklyDay1);
        self::assertStringContainsString('06:00', $kioskWeeklyDay1);
        self::assertStringContainsString('-24:00 h', $kioskWeeklyDay1);

        // Log out of Kiosk session cleanly so device cookie stays enrolled for Day 6 PIN login
        $this->client->submit($kioskDay1->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        $this->client->followRedirect();

        // 2. Complete Tue-Fri 6:00 each + Sat (Day 6) 4:00 (08:00-12:00)
        $this->saveCheckedOutDay($timeRecordRepo, $trackedCalc, $facility->getId(), $staffId, '2027-01-12', '08:00', '14:00', $berlin);
        $this->saveCheckedOutDay($timeRecordRepo, $trackedCalc, $facility->getId(), $staffId, '2027-01-13', '08:00', '14:00', $berlin);
        $this->saveCheckedOutDay($timeRecordRepo, $trackedCalc, $facility->getId(), $staffId, '2027-01-14', '08:00', '14:00', $berlin);
        $this->saveCheckedOutDay($timeRecordRepo, $trackedCalc, $facility->getId(), $staffId, '2027-01-15', '08:00', '14:00', $berlin);
        $this->saveCheckedOutDay($timeRecordRepo, $trackedCalc, $facility->getId(), $staffId, '2027-01-16', '08:00', '12:00', $berlin);

        $clock->setNow(new \DateTimeImmutable('2027-01-16 12:05:00', $berlin));

        // 2a. Kiosk Punch screen on Day 6 (re-authenticate PIN on enrolled device)
        $pinDay6 = $this->client->request('GET', $kioskUrl);
        $this->client->submit($pinDay6->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '4321',
        ]));
        $kioskDay6 = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame(0, $kioskDay6->filter('main a[href]')->count());
        foreach ($kioskDay6->filter('a[href]')->extract(['href']) as $href) {
            self::assertContains($href, ['#main-content', '/impressum', '/datenschutz']);
        }

        $kioskSummaryDay6 = $kioskDay6->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('Zusatztag', $kioskSummaryDay6);
        self::assertStringContainsString('Kein Soll (Zusatztag)', $kioskSummaryDay6);
        self::assertStringContainsString('Zusatztag - Wochensoll erreicht (volle Mehrzeit)', $kioskSummaryDay6);
        self::assertStringContainsString('00:00 h', $kioskSummaryDay6);
        self::assertStringContainsString('+04:00 h', $kioskSummaryDay6);

        $kioskWeeklyDay6 = $kioskDay6->filter('[data-weekly-progress-strip]')->text();
        self::assertStringContainsString('34:00', $kioskWeeklyDay6);
        self::assertStringContainsString('30:00 h', $kioskWeeklyDay6);
        self::assertStringContainsString('+04:00 h', $kioskWeeklyDay6);
        self::assertStringContainsString('6 / 5', $kioskWeeklyDay6);

        // 2b. Personal Clock Dashboard on Day 6
        $this->client->submit($kioskDay6->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        $this->client->followRedirect();
        $this->loginUserWithMfa($employee);
        $personalDay6 = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $personalSummaryDay6 = $personalDay6->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('Kein Soll (Zusatztag)', $personalSummaryDay6);
        self::assertStringContainsString('+04:00 h', $personalSummaryDay6);
        $personalWeeklyDay6 = $personalDay6->filter('[data-weekly-progress-strip]')->text();
        self::assertStringContainsString('34:00', $personalWeeklyDay6);
        self::assertStringContainsString('+04:00 h', $personalWeeklyDay6);

        // 3. Parity check with AnnualWorkspaceProjectionService for KW 02
        /** @var AnnualWorkspaceProjectionService $projectionService */
        $projectionService = static::getContainer()->get(AnnualWorkspaceProjectionService::class);
        $empProjection = $projectionService->project(
            snapshot: $snapshot,
            useTrackedTime: true,
            timeTrackingEnabled: true,
            today: new \DateTimeImmutable('2027-01-17', $utc),
        )->findEmployee($staffId);
        self::assertNotNull($empProjection);
        self::assertSame(1800, $empProjection->weeklyResults['2027-02']->weeklyTarget->toInt());
        self::assertSame(2040, $empProjection->weeklyResults['2027-02']->weeklyActual->toInt());
        self::assertSame(240, $empProjection->weeklyResults['2027-02']->weeklyDelta->toInt());

        // 4. Outgoing secondment on next Monday (2027-01-18): home facility shows Dienstfrei (00:00)
        /** @var StaffSecondmentRepositoryInterface $secondmentRepo */
        $secondmentRepo = static::getContainer()->get(StaffSecondmentRepositoryInterface::class);
        $secondmentRepo->save(new StaffSecondmentRecord(
            id: Uuid::v7()->toRfc4122(),
            carrierId: $carrier->getIdString(),
            staffId: $staffId->toString(),
            sourceFacilityId: $facility->getIdString(),
            targetFacilityId: $targetFacility->getIdString(),
            startDate: '2027-01-18',
            endDate: '2027-01-18',
            createdByUserId: $employee->getIdString(),
            createdAt: new \DateTimeImmutable('2027-01-01 08:00:00', $utc),
        ));
        $clock->setNow(new \DateTimeImmutable('2027-01-18 09:00:00', $berlin));
        $secondedCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $secondedSummary = $secondedCrawler->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('Dienstfrei', $secondedSummary);
        self::assertStringContainsString('Abgeordnet - zusaetzliche Zeit zaehlt als Mehrzeit', $secondedSummary);
    }

    private function saveCheckedOutDay(
        TimeRecordRepositoryInterface $repo,
        TrackedWorkTimeCalculator $calc,
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
        string $startTime,
        string $endTime,
        \DateTimeZone $tz,
    ): void {
        $startAt = new \DateTimeImmutable($dateIso.' '.$startTime.':00', $tz);
        $endAt = new \DateTimeImmutable($dateIso.' '.$endTime.':00', $tz);
        $segs = [new TimeInterval($startAt, $endAt)];
        $entity = new TimeRecordEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facilityId,
            staffId: $staffId,
            workDate: new \DateTimeImmutable($dateIso, new \DateTimeZone('UTC')),
            now: $endAt,
        );
        $entity->applyPunchTransition(
            newState: new PunchState(PunchSessionStatus::CheckedOut, $segs, []),
            calculation: $calc->calculate($segs, [], false, BreakCalculationMode::MinuteExact),
            now: $endAt,
        );
        $repo->save($entity);
    }
}
