<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

final class PersonalCalendarWorkflowTest extends DatabaseWebTestCase
{
    private const string AREA_1_ID = '019b4000-0000-7000-8000-000000000011';
    private const string AREA_2_ID = '019b4000-0000-7000-8000-000000000012';
    private const string STAFF_MAIN_ID = '019b4000-0000-7000-8000-000000000021';
    private const string STAFF_OTHER_AREA_ID = '019b4000-0000-7000-8000-000000000022';

    public function testEmployeeYearAndMonthCalendarWithTimelineDraftIsolationAndRbac(): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->seedCalendarFacilityAndWorkspace();
        $facilityId = $facility->getIdString();
        $area1Id = AreaId::fromString(self::AREA_1_ID);
        $mainStaffId = StaffId::fromString(self::STAFF_MAIN_ID);
        $otherStaffId = StaffId::fromString(self::STAFF_OTHER_AREA_ID);

        $employee = $this->createUser(
            email: 'ma-cal@example.test',
            displayName: 'Erika Musterkraft',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $mainStaffId,
        );
        $leitung = $this->createUser(
            email: 'leitung-cal@example.test',
            displayName: 'Leitung Kalender',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $planerArea1 = $this->createUser(
            email: 'planer-cal@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$area1Id],
        );

        // 1. ROLE_MITARBEITER: Default redirect -> Month Calendar -> Year Calendar
        $this->loginUserWithMfa($employee);

        $this->client->request('GET', sprintf('/facilities/%s/calendar', $facilityId));
        self::assertResponseRedirects(sprintf('/facilities/%s/calendar/month/2026/6/%s', $facilityId, self::STAFF_MAIN_ID));

        // Year Calendar (12 months, event dot, zero draft leak)
        $yearCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/year/2026', $facilityId));
        self::assertResponseIsSuccessful();
        self::assertSame(12, $yearCrawler->filter('[data-cal-year-month]')->count());
        self::assertSame(1, $yearCrawler->filter('[data-cal-date="2026-06-16"] .cal-day-event-dot')->count());
        self::assertSame('worked_remote', $yearCrawler->filter('[data-cal-date="2026-06-09"]')->attr('data-cal-status'));
        self::assertSame('worked_onsite', $yearCrawler->filter('[data-cal-date="2026-06-08"]')->attr('data-cal-status'));
        self::assertSame('vacation', $yearCrawler->filter('[data-cal-date="2026-06-10"]')->attr('data-cal-status'));
        self::assertSame('sick', $yearCrawler->filter('[data-cal-date="2026-06-11"]')->attr('data-cal-status'));
        self::assertSame('overtime_reduction', $yearCrawler->filter('[data-cal-date="2026-06-12"]')->attr('data-cal-status'));
        self::assertSame('holiday', $yearCrawler->filter('[data-cal-date="2026-06-17"]')->attr('data-cal-status'));
        self::assertSame('shift_planned', $yearCrawler->filter('[data-cal-date="2026-06-18"]')->attr('data-cal-status'));
        self::assertSame('planned_free', $yearCrawler->filter('[data-cal-date="2026-06-19"]')->attr('data-cal-status'));
        // Unpublished draft week KW 26 MUST NOT leak to ROLE_MITARBEITER
        self::assertStringNotContainsString('06:45-14:45', (string) $this->client->getResponse()->getContent());
        self::assertNotSame('shift_planned', $yearCrawler->filter('[data-cal-date="2026-06-22"]')->attr('data-cal-status'));

        // Month Calendar (Mo-So grid, KW links, Plan/Ist, HO badge, Event pill, own privateNote, 2-track SVG timeline, 0 inline styles)
        $monthCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/6', $facilityId));
        self::assertResponseIsSuccessful();
        $monthHtml = (string) $this->client->getResponse()->getContent();

        self::assertGreaterThanOrEqual(4, $monthCrawler->filter('.cal-month-kw-cell')->count());
        self::assertStringContainsString('07:55-16:35', $monthHtml);
        self::assertStringContainsString('08:00-12:00, 13:00-16:30', $monthHtml);
        self::assertSame(1, $monthCrawler->filter('[data-cal-day-tile="2026-06-09"] .cal-badge-ho')->count());
        self::assertStringContainsString('Fortbildung', $monthCrawler->filter('[data-cal-day-tile="2026-06-16"]')->text());

        // Day-detail dialog for 2026-06-09 embeds 2-track SVG timeline with remote bar + break bar
        $remoteDialog = $monthCrawler->filter('#calendar-day-dialog-2026-06-09');
        self::assertSame(1, $remoteDialog->count());
        self::assertSame(1, $remoteDialog->filter('[data-day-timeline]')->count());
        self::assertSame(1, $remoteDialog->filter('.tl-bar-actual-remote')->count());
        self::assertSame(1, $remoteDialog->filter('.tl-bar-break')->count());

        // Own privateNote is visible inside employee's own day-detail dialog
        $eventDialog = $monthCrawler->filter('#calendar-day-dialog-2026-06-16');
        self::assertSame(1, $eventDialog->filter('[data-cal-private-note]')->count());
        self::assertStringContainsString('Vertrauliche eigene Notiz', $eventDialog->text());

        // Unpublished draft shift MUST NOT leak in Month Calendar either
        self::assertStringNotContainsString('06:45-14:45', $monthHtml);

        // Strict CSP check: zero inline style= attributes anywhere in the rendered calendar HTML
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=\s*["\']/i', $monthHtml);

        // DSGVO isolation: ROLE_MITARBEITER requesting another employee's calendar -> 403 Forbidden
        $this->client->request('GET', sprintf('/facilities/%s/calendar/year/2026/%s', $facilityId, $otherStaffId->toString()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/6/%s', $facilityId, $otherStaffId->toString()));
        self::assertResponseStatusCodeSame(403);

        // 2. ROLE_LEITUNG: sees full calendar incl. draft shift and staff switcher, NEVER sees employee's privateNote
        $this->loginUserWithMfa($leitung);
        $leitungMonth = $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/6/%s', $facilityId, self::STAFF_MAIN_ID));
        self::assertResponseIsSuccessful();
        $leitungHtml = (string) $this->client->getResponse()->getContent();
        self::assertSame(1, $leitungMonth->filter('#cal-month-staff-select')->count());
        self::assertStringContainsString('06:45-14:45', $leitungHtml);
        self::assertStringNotContainsString('Vertrauliche eigene Notiz', $leitungHtml);
        self::assertSame(0, $leitungMonth->filter('[data-cal-private-note]')->count());

        // 3. Area-scoped ROLE_PLANER: in-scope employee -> 200 OK (without privateNote); out-of-scope employee -> 403 Forbidden
        $this->loginUserWithMfa($planerArea1);
        $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/6/%s', $facilityId, self::STAFF_MAIN_ID));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Vertrauliche eigene Notiz', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/6/%s', $facilityId, $otherStaffId->toString()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', sprintf('/facilities/%s/calendar/year/2026/%s', $facilityId, $otherStaffId->toString()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testPersonalCalendarStartPagePreferenceWorksOnLogin(): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->seedCalendarFacilityAndWorkspace();
        $employee = $this->createUser(
            email: 'ma-startcal@example.test',
            displayName: 'Startseite Kalender',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: StaffId::fromString(self::STAFF_MAIN_ID),
        );
        $employee->setPreferredStartPage(StartPagePreference::PersonalCalendar);
        $this->entityManager->flush();

        $this->loginUserWithMfa($employee);
        $this->client->request('GET', '/');
        self::assertResponseRedirects(sprintf('/facilities/%s/calendar', $facility->getIdString()));
    }

    private function seedCalendarFacilityAndWorkspace(): FacilityEntity
    {
        $facility = $this->createFacility('Kita Kalender Test', FacilityType::Kita, 2026);
        $area1Id = AreaId::fromString(self::AREA_1_ID);
        $area2Id = AreaId::fromString(self::AREA_2_ID);
        $facility->addArea($area1Id, 'Krippe');
        $facility->addArea($area2Id, 'Elementar');
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        $this->entityManager->flush();

        $mainStaffId = StaffId::fromString(self::STAFF_MAIN_ID);
        $otherStaffId = StaffId::fromString(self::STAFF_OTHER_AREA_ID);

        $publishedAt = new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'));

        // KW 24 (2026-06-08 .. 2026-06-12): published past week
        $week24 = (new WeekScheduleRecord(
            weekNumber: 24,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $mainStaffId,
                    days: [
                        1 => new DayEntryRecord(dayOfWeek: 1, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                        2 => new DayEntryRecord(dayOfWeek: 2, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(dayOfWeek: 3, dayNote: 'U'),
                        4 => new DayEntryRecord(dayOfWeek: 4, dayNote: 'K'),
                        5 => new DayEntryRecord(dayOfWeek: 5, dayNote: 'UeS'),
                    ],
                ),
            ],
        ))->markPublished($publishedAt);

        // KW 25 (2026-06-15 .. 2026-06-19): published current week
        $week25 = (new WeekScheduleRecord(
            weekNumber: 25,
            facilityDayNotices: [3 => 'Feiertag'],
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $mainStaffId,
                    days: [
                        2 => new DayEntryRecord(
                            dayOfWeek: 2,
                            dayEvents: [
                                new DayEventRecord(
                                    id: 'ev-cal-1',
                                    templateId: null,
                                    code: 'fobi',
                                    title: 'Fortbildung',
                                    startHour: 10,
                                    startMinute: 0,
                                    endHour: 12,
                                    endMinute: 0,
                                    note: 'Raum A',
                                    privateNote: 'Vertrauliche eigene Notiz',
                                    enteredByEmployee: true,
                                ),
                            ],
                            isFlextimeDay: true,
                            flextimeLabel: 'IT',
                        ),
                        4 => new DayEntryRecord(dayOfWeek: 4, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                        5 => new DayEntryRecord(dayOfWeek: 5, dayNote: 'Frei'),
                    ],
                ),
            ],
        ))->markPublished($publishedAt);

        // KW 26 (2026-06-22): UNPUBLISHED draft week!
        $week26Draft = new WeekScheduleRecord(
            weekNumber: 26,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $mainStaffId,
                    days: [
                        1 => new DayEntryRecord(dayOfWeek: 1, block1: new ShiftBlockRecord(6, 45, 14, 45)),
                    ],
                ),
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
            staffMembers: [
                new StaffMemberRecord(
                    id: $mainStaffId,
                    displayName: 'Erika Musterkraft',
                    personnelNumber: 'M-01',
                    areaId: $area1Id,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 60,
                    azvDays: 2.0,
                    regenerationDays: 2.0,
                    sortOrder: 0,
                    isActive: true,
                    remoteWorkAllowed: true,
                ),
                new StaffMemberRecord(
                    id: $otherStaffId,
                    displayName: 'Kollege Bereich Zwei',
                    personnelNumber: 'M-02',
                    areaId: $area2Id,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
            ],
            weeks: [$week24, $week25, $week26Draft],
        ));

        // Seed checked-out TimeRecords for 2026-06-08 (OnSite + break) and 2026-06-09 (OnSite + Remote + break)
        $tz = new \DateTimeZone('Europe/Berlin');
        $calc = new TrackedWorkTimeCalculator();

        $onSiteState = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-08 07:55:00', $tz),
                    new \DateTimeImmutable('2026-06-08 16:35:00', $tz),
                    WorkLocation::OnSite,
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-08 12:00:00', $tz),
                    new \DateTimeImmutable('2026-06-08 12:30:00', $tz),
                ),
            ],
        );
        $onSiteRecord = new TimeRecordEntity(
            id: '019b4000-0000-7000-8000-000000000101',
            facilityId: $facility->getId(),
            staffId: $mainStaffId,
            workDate: new \DateTimeImmutable('2026-06-08', $tz),
        );
        $onSiteRecord->applyPunchTransition(
            newState: $onSiteState,
            calculation: $calc->calculate($onSiteState->segments, $onSiteState->breaks, false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2026-06-08 16:35:00', $tz),
        );

        $remoteState = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-09 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-09 12:00:00', $tz),
                    WorkLocation::OnSite,
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-09 13:00:00', $tz),
                    new \DateTimeImmutable('2026-06-09 16:30:00', $tz),
                    WorkLocation::Remote,
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-09 10:00:00', $tz),
                    new \DateTimeImmutable('2026-06-09 10:15:00', $tz),
                ),
            ],
        );
        $remoteRecord = new TimeRecordEntity(
            id: '019b4000-0000-7000-8000-000000000102',
            facilityId: $facility->getId(),
            staffId: $mainStaffId,
            workDate: new \DateTimeImmutable('2026-06-09', $tz),
        );
        $remoteRecord->applyPunchTransition(
            newState: $remoteState,
            calculation: $calc->calculate($remoteState->segments, $remoteState->breaks, false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2026-06-09 16:30:00', $tz),
        );

        $this->entityManager->persist($onSiteRecord);
        $this->entityManager->persist($remoteRecord);
        $this->entityManager->flush();

        return $facility;
    }
}
