<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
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
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\DomCrawler\Crawler;

final class TimesheetMultiBlockOpenPunchAndSchedulePrintWorkflowTest extends DatabaseWebTestCase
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

    public function testFourBlockTwoBreakOpenPunchWarningsAndSchedulePrintViews(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-18 11:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger Phase 16E');
        $facility = $this->createFacility(
            name: 'Kita Phase 16E',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $krippe = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000016e01');
        $week51 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-17')); // 2026-12-14..20
        $week52 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-21')); // 2026-12-21..27

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($krippe->getId(), $facility->getId(), $krippe->getName(), 0),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Mila MultiBlock',
                    personnelNumber: 'PN-16E1',
                    areaId: $krippe->getId(),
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
                    remoteWorkAllowed: true,
                ),
            ],
            weeks: [
                // KW 51 published
                (new WeekScheduleRecord(
                    weekNumber: $week51->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-10 09:00:00', $berlin)),
                // KW 52 unpublished DRAFT
                new WeekScheduleRecord(
                    weekNumber: $week52->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), dayNote: 'MPA'),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $calculator = new TrackedWorkTimeCalculator();

        // 1. Seed 2026-12-17 with 4 work blocks (block 4 Remote [HO]) + 2 stamped breaks + physical check-in 07:20
        $dec17BilledSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 07:30:00', $berlin),
                new \DateTimeImmutable('2026-12-17 09:00:00', $berlin),
                WorkLocation::OnSite,
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 09:30:00', $berlin),
                new \DateTimeImmutable('2026-12-17 11:15:00', $berlin),
                WorkLocation::OnSite,
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 11:45:00', $berlin),
                new \DateTimeImmutable('2026-12-17 14:30:00', $berlin),
                WorkLocation::OnSite,
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 15:00:00', $berlin),
                new \DateTimeImmutable('2026-12-17 16:00:00', $berlin),
                WorkLocation::Remote,
            ),
        ];
        $dec17PhysicalSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 07:20:00', $berlin),
                new \DateTimeImmutable('2026-12-17 09:00:00', $berlin),
                WorkLocation::OnSite,
            ),
            $dec17BilledSegments[1],
            $dec17BilledSegments[2],
            $dec17BilledSegments[3],
        ];
        $dec17Breaks = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 08:15:00', $berlin),
                new \DateTimeImmutable('2026-12-17 08:30:00', $berlin),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 12:30:00', $berlin),
                new \DateTimeImmutable('2026-12-17 12:45:00', $berlin),
            ),
        ];
        $dec17Calc = $calculator->calculate($dec17BilledSegments, $dec17Breaks, false, BreakCalculationMode::MinuteExact);
        $dec17Record = new TimeRecordEntity(
            '0194a3b2-c4d5-7e8f-9a0b-0000016e1217',
            $facility->getId(),
            $staffId,
            new \DateTimeImmutable('2026-12-17', $berlin),
            new \DateTimeImmutable('2026-12-17 16:00:00', $berlin),
        );
        $dec17Record->applyPunchTransition(
            new PunchState(PunchSessionStatus::CheckedOut, $dec17BilledSegments, $dec17Breaks),
            $dec17Calc,
            new \DateTimeImmutable('2026-12-17 16:00:00', $berlin),
            physicalState: new PunchState(PunchSessionStatus::CheckedOut, $dec17PhysicalSegments, $dec17Breaks),
        );
        $timeRecordRepo->save($dec17Record);

        // 2. Seed 2026-12-16 as OPEN past punch (checked in 10:37, forgot to punch out!)
        $dec16Segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-16 10:37:00', $berlin),
                null,
                WorkLocation::OnSite,
            ),
        ];
        $dec16Calc = $calculator->calculate($dec16Segments, [], false, BreakCalculationMode::MinuteExact);
        $dec16Record = new TimeRecordEntity(
            '0194a3b2-c4d5-7e8f-9a0b-0000016e1216',
            $facility->getId(),
            $staffId,
            new \DateTimeImmutable('2026-12-16', $berlin),
            new \DateTimeImmutable('2026-12-16 10:37:00', $berlin),
        );
        $dec16Record->applyPunchTransition(
            new PunchState(PunchSessionStatus::Working, $dec16Segments, []),
            $dec16Calc,
            new \DateTimeImmutable('2026-12-16 10:37:00', $berlin),
        );
        $timeRecordRepo->save($dec16Record);

        $leitung = $this->createUser(
            email: 'leitung-16e@example.test',
            displayName: 'Leitung 16E',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'ma-16e@example.test',
            displayName: 'Mila MultiBlock',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        // A. Employee Touchpoints: Dashboard + Personal Clock + Own Timesheet + Kiosk (Firewall!)
        $this->loginUserWithMfa($employee);

        // A1. Facility Dashboard ("Mein Tag") shows forgot-to-punch-out warning + 1-click Zeitkorrektur beantragen link
        $dashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-open-past-punches-banner]');
        $dashBannerText = $dashCrawler->filter('[data-open-past-punches-banner]')->text();
        self::assertStringContainsString('Offene Stempelung vom 16.12.2026', $dashBannerText);
        self::assertStringContainsString('10:37', $dashBannerText);
        self::assertStringContainsString('Zeitkorrektur beantragen', $dashBannerText);
        $dashLinkHref = (string) $dashCrawler->filter('[data-open-past-punches-banner] a')->attr('href');
        self::assertStringContainsString('/schedule/changes', $dashLinkHref);
        self::assertStringContainsString('date=2026-12-16', $dashLinkHref);
        self::assertStringContainsString('#time-correction-form', $dashLinkHref);

        // A2. Personal Clock (/time-tracking) shows the same warning + Zeitkorrektur beantragen link
        $clockCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-open-past-punches-banner]');
        $clockBannerText = $clockCrawler->filter('[data-open-past-punches-banner]')->text();
        self::assertStringContainsString('Offene Stempelung vom 16.12.2026', $clockBannerText);
        self::assertStringContainsString('Zeitkorrektur beantragen', $clockBannerText);

        // A3. Own Timesheet shows ALL 4 blocks + 2 breaks + full 4-block Anwesend + open punch row + 2 signature lines
        $tsUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staffId->toString());
        $tsCrawler = $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();
        $tsHtml = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/\bstyle\s*=/i', $tsHtml);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $tsHtml);
        self::assertSame(10, $tsCrawler->filter('.timesheet-table thead th')->count());
        self::assertStringContainsString('Zeitkonto', $tsCrawler->filter('.timesheet-table thead')->text());
        self::assertStringContainsString('Datum, Unterschrift Mitarbeiter/in', $tsHtml);
        self::assertStringContainsString('Datum, Unterschrift Einrichtungsleitung', $tsHtml);

        $findRow = static function (Crawler $doc, string $dateLabel): Crawler {
            $matches = $doc->filter('.timesheet-table tbody tr')->reduce(
                static fn (Crawler $node): bool => str_starts_with(trim($node->filter('td')->first()->text()), $dateLabel),
            );
            self::assertSame(1, $matches->count(), 'Expected exactly one row for '.$dateLabel);

            return $matches->first();
        };

        $rowDec16 = $findRow($tsCrawler, '16.12.2026');
        self::assertStringContainsString('timesheet-row-open-punch', (string) $rowDec16->attr('class'));
        $rowDec16Text = $rowDec16->text();
        self::assertStringContainsString('10:37-? (offen)', $rowDec16Text);
        self::assertStringContainsString('Nicht ausgestempelt', $rowDec16Text);
        self::assertStringContainsString('Korrektur beantragen', $rowDec16Text);

        $rowDec17 = $findRow($tsCrawler, '17.12.2026');
        $rowDec17Text = $rowDec17->text();
        self::assertStringContainsString('07:30-09:00', $rowDec17Text);
        self::assertStringContainsString('09:30-11:15', $rowDec17Text);
        self::assertStringContainsString('11:45-14:30', $rowDec17Text);
        self::assertStringContainsString('15:00-16:00', $rowDec17Text);
        self::assertStringContainsString('[HO]', $rowDec17Text);
        self::assertStringContainsString('08:15-08:30', $rowDec17Text);
        self::assertStringContainsString('12:30-12:45', $rowDec17Text);
        self::assertStringContainsString('30 m', $rowDec17Text);
        self::assertStringNotContainsString('Anwesend:', $rowDec17Text);

        // A4. Employee on unpublished DRAFT week KW 52 still sees [data-unpublished-week-notice] and NO print header!
        $draftUrl = sprintf('/facilities/%s/schedule/2026/52', $facility->getIdString());
        $this->client->request('GET', $draftUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-unpublished-week-notice]');
        self::assertSelectorNotExists('[data-schedule-print-header]');

        // A5. Kiosk PIN login: warning text visible with ZERO external <a href> links (Kiosk Hard Firewall!)
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $kioskPunchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());
        $kioskLoginCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($kioskLoginCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '4829',
            'pin_confirm' => '4829',
        ]));
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());

        $pinCrawler = $this->client->followRedirect();
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '4829',
        ]));
        self::assertResponseRedirects($kioskPunchUrl);
        $kioskPunchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-open-past-punches-banner]');
        $kioskBannerText = $kioskPunchCrawler->filter('[data-open-past-punches-banner]')->text();
        self::assertStringContainsString('Offene Stempelung vom 16.12.2026', $kioskBannerText);
        self::assertSame(0, $kioskPunchCrawler->filter('[data-open-past-punches-banner] a')->count());
        self::assertSame(0, $kioskPunchCrawler->filter('a[href*="/requests"], a[href*="/schedule"], a[href*="/time-tracking"], a[href*="/facilities"]')->count());

        // End Kiosk PIN session cleanly before switching to Leitung
        $this->client->submit($kioskPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());

        // B. Leitung Views: Single PDF, Bulk HTML/PDF, Retroactive Edit preserving 4 blocks, and Schedule Print (Draft & Published)
        $this->loginUserWithMfa($leitung);

        // B1. Single PDF & Bulk PDF return valid PDF with exact 1-page count (zero blank page 2!)
        $this->client->request('GET', $tsUrl.'/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        $singlePdf = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $singlePdf);
        self::assertSame(1, $this->countPdfPages($singlePdf), 'Single 31-day December timesheet PDF MUST be exactly 1 page!');

        $bulkUrl = sprintf('/facilities/%s/reports/timesheet/bulk/2026/12', $facility->getIdString());
        $bulkCrawler = $this->client->request('GET', $bulkUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Datum, Unterschrift Mitarbeiter/in', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Datum, Unterschrift Einrichtungsleitung', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('15:00-16:00', $bulkCrawler->text());
        self::assertStringContainsString('10:37-? (offen)', $bulkCrawler->text());
        self::assertStringNotContainsString('Anwesend:', $bulkCrawler->text());

        $this->client->request('GET', $bulkUrl.'/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        $bulkPdf = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $bulkPdf);
        self::assertSame(1, $this->countPdfPages($bulkPdf), '1-employee Bulk December PDF MUST be exactly 1 page!');

        // B2. Retroactive edit on 4-block day preserves ALL 4 blocks + both breaks!
        $overviewCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking/overview?month=2026-12', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-open-past-overview-section]');
        $editToken = (string) $overviewCrawler->filter('#retroactive-edit-dialog input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/time-tracking/records/edit', $facility->getIdString()), [
            '_token' => $editToken,
            'staff_id' => $staffId->toString(),
            'work_date' => '2026-12-17',
            'block1_start' => '07:30',
            'block1_end' => '09:00',
            'block1_work_location' => 'on_site',
            'block2_start' => '09:30',
            'block2_end' => '11:15',
            'block2_work_location' => 'on_site',
            'additional_blocks_start' => ['11:45', '15:00'],
            'additional_blocks_end' => ['14:30', '16:15'],
            'additional_blocks_location' => ['on_site', 'remote'],
            'stamped_break_minutes' => '30',
            'reason' => 'Block 4 um 15 Minuten korrigiert',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $reloadedDec17 = $timeRecordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-12-17', $berlin));
        self::assertNotNull($reloadedDec17);
        self::assertCount(4, $reloadedDec17->getSegments(), 'Retroactive edit MUST preserve all 4 work blocks!');
        self::assertSame('16:15', $reloadedDec17->getSegments()[3]->endAt?->format('H:i'));
        self::assertSame(WorkLocation::Remote, $reloadedDec17->getSegments()[3]->workLocation);
        self::assertCount(2, $reloadedDec17->getBreaks(), 'Retroactive edit MUST preserve both stamped break intervals!');

        // Verify timesheet displays correction badge ("Korrektur unbestaetigt") and NO "Anwesend:"
        $editedTsCrawler = $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();
        $editedDec17Row = $findRow($editedTsCrawler, '17.12.2026');
        self::assertStringContainsString('Korrektur unbestaetigt', $editedDec17Row->text());
        self::assertStringNotContainsString('Anwesend:', $editedDec17Row->text());

        // B3. Weekly Schedule Print View: Draft week (KW 52) & Published week (KW 51)
        $draftCrawler = $this->client->request('GET', $draftUrl);
        self::assertResponseIsSuccessful();
        $draftHtml = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/\bstyle\s*=/i', $draftHtml);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $draftHtml);
        self::assertSelectorExists('button[data-print-trigger]');
        self::assertSelectorExists('[data-schedule-print-header]');
        self::assertStringContainsString('ENTWURF - NOCH NICHT FREIGEGEBEN', $draftCrawler->filter('[data-schedule-print-header]')->text());

        $pubUrl = sprintf('/facilities/%s/schedule/2026/51', $facility->getIdString());
        $pubCrawler = $this->client->request('GET', $pubUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button[data-print-trigger]');
        self::assertSelectorExists('[data-schedule-print-header]');
        self::assertStringContainsString('FREIGEGEBEN', $pubCrawler->filter('[data-schedule-print-header]')->text());
    }

    public function testDecemberSingleAndTwoEmployeeBulkPdfExactPageCountNoAutoBreakAndCorrectionBadges(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-05 10:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger Phase 16E-Fix');
        $facility = $this->createFacility(
            name: 'Kita Phase 16E-Fix',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $krippe = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staff1Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000016ef0001');
        $staff2Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000016ef0002');

        $week50 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-10')); // Dec 7..13
        $week51 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-17')); // Dec 14..20

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($krippe->getId(), $facility->getId(), $krippe->getName(), 0),
            ],
            staffMembers: [
                // 37.5 h / 5 days = 07:30 daily target (450 min)
                new StaffMemberRecord(
                    id: $staff1Id,
                    displayName: 'Anna OhneAutoPause',
                    personnelNumber: 'PN-16F1',
                    areaId: $krippe->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 37.5,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                    remoteWorkAllowed: true,
                ),
                new StaffMemberRecord(
                    id: $staff2Id,
                    displayName: 'Ben BulkZwei',
                    personnelNumber: 'PN-16F2',
                    areaId: $krippe->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $week50->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staff1Id,
                            days: [
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(7, 30, 15, 30), dayNote: 'MPA'),
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staff2Id,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 09:00:00', $berlin)),
                (new WeekScheduleRecord(
                    weekNumber: $week51->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staff1Id,
                            days: [
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(7, 30, 15, 30)),
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(7, 30, 15, 30)),
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staff2Id,
                            days: [
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 09:00:00', $berlin)),
            ],
        ));

        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $calculator = new TrackedWorkTimeCalculator();

        // Day 1 (2026-12-10): Anna stamps 07:30-15:00 (07:30 gross) with 0 break -> 07:30 net, 00:00 delta, NO "Auto", ArbZG warning TRUE!
        $dec10Segs = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-10 07:30:00', $berlin),
                new \DateTimeImmutable('2026-12-10 15:00:00', $berlin),
            ),
        ];
        $dec10Calc = $calculator->calculate($dec10Segs, [], false, BreakCalculationMode::MinuteExact);
        self::assertSame(0, $dec10Calc->effectiveBreakMinutes->toInt());
        self::assertSame(450, $dec10Calc->netMinutes->toInt());
        self::assertTrue($dec10Calc->statutoryBreakWarningTriggered);

        $dec10Record = new TimeRecordEntity(
            '0194a3b2-c4d5-7e8f-9a0b-00016ef01210',
            $facility->getId(),
            $staff1Id,
            new \DateTimeImmutable('2026-12-10', $berlin),
            new \DateTimeImmutable('2026-12-10 15:00:00', $berlin),
        );
        $dec10Record->applyPunchTransition(
            new PunchState(PunchSessionStatus::CheckedOut, $dec10Segs, []),
            $dec10Calc,
            new \DateTimeImmutable('2026-12-10 15:00:00', $berlin),
            physicalState: new PunchState(PunchSessionStatus::CheckedOut, [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-10 07:20:00', $berlin),
                    new \DateTimeImmutable('2026-12-10 15:00:00', $berlin),
                ),
            ], []),
        );
        $timeRecordRepo->save($dec10Record);

        // Day 2 (2026-12-15): Retroactively edited + CONFIRMED by employee -> must show "Korr. (bestaetigt)"!
        $dec15Segs = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-15 07:30:00', $berlin),
                new \DateTimeImmutable('2026-12-15 11:30:00', $berlin),
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-15 12:30:00', $berlin),
                new \DateTimeImmutable('2026-12-15 16:00:00', $berlin),
                WorkLocation::Remote,
            ),
        ];
        $dec15Calc = $calculator->calculate($dec15Segs, [], false, BreakCalculationMode::MinuteExact);
        $dec15Record = new TimeRecordEntity(
            '0194a3b2-c4d5-7e8f-9a0b-00016ef01215',
            $facility->getId(),
            $staff1Id,
            new \DateTimeImmutable('2026-12-15', $berlin),
            new \DateTimeImmutable('2026-12-15 16:00:00', $berlin),
        );
        $dec15Record->applyRetroactiveEdit($dec15Segs, [], $dec15Calc, new \DateTimeImmutable('2026-12-16 09:00:00', $berlin));
        $dec15Record->confirmByEmployee(new \DateTimeImmutable('2026-12-16 10:00:00', $berlin));
        $timeRecordRepo->save($dec15Record);

        // Day 3 (2026-12-16): Retroactively edited + PENDING confirmation -> must show "Korrektur unbestaetigt"!
        $dec16Segs = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-16 07:30:00', $berlin),
                new \DateTimeImmutable('2026-12-16 15:00:00', $berlin),
            ),
        ];
        $dec16Calc = $calculator->calculate($dec16Segs, [], false, BreakCalculationMode::MinuteExact);
        $dec16Record = new TimeRecordEntity(
            '0194a3b2-c4d5-7e8f-9a0b-00016ef01216',
            $facility->getId(),
            $staff1Id,
            new \DateTimeImmutable('2026-12-16', $berlin),
            new \DateTimeImmutable('2026-12-16 15:00:00', $berlin),
        );
        $dec16Record->applyRetroactiveEdit($dec16Segs, [], $dec16Calc, new \DateTimeImmutable('2026-12-17 09:00:00', $berlin));
        $timeRecordRepo->save($dec16Record);

        $leitung = $this->createUser(
            email: 'leitung-16efix@example.test',
            displayName: 'Leitung 16E-Fix',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        // 1. Single December HTML assertions
        $tsUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staff1Id->toString());
        $tsCrawler = $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();

        $findRow = static function (Crawler $doc, string $dateLabel): Crawler {
            $matches = $doc->filter('.timesheet-table tbody tr')->reduce(
                static fn (Crawler $node): bool => str_starts_with(trim($node->filter('td')->first()->text()), $dateLabel),
            );
            self::assertSame(1, $matches->count(), 'Expected exactly one row for '.$dateLabel);

            return $matches->first();
        };

        $rowDec10 = $findRow($tsCrawler, '10.12.2026');
        self::assertSame('-', trim($rowDec10->filter('td.col-ts-break-times')->text()));
        self::assertSame('-', trim($rowDec10->filter('td.col-ts-pause')->text()));
        self::assertSame('07:30', trim($rowDec10->filter('td.col-ts-hours')->eq(0)->text()));
        self::assertSame('07:30', trim($rowDec10->filter('td.col-ts-hours')->eq(1)->text()));
        self::assertSame('00:00', trim($rowDec10->filter('td.col-ts-delta')->text()));
        self::assertStringNotContainsString('Auto', $rowDec10->text());
        self::assertStringNotContainsString('Anwesend:', $rowDec10->text());

        $rowDec15 = $findRow($tsCrawler, '15.12.2026');
        // Phase 16F: Confirmed retroactive edits no longer display "Korr. (bestaetigt)" on timesheets
        self::assertStringNotContainsString('Korr. (bestaetigt)', $rowDec15->text());
        self::assertStringNotContainsString('Anwesend:', $rowDec15->text());

        $rowDec16 = $findRow($tsCrawler, '16.12.2026');
        self::assertStringContainsString('Korrektur unbestaetigt', $rowDec16->text());

        // 2. Single 31-day December PDF === EXACT 1 PAGE!
        $this->client->request('GET', $tsUrl.'/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        $singlePdf = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $singlePdf);
        self::assertSame(1, $this->countPdfPages($singlePdf), 'Completed 31-day December single timesheet PDF MUST be exactly 1 page!');

        // 3. 2-Employee Bulk December PDF === EXACT 2 PAGES!
        $bulkUrl = sprintf('/facilities/%s/reports/timesheet/bulk/2026/12', $facility->getIdString());
        $this->client->request('GET', $bulkUrl.'/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        $bulkPdf = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $bulkPdf);
        self::assertSame(2, $this->countPdfPages($bulkPdf), '2-employee Bulk December PDF MUST be exactly 2 pages (zero blank trailing page)!');
    }

    private function countPdfPages(string $pdfBinary): int
    {
        $count = preg_match_all('/\/Type\s*\/Page(?![sA-Za-z])/', $pdfBinary);

        return is_int($count) ? $count : 0;
    }
}
