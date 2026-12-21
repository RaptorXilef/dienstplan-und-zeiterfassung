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

final class TimesheetTrackedPrecedenceAndBulkWorkflowTest extends DatabaseWebTestCase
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

    public function testDecemberTrackedPrecedenceInactiveRowTintingBulkTimesheetsAndRemarksSafety(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        // Set clock to Jan 2027 so December 2026 is a completed month with closing overtime & signatures
        $clock->setNow(new \DateTimeImmutable('2027-01-10 10:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger Phase 16D');
        $facility = $this->createFacility(
            name: 'Kita Dezember 16D',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );

        // Even if a legacy DB row still has OvertimeCalculationSource::Schedule,
        // timeTrackingEnabled = true MUST automatically apply tracked times!
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::Schedule,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $krippe = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
        $hort = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Hort'));

        $staffDecId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000016d01');
        $staffHortId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000016d02');
        $staffExitedId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000016d03');

        $week51 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-17')); // 2026-12-14..20
        $week52 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-21')); // 2026-12-21..27
        $week53 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-28')); // 2026-12-28..31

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
                new FacilityAreaSummary($hort->getId(), $facility->getId(), $hort->getName(), 1),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffDecId,
                    displayName: 'Nora Neubeginn',
                    personnelNumber: 'PN-16D1',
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
                    entryDate: '2026-12-17',
                    remoteWorkAllowed: true,
                ),
                new StaffMemberRecord(
                    id: $staffHortId,
                    displayName: 'Lukas Hortteam',
                    personnelNumber: 'PN-16D2',
                    areaId: $hort->getId(),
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
                new StaffMemberRecord(
                    id: $staffExitedId,
                    displayName: 'Vera Ausgeschieden',
                    personnelNumber: 'PN-16D3',
                    areaId: $krippe->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 2,
                    isActive: true,
                    exitDate: '2026-11-30',
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $week51->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffDecId,
                            days: [
                                // Thu 2026-12-17: planned shift + IT note -> stamped 2 blocks + HO wins!
                                4 => new DayEntryRecord(
                                    dayOfWeek: 4,
                                    block1: new ShiftBlockRecord(9, 0, 15, 0),
                                    dayNote: 'IT',
                                ),
                                // Fri 2026-12-18: Fobi, NO punches -> full contractual workday (08:00, +/- 00:00)
                                5 => new DayEntryRecord(
                                    dayOfWeek: 5,
                                    dayNote: 'Fobi',
                                ),
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staffHortId,
                            days: [
                                4 => new DayEntryRecord(dayOfWeek: 4, dayNote: 'HO'),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 08:00:00', $berlin)),
                (new WeekScheduleRecord(
                    weekNumber: $week52->week,
                    facilityDayNotices: [5 => 'Feiertag'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffDecId,
                            days: [
                                // Mon 2026-12-21: HO + checked-out punches (08:00-17:00, 30m break = 08:30 net, +00:30)
                                1 => new DayEntryRecord(dayOfWeek: 1, dayNote: 'HO'),
                                // Tue 2026-12-22: MPA, NO punches -> full contractual workday (08:00, +/- 00:00)
                                2 => new DayEntryRecord(dayOfWeek: 2, dayNote: 'MPA'),
                                // Wed 2026-12-23: Sick (K) -> .timesheet-row-sick
                                3 => new DayEntryRecord(dayOfWeek: 3, dayNote: 'K'),
                                // Thu 2026-12-24: Vacation (U) -> .timesheet-row-leave
                                4 => new DayEntryRecord(dayOfWeek: 4, dayNote: 'U'),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 08:00:00', $berlin)),
                (new WeekScheduleRecord(
                    weekNumber: $week53->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffDecId,
                            days: [
                                // Mon 2026-12-28: planned shift 08:00-16:30 + note IT, NO punches -> full contractual workday (08:00, 00:00 delta, no stale planned blocks)
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: new ShiftBlockRecord(8, 0, 16, 30),
                                    dayNote: 'IT',
                                ),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 08:00:00', $berlin)),
            ],
        ));

        // Seed checked-out tracked time records for Nora Neubeginn
        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $calculator = new TrackedWorkTimeCalculator();

        // 2026-12-17 (IT): 2 stamped blocks (07:30-12:00 OnSite + 12:30-16:30 Remote HO) + explicit 30m break check
        // Wait: 07:30-12:00 (270m) + 12:30-16:30 (240m) = 510m gross; gap 30m satisfies statutory break;
        // add a 15m stamped break in morning block -> effectiveBreak = 15m, net = 495m (08:15, +00:15)!
        $dec17Segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 07:30:00', $berlin),
                new \DateTimeImmutable('2026-12-17 12:00:00', $berlin),
                WorkLocation::OnSite,
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 12:30:00', $berlin),
                new \DateTimeImmutable('2026-12-17 16:30:00', $berlin),
                WorkLocation::Remote,
            ),
        ];
        $dec17Breaks = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 09:45:00', $berlin),
                new \DateTimeImmutable('2026-12-17 10:00:00', $berlin),
            ),
        ];
        $dec17Calc = $calculator->calculate($dec17Segments, $dec17Breaks, false, BreakCalculationMode::MinuteExact);
        $dec17Record = new TimeRecordEntity(
            '0194a3b2-c4d5-7e8f-9a0b-0000016d1217',
            $facility->getId(),
            $staffDecId,
            new \DateTimeImmutable('2026-12-17', $berlin),
            new \DateTimeImmutable('2026-12-17 16:30:00', $berlin),
        );
        $dec17Record->applyPunchTransition(
            new PunchState(PunchSessionStatus::CheckedOut, $dec17Segments, $dec17Breaks),
            $dec17Calc,
            new \DateTimeImmutable('2026-12-17 16:30:00', $berlin),
        );
        $timeRecordRepo->save($dec17Record);

        // 2026-12-21 (HO): 08:00-17:00 Remote with 30m break -> 540m gross - 30m break = 510m net (08:30, +00:30)!
        $dec21Segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-21 08:00:00', $berlin),
                new \DateTimeImmutable('2026-12-21 17:00:00', $berlin),
                WorkLocation::Remote,
            ),
        ];
        $dec21Breaks = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-21 12:00:00', $berlin),
                new \DateTimeImmutable('2026-12-21 12:30:00', $berlin),
            ),
        ];
        $dec21Calc = $calculator->calculate($dec21Segments, $dec21Breaks, false, BreakCalculationMode::MinuteExact);
        $dec21Record = new TimeRecordEntity(
            '0194a3b2-c4d5-7e8f-9a0b-0000016d1221',
            $facility->getId(),
            $staffDecId,
            new \DateTimeImmutable('2026-12-21', $berlin),
            new \DateTimeImmutable('2026-12-21 17:00:00', $berlin),
        );
        $dec21Record->applyPunchTransition(
            new PunchState(PunchSessionStatus::CheckedOut, $dec21Segments, $dec21Breaks),
            $dec21Calc,
            new \DateTimeImmutable('2026-12-21 17:00:00', $berlin),
        );
        $timeRecordRepo->save($dec21Record);

        // Create users for all RBAC roles
        $leitung = $this->createUser(
            email: 'leitung-16d@example.test',
            displayName: 'Leitung 16D',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $carrierUser = $this->createUser(
            email: 'carrier-16d@example.test',
            displayName: 'Traeger 16D',
            plainPassword: 'Password12345!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $planer = $this->createUser(
            email: 'planer-16d@example.test',
            displayName: 'Planer 16D',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$krippe->getId()],
        );
        $employee = $this->createUser(
            email: 'ma-16d@example.test',
            displayName: 'Nora Neubeginn',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffDecId,
        );

        // 1. Inspect Nora's December 2026 Timesheet as Leitung
        $this->loginUserWithMfa($leitung);
        $tsUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staffDecId->toString());
        $crawler = $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();

        $html = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/\bstyle\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $html);
        self::assertStringContainsString('Gestempelte Ist-Zeiten', $html);
        self::assertStringContainsString('Persoenliche Bemerkungen gelten nur fuer diese Zeiterfassung und veraendern nicht den Dienstplan.', $html);

        // Verify unsaved-remarks dialog exists with all 3 buttons
        self::assertSelectorExists('#timesheet-unsaved-dialog');
        $dialogText = $crawler->filter('#timesheet-unsaved-dialog')->text();
        self::assertStringContainsString('Speichern & Seite verlassen', $dialogText);
        self::assertStringContainsString('Ohne Speichern verlassen', $dialogText);
        self::assertStringContainsString('Abbrechen', $dialogText);

        // Helper to locate a day's <tr> by its German date label
        $findRow = static function (Crawler $doc, string $dateLabel): Crawler {
            $matches = $doc->filter('.timesheet-table tbody tr')->reduce(
                static fn (Crawler $node): bool => str_starts_with(trim($node->filter('td')->first()->text()), $dateLabel),
            );
            self::assertSame(1, $matches->count(), 'Expected exactly one row for '.$dateLabel);

            return $matches->first();
        };

        // Dec 1..16 before entryDate 2026-12-17 -> inactive row with '-' instead of '00:00'
        $rowDec1 = $findRow($crawler, '01.12.2026');
        self::assertStringContainsString('timesheet-row-inactive', (string) $rowDec1->attr('class'));
        self::assertStringNotContainsString('00:00', $rowDec1->text());
        self::assertStringContainsString('-', $rowDec1->text());

        // Dec 17 (IT + 2 stamped blocks + 15m break + HO): tracked time ALWAYS wins over planned 09:00-15:00!
        $rowDec17 = $findRow($crawler, '17.12.2026');
        $rowDec17Text = $rowDec17->text();
        self::assertStringContainsString('07:30', $rowDec17Text);
        self::assertStringContainsString('12:00', $rowDec17Text);
        self::assertStringContainsString('12:30', $rowDec17Text);
        self::assertStringContainsString('16:30', $rowDec17Text);
        self::assertStringContainsString('15', $rowDec17Text);
        self::assertStringContainsString('08:15', $rowDec17Text);
        self::assertStringContainsString('+00:15', $rowDec17Text);
        self::assertStringContainsString('HO', $rowDec17Text);
        self::assertStringNotContainsString('09:00', $rowDec17Text);

        // Dec 18 (Fobi, unstamped) -> full contractual target 08:00, 00:00 delta
        $rowDec18 = $findRow($crawler, '18.12.2026');
        $rowDec18Text = $rowDec18->text();
        self::assertStringContainsString('Fortbildung', $rowDec18Text);
        self::assertStringContainsString('08:00', $rowDec18Text);
        self::assertStringContainsString('00:00', $rowDec18Text);
        self::assertStringContainsString('+00:15', $rowDec18Text);

        // Dec 21 (HO + checked-out 08:00-17:00, 30m break -> 08:30 net, +00:30 delta)
        $rowDec21 = $findRow($crawler, '21.12.2026');
        $rowDec21Text = $rowDec21->text();
        self::assertStringContainsString('08:00', $rowDec21Text);
        self::assertStringContainsString('17:00', $rowDec21Text);
        self::assertStringContainsString('30', $rowDec21Text);
        self::assertStringContainsString('08:30', $rowDec21Text);
        self::assertStringContainsString('+00:30', $rowDec21Text);

        // Dec 22 (MPA, unstamped) -> full contractual target 08:00, 00:00 delta
        $rowDec22 = $findRow($crawler, '22.12.2026');
        $rowDec22Text = $rowDec22->text();
        self::assertStringContainsString('Mittelbare paed. Arbeit', $rowDec22Text);
        self::assertStringContainsString('08:00', $rowDec22Text);
        self::assertStringContainsString('00:00', $rowDec22Text);
        self::assertStringContainsString('+00:45', $rowDec22Text);

        // Dec 23 (Sick K) -> .timesheet-row-sick
        $rowDec23 = $findRow($crawler, '23.12.2026');
        self::assertStringContainsString('timesheet-row-sick', (string) $rowDec23->attr('class'));

        // Dec 24 (Vacation U) & Dec 25 (Holiday) -> .timesheet-row-leave
        $rowDec24 = $findRow($crawler, '24.12.2026');
        self::assertStringContainsString('timesheet-row-leave', (string) $rowDec24->attr('class'));
        $rowDec25 = $findRow($crawler, '25.12.2026');
        self::assertStringContainsString('timesheet-row-leave', (string) $rowDec25->attr('class'));

        // Dec 28 (planned shift 08:00-16:30 + IT, NO punches) -> full contractual workday 08:00, 00:00 delta, no stale 16:30 shift displayed!
        $rowDec28 = $findRow($crawler, '28.12.2026');
        self::assertStringNotContainsString('16:30', $rowDec28->text());
        self::assertStringContainsString('08:00', $rowDec28->text());
        self::assertStringContainsString('00:00', $rowDec28->text());

        // Single PDF still works 100%
        $this->client->request('GET', $tsUrl.'/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // 2. Remarks Safety + Open-Redirect Guard Proof
        $remarksToken = $crawler->filter('form[data-timesheet-remarks-form] input[name="_token"]')->first()->attr('value');
        $remarksAction = $crawler->filter('form[data-timesheet-remarks-form]')->first()->attr('action');
        self::assertNotNull($remarksAction);

        // 2a. Safe internal redirect_to succeeds AND never mutates week schedule dayNote!
        $safeTarget = '/facilities/'.$facility->getIdString().'/reports?year=2026';
        $this->client->request('POST', $remarksAction, [
            '_token' => $remarksToken,
            'redirect_to' => $safeTarget,
            'remarks' => [
                '2026-12-17' => 'IT-Dokumentation geprueft',
            ],
        ]);
        self::assertResponseRedirects($safeTarget);

        $this->entityManager->clear();
        $reloadedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloadedSnapshot);
        $dec17Entry = null;
        foreach ($reloadedSnapshot->weeks as $wk) {
            if ($wk->weekNumber === $week51->week) {
                foreach ($wk->employeeRows as $row) {
                    if ($row->staffId->equals($staffDecId)) {
                        $dec17Entry = $row->days[4] ?? null;
                    }
                }
            }
        }
        self::assertNotNull($dec17Entry);
        self::assertSame('IT', $dec17Entry->dayNote, 'Saving timesheet remarks must NEVER mutate schedule dayNote.');
        self::assertSame('IT-Dokumentation geprueft', $dec17Entry->timesheetRemarkOverride);

        // 2b. External redirect_to MUST be rejected/ignored (zero Open Redirect!)
        foreach (['https://evil.example/phish', '//evil.example/phish', '/\\evil.example/phish'] as $maliciousRedirect) {
            $this->client->request('POST', $remarksAction, [
                '_token' => $remarksToken,
                'redirect_to' => $maliciousRedirect,
                'remarks' => [
                    '2026-12-17' => 'IT-Dokumentation geprueft',
                ],
            ]);
            self::assertResponseRedirects($tsUrl);
        }

        // 3. Bulk Monthly Timesheet (HTML + Area Filter + Bulk PDF) for Leitung & Carrier
        $bulkUrl = sprintf('/facilities/%s/reports/timesheet/bulk/2026/12', $facility->getIdString());
        $bulkPdfUrl = $bulkUrl.'/pdf';

        // 3a. Leitung sees both active employees (Nora & Lukas), EXCLUDES exited Vera
        $bulkCrawler = $this->client->request('GET', $bulkUrl);
        self::assertResponseIsSuccessful();
        $bulkHtml = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/\bstyle\s*=/i', $bulkHtml);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $bulkHtml);
        self::assertSame(2, $bulkCrawler->filter('.bulk-timesheet-sheet')->count());
        self::assertStringContainsString('Nora Neubeginn', $bulkHtml);
        self::assertStringContainsString('Lukas Hortteam', $bulkHtml);
        self::assertStringNotContainsString('Vera Ausgeschieden', $bulkHtml);

        // 3b. Area filter (?area=Krippe) includes ONLY Nora Neubeginn
        $bulkKrippeCrawler = $this->client->request('GET', $bulkUrl.'?area='.$krippe->getId()->toString());
        self::assertResponseIsSuccessful();
        self::assertSame(1, $bulkKrippeCrawler->filter('.bulk-timesheet-sheet')->count());
        self::assertStringContainsString('Nora Neubeginn', $bulkKrippeCrawler->text());
        self::assertStringNotContainsString('Lukas Hortteam', $bulkKrippeCrawler->text());

        // 3c. Leitung downloads valid multi-page Bulk PDF
        $this->client->request('GET', $bulkPdfUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // 3d. Carrier accesses both Bulk HTML and Bulk PDF
        $this->loginUserWithMfa($carrierUser);
        $this->client->request('GET', $bulkUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Nora Neubeginn', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', $bulkPdfUrl.'?area='.$hort->getId()->toString());
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // 3e. STRICT 403 Forbidden for ROLE_MITARBEITER and ROLE_PLANER on BOTH bulk routes!
        $this->loginUserWithMfa($employee);
        $this->client->request('GET', $bulkUrl);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $bulkPdfUrl);
        self::assertResponseStatusCodeSame(403);

        $this->loginUserWithMfa($planer);
        $this->client->request('GET', $bulkUrl);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $bulkPdfUrl);
        self::assertResponseStatusCodeSame(403);
    }
}
