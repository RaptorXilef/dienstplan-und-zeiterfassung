<?php

declare(strict_types=1);

namespace App\Tests\Functional\TimeTracking;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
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
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeResult;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class Phase30GTeamTimeTrackingAlertsAndChartsWorkflowTest extends DatabaseWebTestCase
{
    public function testAlertAcknowledgeToggleReopenCsrfAndPlanerAreaIsolation(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 10:30:00', $berlin));

        $facility = $this->createFacility('Kita 30G Alerts', FacilityType::Kita, 2026);
        $this->enableTimeTrackingWithThresholds($facility->getId(), breakThreshold: 1, overtimeThreshold: 60);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
        $areaB = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Hort'));

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->makeStaff($staffAId, 'Anna Krippe', 'PN-1', $areaA->getId(), true),
                $this->makeStaff($staffBId, 'Berta Hort', 'PN-2', $areaB->getId(), false),
            ],
            weeks: [],
        );
        /** @var PlanningWorkspaceRepositoryInterface $wsRepo */
        $wsRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $wsRepo->save($snapshot);

        // Seed 1 break-warning alert for staffA (Krippe) and 1 for staffB (Hort)
        $this->seedBreakWarningRecord($facility->getId(), $staffAId, '2026-06-14', $berlin, $utc);
        $this->seedBreakWarningRecord($facility->getId(), $staffBId, '2026-06-14', $berlin, $utc);

        $leitung = $this->createUser(
            email: 'leitung-30g-alerts@example.test',
            displayName: 'Leitung 30G',
            plainPassword: 'Password30G!123',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $planerA = $this->createUser(
            email: 'planer-30g-a@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'Password30G!123',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaA->getId()],
        );

        // 1. Leitung sees 2 active alerts, NO acknowledged toggle yet
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06&status=all');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-management-alert-card]'));
        self::assertCount(0, $crawler->filter('[data-toggle-acknowledged-alerts]'));

        // Chart card starts collapsed with 0 <svg> inside [data-presence-charts]
        self::assertCount(1, $crawler->filter('[data-presence-charts]'));
        self::assertSame('false', $crawler->filter('[data-presence-charts-toggle]')->attr('aria-expanded'));
        self::assertCount(0, $crawler->filter('[data-presence-charts] svg'));

        // Grab ack form for staffA
        $ackForm = $crawler->filter('[data-management-alert-card]')
            ->reduce(static fn ($node): bool => str_contains($node->text(), 'Anna Krippe'))
            ->filter('form')->first();
        $alertKeyA = (string) $ackForm->filter('input[name="alert_key"]')->attr('value');
        $csrfToken = (string) $ackForm->filter('input[name="_token"]')->attr('value');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $alertKeyA);

        // Grab alert key for staffB
        $alertKeyB = (string) $crawler->filter('[data-management-alert-card]')
            ->reduce(static fn ($node): bool => str_contains($node->text(), 'Berta Hort'))
            ->filter('input[name="alert_key"]')->attr('value');

        // 2. Wrong CSRF -> 400
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/alerts/acknowledge', [
            '_token' => 'invalid-token',
            'alert_key' => $alertKeyA,
            'staff_id' => $staffAId->toString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        // 3. Acknowledge staffA's alert -> 1 active, toggle shows "Erledigte anzeigen (1)"
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/alerts/acknowledge', [
            '_token' => $csrfToken,
            'alert_key' => $alertKeyA,
            'staff_id' => $staffAId->toString(),
            'return_month' => '2026-06',
            'return_status' => 'all',
        ]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('[data-management-alert-card]'));
        self::assertStringContainsString('Berta Hort', $crawler->filter('[data-active-alerts-grid]')->text());
        self::assertStringContainsString('Erledigte anzeigen (1)', $crawler->filter('[data-toggle-acknowledged-alerts]')->text());
        self::assertCount(0, $crawler->filter('[data-acknowledged-alert-card]'));

        // 4. Toggle show_ack=1 -> reveals acknowledged card with "Wieder oeffnen"
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06&status=all&show_ack=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-acknowledged-alert-card]'));
        self::assertStringContainsString('Anna Krippe', $crawler->filter('[data-acknowledged-alerts-grid]')->text());
        $reopenForm = $crawler->filter('[data-acknowledged-alert-card] form')->first();
        $reopenCsrf = (string) $reopenForm->filter('input[name="_token"]')->attr('value');

        // 5. Reopen staffA's alert -> back to 2 active alerts!
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/alerts/reopen', [
            '_token' => $reopenCsrf,
            'alert_key' => $alertKeyA,
            'staff_id' => $staffAId->toString(),
            'return_month' => '2026-06',
            'return_status' => 'all',
            'return_show_ack' => '1',
        ]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertCount(2, $crawler->filter('[data-management-alert-card]'));
        self::assertCount(0, $crawler->filter('[data-acknowledged-alert-card]'));

        // 6. Area-restricted ROLE_PLANER (Krippe only) gets 403 trying to ack Hort alert!
        $this->loginUserWithMfa($planerA);
        $planerCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06&status=all');
        self::assertResponseIsSuccessful();
        $planerCsrf = (string) $planerCrawler->filter('[data-management-alert-card] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/alerts/acknowledge', [
            '_token' => $planerCsrf,
            'alert_key' => $alertKeyB,
            'staff_id' => $staffBId->toString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/alerts/reopen', [
            '_token' => $planerCsrf,
            'alert_key' => $alertKeyB,
            'staff_id' => $staffBId->toString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testConfigurableDefaultTeamPresenceFilterAndPresenceChartJsonRbac(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 10:15:00', $berlin));

        $facility = $this->createFacility('Kita 30G Charts', FacilityType::Kita, 2026);
        $this->enableTimeTrackingWithThresholds($facility->getId(), breakThreshold: 3, overtimeThreshold: 120);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
        $areaB = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Hort'));

        $staffSpecPresent = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffNonSpecDone = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffSpecVacation = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffAreaB = StaffId::fromString(Uuid::v7()->toRfc4122());

        $targetDate = new \DateTimeImmutable('2026-06-15', $berlin);
        $isoWeek = IsoWeek::fromDate($targetDate);
        $dayOfWeek = (int) $targetDate->format('N');

        $week = (new WeekScheduleRecord(
            weekNumber: $isoWeek->week,
            employeeRows: [
                new EmployeeWeekRecord($staffSpecPresent, [
                    $dayOfWeek => new DayEntryRecord($dayOfWeek, new ShiftBlockRecord(8, 0, 16, 0)),
                ]),
                new EmployeeWeekRecord($staffNonSpecDone, [
                    $dayOfWeek => new DayEntryRecord($dayOfWeek, new ShiftBlockRecord(7, 0, 9, 0)),
                ]),
                // staffSpecVacation has NO shift blocks (vacation/sick/AZV) -> excluded from Tages-Soll, INCLUDED in employedCeiling!
                new EmployeeWeekRecord($staffSpecVacation, [
                    $dayOfWeek => new DayEntryRecord($dayOfWeek, null),
                ]),
                new EmployeeWeekRecord($staffAreaB, [
                    $dayOfWeek => new DayEntryRecord($dayOfWeek, new ShiftBlockRecord(8, 0, 15, 0)),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-06-10 08:00:00', $utc), 'seed-user');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->makeStaff($staffSpecPresent, 'Clara Anwesend', 'PN-10', $areaA->getId(), true),
                $this->makeStaff($staffNonSpecDone, 'Dora Fertig', 'PN-11', $areaA->getId(), false),
                $this->makeStaff($staffSpecVacation, 'Eva Urlaub', 'PN-12', $areaA->getId(), true),
                $this->makeStaff($staffAreaB, 'Finn Hort', 'PN-13', $areaB->getId(), true),
            ],
            weeks: [$week],
        );
        /** @var PlanningWorkspaceRepositoryInterface $wsRepo */
        $wsRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $wsRepo->save($snapshot);

        /** @var TimeRecordRepositoryInterface $timeRepo */
        $timeRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);

        // Currently working specialist with break 09:00-09:30
        $workingRecord = new TimeRecordEntity(Uuid::v7()->toRfc4122(), $facility->getId(), $staffSpecPresent, $targetDate);
        $workingRecord->applyPunchTransition(
            newState: new PunchState(
                status: PunchSessionStatus::Working,
                segments: [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $berlin), null)],
                breaks: [new TimeInterval(new \DateTimeImmutable('2026-06-15 09:00:00', $berlin), new \DateTimeImmutable('2026-06-15 09:30:00', $berlin))],
            ),
            calculation: new TrackedWorkTimeResult(new Minutes(135), new Minutes(30), new Minutes(0), new Minutes(30), new Minutes(0), new Minutes(105)),
            now: new \DateTimeImmutable('2026-06-15 09:30:00', $utc),
        );
        $timeRepo->save($workingRecord);

        // Checked-out non-specialist (07:00-09:00)
        $doneRecord = new TimeRecordEntity(Uuid::v7()->toRfc4122(), $facility->getId(), $staffNonSpecDone, $targetDate);
        $doneRecord->applyPunchTransition(
            newState: new PunchState(
                status: PunchSessionStatus::CheckedOut,
                segments: [new TimeInterval(new \DateTimeImmutable('2026-06-15 07:00:00', $berlin), new \DateTimeImmutable('2026-06-15 09:00:00', $berlin))],
                breaks: [],
            ),
            calculation: new TrackedWorkTimeResult(new Minutes(120), new Minutes(0), new Minutes(0), new Minutes(0), new Minutes(0), new Minutes(120)),
            now: new \DateTimeImmutable('2026-06-15 09:00:00', $utc),
        );
        $timeRepo->save($doneRecord);

        $leitung = $this->createUser('leitung-30g-charts@example.test', 'Leitung Charts', 'Password30G!123', UserRole::Leitung, $facility->getId());
        $planerA = $this->createUser('planer-30g-charts@example.test', 'Planer A Charts', 'Password30G!123', UserRole::Planer, $facility->getId(), allowedAreaIds: [$areaA->getId()]);
        $employee = $this->createUser('emp-30g-charts@example.test', 'Emp Charts', 'Password30G!123', UserRole::Mitarbeiter, $facility->getId(), linkedStaffId: $staffSpecPresent);

        // PILLAR 2: Default presence filter out of the box is 'present' (hides Dora Fertig in table)
        $this->loginUserWithMfa($leitung);
        $defaultCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();
        $defaultTableText = $defaultCrawler->filter('table.data-table tbody')->text();
        self::assertStringContainsString('Clara Anwesend', $defaultTableText);
        self::assertStringNotContainsString('Dora Fertig', $defaultTableText);

        // Explicit ?status=all overrides default
        $allCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06&status=all');
        self::assertResponseIsSuccessful();
        $allTableText = $allCrawler->filter('table.data-table tbody')->text();
        self::assertStringContainsString('Clara Anwesend', $allTableText);
        self::assertStringContainsString('Dora Fertig', $allTableText);

        // Switch default in Facility Settings to 'all'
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
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            defaultTeamPresenceFilter: 'all',
        ));
        $switchedCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();
        $switchedTableText = $switchedCrawler->filter('table.data-table tbody')->text();
        self::assertStringContainsString('Clara Anwesend', $switchedTableText);
        self::assertStringContainsString('Dora Fertig', $switchedTableText);

        // PILLAR 3: Presence chart JSON for unrestricted lead (house + both areas, Cache-Control: no-store)
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/team/presence-chart?date=2026-06-15&qualification=all');
        self::assertResponseIsSuccessful();
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        /** @var array{isAreaRestricted: bool, house: array{employedCeiling: int, scheduledTarget: int, points: list<array{label: string, actual: ?int}>}|null, areas: list<array{key: string, label: string, employedCeiling: int, scheduledTarget: int}>} $payload */
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($payload['isAreaRestricted']);
        self::assertNotNull($payload['house']);
        self::assertSame(4, $payload['house']['employedCeiling']); // includes Eva Urlaub!
        self::assertSame(3, $payload['house']['scheduledTarget']); // excludes Eva Urlaub!
        self::assertCount(2, $payload['areas']);

        $byTime = [];
        foreach ($payload['house']['points'] as $pt) {
            $byTime[$pt['label']] = $pt['actual'];
        }
        self::assertSame(2, $byTime['08:00']); // Clara + Dora
        self::assertSame(2, $byTime['08:15']); // Clara + Dora
        self::assertSame(0, $byTime['09:00']); // Dora checked out, Clara on break!
        self::assertSame(1, $byTime['09:30']); // Clara back from break!
        self::assertNull($byTime['10:30']); // future after 10:15 is null!

        // Specialist filter excludes Dora Fertig (non-specialist)
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/team/presence-chart?date=2026-06-15&qualification=specialist');
        self::assertResponseIsSuccessful();
        /** @var array{house: array{employedCeiling: int, scheduledTarget: int, peakActual: int}} $specPayload */
        $specPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $specPayload['house']['employedCeiling']);
        self::assertSame(2, $specPayload['house']['scheduledTarget']);
        self::assertSame(1, $specPayload['house']['peakActual']);

        // Area-restricted ROLE_PLANER gets NO house aggregate and ONLY Krippe!
        $this->loginUserWithMfa($planerA);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/team/presence-chart?date=2026-06-15&qualification=all');
        self::assertResponseIsSuccessful();
        /** @var array{isAreaRestricted: bool, house: mixed, areas: list<array{key: string, label: string, employedCeiling: int}>} $planerPayload */
        $planerPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($planerPayload['isAreaRestricted']);
        self::assertNull($planerPayload['house']);
        self::assertCount(1, $planerPayload['areas']);
        self::assertSame('Krippe', $planerPayload['areas'][0]['label']);
        self::assertSame(3, $planerPayload['areas'][0]['employedCeiling']);

        // ROLE_MITARBEITER gets 403!
        $this->loginUserWithMfa($employee);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/team/presence-chart?date=2026-06-15');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function enableTimeTrackingWithThresholds(
        FacilityId $facilityId,
        int $breakThreshold,
        int $overtimeThreshold,
    ): void {
        /** @var UpdateFacilitySettingsHandler $handler */
        $handler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $handler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facilityId,
            name: 'Kita 30G',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            breakWarningAlertThresholdCount: $breakThreshold,
            spontaneousOvertimeAlertThresholdMinutes: $overtimeThreshold,
        ));
    }

    private function makeStaff(
        StaffId $id,
        string $name,
        string $pn,
        AreaId $areaId,
        bool $isSpecialist,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: $pn,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            countsAsQualifiedSpecialist: $isSpecialist,
        );
    }

    private function seedBreakWarningRecord(
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
        \DateTimeZone $berlin,
        \DateTimeZone $utc,
    ): void {
        /** @var TimeRecordRepositoryInterface $timeRepo */
        $timeRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $record = new TimeRecordEntity(Uuid::v7()->toRfc4122(), $facilityId, $staffId, new \DateTimeImmutable($dateIso, $berlin));
        $record->applyPunchTransition(
            newState: new PunchState(
                status: PunchSessionStatus::CheckedOut,
                segments: [new TimeInterval(new \DateTimeImmutable($dateIso.' 08:00:00', $berlin), new \DateTimeImmutable($dateIso.' 15:00:00', $berlin))],
                breaks: [],
            ),
            calculation: new TrackedWorkTimeResult(
                grossMinutes: new Minutes(420),
                stampedBreakMinutes: new Minutes(0),
                statutoryBreakMinutes: new Minutes(30),
                effectiveBreakMinutes: new Minutes(30),
                statutoryBreakTopUpMinutes: new Minutes(30),
                netMinutes: new Minutes(390),
                statutoryBreakWarningTriggered: true,
            ),
            now: new \DateTimeImmutable($dateIso.' 15:00:00', $utc),
        );
        $timeRepo->save($record);
    }
}
