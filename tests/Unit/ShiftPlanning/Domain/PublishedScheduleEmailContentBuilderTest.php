<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\PublishedScheduleEmailContentBuilder;
use App\ShiftPlanning\Domain\PublishedWeekEmailSection;
use PHPUnit\Framework\TestCase;

final class PublishedScheduleEmailContentBuilderTest extends TestCase
{
    private PublishedScheduleEmailContentBuilder $builder;
    private FacilityId $facilityId;
    private AreaId $areaAId;
    private AreaId $areaBId;
    private IsoWeek $isoWeek;

    protected function setUp(): void
    {
        $this->builder = new PublishedScheduleEmailContentBuilder();
        $this->facilityId = FacilityId::fromString('019b1000-0000-7000-8000-000000000001');
        $this->areaAId = AreaId::fromString('019b1000-0000-7000-8000-0000000000a1');
        $this->areaBId = AreaId::fromString('019b1000-0000-7000-8000-0000000000b2');
        $this->isoWeek = new IsoWeek(2026, 20);
    }

    public function testOwnOnlyIncludesAllOwnBlocksWeekendAndNotesWithZeroColleagues(): void
    {
        $anna = $this->makeStaff('019b1000-0000-7000-8000-000000000101', 'Anna Muster', 'A.M.', $this->areaAId, 1);
        $berta = $this->makeStaff('019b1000-0000-7000-8000-000000000102', 'Berta Kollegin', 'B.K.', $this->areaAId, 2);

        $rows = [
            $anna->id->toString() => new EmployeeWeekRecord(
                staffId: $anna->id,
                days: [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(7, 30, 12, 0),
                        block2: new ShiftBlockRecord(13, 0, 15, 30),
                        dayNote: 'Eigene Notiz Anna',
                        additionalBlocks: [new ShiftBlockRecord(16, 0, 17, 0)],
                    ),
                    6 => new DayEntryRecord(
                        dayOfWeek: 6,
                        block1: new ShiftBlockRecord(9, 0, 13, 0),
                        dayNote: 'Sommerfest',
                    ),
                ],
            ),
            $berta->id->toString() => new EmployeeWeekRecord(
                staffId: $berta->id,
                days: [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), dayNote: 'Geheim Berta'),
                ],
            ),
        ];

        $content = $this->builder->build(
            scope: SchedulePublishEmailScope::OwnOnly,
            facilityName: 'Kita Sonnenschein',
            isoWeek: $this->isoWeek,
            recipient: $anna,
            allStaffMembers: [$anna, $berta],
            areas: [new FacilityAreaSummary($this->areaAId, $this->facilityId, 'Etage 1', 1)],
            rowsByStaffId: $rows,
            facilityDayNotices: [3 => 'Teamtag'],
            publishNote: 'Bitte pruefen.',
            publisherName: 'Leitung Nord',
        );

        self::assertSame(SchedulePublishEmailScope::OwnOnly, $content->appliedScope);

        foreach ([$content->textBody, $content->htmlBody] as $body) {
            self::assertStringContainsString('07:30-12:00, 13:00-15:30, 16:00-17:00', $body);
            self::assertStringContainsString('Eigene Notiz Anna', $body);
            self::assertStringContainsString('Samstag', $body);
            self::assertStringContainsString('09:00-13:00', $body);
            self::assertStringContainsString('Sommerfest', $body);
            self::assertStringContainsString('Teamtag', $body);
            self::assertStringNotContainsString('Berta', $body);
            self::assertStringNotContainsString('B.K.', $body);
            self::assertStringNotContainsString('08:00-16:00', $body);
            self::assertStringNotContainsString('Geheim Berta', $body);
        }
    }

    public function testOwnAreaIncludesSameAreaColleaguesOnlyAndExcludesOtherAreaAndInactive(): void
    {
        $anna = $this->makeStaff('019b1000-0000-7000-8000-000000000101', 'Anna Muster', 'A.M.', $this->areaAId, 1);
        $berta = $this->makeStaff('019b1000-0000-7000-8000-000000000102', 'Berta BereichA', 'B.A.', $this->areaAId, 2);
        $clara = $this->makeStaff('019b1000-0000-7000-8000-000000000103', 'Clara BereichB', 'C.B.', $this->areaBId, 3);
        $inaktiv = $this->makeStaff('019b1000-0000-7000-8000-000000000104', 'Dora Inaktiv', 'D.I.', $this->areaAId, 4, isActive: false);

        $rows = [
            $anna->id->toString() => new EmployeeWeekRecord($anna->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0)),
            ]),
            $berta->id->toString() => new EmployeeWeekRecord($berta->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 30, 15, 0)),
            ]),
            $clara->id->toString() => new EmployeeWeekRecord($clara->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 15, 16, 45)),
            ]),
        ];

        $content = $this->builder->build(
            scope: SchedulePublishEmailScope::OwnArea,
            facilityName: 'Kita Sonnenschein',
            isoWeek: $this->isoWeek,
            recipient: $anna,
            allStaffMembers: [$anna, $berta, $clara, $inaktiv],
            areas: [
                new FacilityAreaSummary($this->areaAId, $this->facilityId, 'Etage 1', 1),
                new FacilityAreaSummary($this->areaBId, $this->facilityId, 'Etage 2', 2),
            ],
            rowsByStaffId: $rows,
            facilityDayNotices: [],
            publishNote: null,
            publisherName: 'Planung',
        );

        self::assertSame(SchedulePublishEmailScope::OwnArea, $content->appliedScope);

        foreach ([$content->textBody, $content->htmlBody] as $body) {
            self::assertStringContainsString('Etage 1', $body);
            self::assertStringContainsString('B.A.', $body);
            self::assertStringContainsString('08:30-15:00', $body);
            // Colleague full name must NOT appear when shortName exists
            self::assertStringNotContainsString('Berta BereichA', $body);
            // Other area and inactive staff must NOT appear
            self::assertStringNotContainsString('Etage 2', $body);
            self::assertStringNotContainsString('C.B.', $body);
            self::assertStringNotContainsString('Clara', $body);
            self::assertStringNotContainsString('09:15-16:45', $body);
            self::assertStringNotContainsString('D.I.', $body);
            self::assertStringNotContainsString('Dora', $body);
            // No weekend entries -> Sa/So columns omitted
            self::assertStringNotContainsString('Sa ', $body);
            self::assertStringNotContainsString('So ', $body);
        }
    }

    public function testOwnAreaFallsBackGracefullyToOwnOnlyWhenRecipientHasNoArea(): void
    {
        $unassigned = $this->makeStaff('019b1000-0000-7000-8000-000000000101', 'Anna Springer', 'A.S.', null, 1);
        $berta = $this->makeStaff('019b1000-0000-7000-8000-000000000102', 'Berta BereichA', 'B.A.', $this->areaAId, 2);
        $otherUnassigned = $this->makeStaff('019b1000-0000-7000-8000-000000000103', 'Clara Ohne', 'C.O.', null, 3);

        $rows = [
            $unassigned->id->toString() => new EmployeeWeekRecord($unassigned->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
            ]),
            $berta->id->toString() => new EmployeeWeekRecord($berta->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 15, 0)),
            ]),
            $otherUnassigned->id->toString() => new EmployeeWeekRecord($otherUnassigned->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(10, 0, 16, 0)),
            ]),
        ];

        $content = $this->builder->build(
            scope: SchedulePublishEmailScope::OwnArea,
            facilityName: 'Kita Sonnenschein',
            isoWeek: $this->isoWeek,
            recipient: $unassigned,
            allStaffMembers: [$unassigned, $berta, $otherUnassigned],
            areas: [new FacilityAreaSummary($this->areaAId, $this->facilityId, 'Etage 1', 1)],
            rowsByStaffId: $rows,
            facilityDayNotices: [],
            publishNote: null,
            publisherName: 'Planung',
        );

        self::assertSame(SchedulePublishEmailScope::OwnOnly, $content->appliedScope);

        foreach ([$content->textBody, $content->htmlBody] as $body) {
            self::assertStringContainsString('08:00-14:00', $body);
            self::assertStringNotContainsString('B.A.', $body);
            self::assertStringNotContainsString('C.O.', $body);
            self::assertStringNotContainsString('09:00-15:00', $body);
            self::assertStringNotContainsString('10:00-16:00', $body);
        }
    }

    public function testEntireFacilityGroupsAreasAndIncludesWeekendColumnsOnlyWhenWeekendEntriesExist(): void
    {
        $anna = $this->makeStaff('019b1000-0000-7000-8000-000000000101', 'Anna Eins', 'A.E.', $this->areaAId, 1);
        $berta = $this->makeStaff('019b1000-0000-7000-8000-000000000102', 'Berta Zwei', 'B.Z.', $this->areaBId, 2);
        $springer = $this->makeStaff('019b1000-0000-7000-8000-000000000103', 'Clara Springer', 'C.S.', null, 3);

        $areas = [
            new FacilityAreaSummary($this->areaAId, $this->facilityId, 'Krippe EG', 1),
            new FacilityAreaSummary($this->areaBId, $this->facilityId, 'Elementar OG', 2),
        ];

        // 1) Weekday-only week -> NO Sa/So columns
        $weekdayRows = [
            $anna->id->toString() => new EmployeeWeekRecord($anna->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0))]),
            $berta->id->toString() => new EmployeeWeekRecord($berta->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0))]),
            $springer->id->toString() => new EmployeeWeekRecord($springer->id, [2 => new DayEntryRecord(2, new ShiftBlockRecord(9, 0, 13, 0))]),
        ];

        $weekdayContent = $this->builder->build(
            scope: SchedulePublishEmailScope::EntireFacility,
            facilityName: 'Kita Gesamt',
            isoWeek: $this->isoWeek,
            recipient: $anna,
            allStaffMembers: [$anna, $berta, $springer],
            areas: $areas,
            rowsByStaffId: $weekdayRows,
            facilityDayNotices: [],
            publishNote: null,
            publisherName: 'Leitung',
        );

        foreach ([$weekdayContent->textBody, $weekdayContent->htmlBody] as $body) {
            self::assertStringContainsString('Krippe EG', $body);
            self::assertStringContainsString('Elementar OG', $body);
            self::assertStringContainsString('Ohne Bereich', $body);
            self::assertStringContainsString('B.Z.', $body);
            self::assertStringContainsString('C.S.', $body);
            self::assertStringNotContainsString('Sa ', $body);
            self::assertStringNotContainsString('So ', $body);
        }

        // 2) Week with Saturday entry -> Sa & So columns appear!
        $weekendRows = $weekdayRows;
        $weekendRows[$berta->id->toString()] = new EmployeeWeekRecord($berta->id, [
            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0)),
            6 => new DayEntryRecord(6, new ShiftBlockRecord(10, 0, 14, 0)),
        ]);

        $weekendContent = $this->builder->build(
            scope: SchedulePublishEmailScope::EntireFacility,
            facilityName: 'Kita Gesamt',
            isoWeek: $this->isoWeek,
            recipient: $anna,
            allStaffMembers: [$anna, $berta, $springer],
            areas: $areas,
            rowsByStaffId: $weekendRows,
            facilityDayNotices: [],
            publishNote: null,
            publisherName: 'Leitung',
        );

        foreach ([$weekendContent->textBody, $weekendContent->htmlBody] as $body) {
            self::assertStringContainsString('Sa ', $body);
            self::assertStringContainsString('So ', $body);
            self::assertStringContainsString('10:00-14:00', $body);
        }
    }

    public function testDsgvoColleagueMaskingStripsAllSensitiveAbsencesPrivateNotesAndBalancesInHtmlAndText(): void
    {
        $anna = $this->makeStaff('019b1000-0000-7000-8000-000000000101', 'Anna Empfaengerin', 'A.E.', $this->areaAId, 1);

        // Colleague with sensitive codes, regular leave, private notes, MPA/private events, and balances (+12:30, 18 leave days)
        $colleague1 = new StaffMemberRecord(
            id: StaffId::fromString('019b1000-0000-7000-8000-000000000102'),
            displayName: 'Berta Vertraulich',
            personnelNumber: 'PN-9876',
            areaId: $this->areaAId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 18.0,
            carryoverLeaveDays: 4.0,
            overtimeCarryoverMinutes: 750, // +12:30
            azvDays: 2.0,
            regenerationDays: 2.0,
            sortOrder: 2,
            isActive: true,
            shortName: 'B.V.',
        );

        $colleague2 = $this->makeStaff('019b1000-0000-7000-8000-000000000103', 'Carla Zweitkollegin', 'C.Z.', $this->areaAId, 3);

        $rows = [
            $anna->id->toString() => new EmployeeWeekRecord($anna->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0)),
            ]),
            $colleague1->id->toString() => new EmployeeWeekRecord($colleague1->id, [
                1 => new DayEntryRecord(1, dayNote: 'Krank'),
                2 => new DayEntryRecord(2, dayNote: 'KK'),
                3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 14, 0), dayNote: 'W1 | Krank'),
                4 => new DayEntryRecord(4, dayNote: 'Urlaub'),
                5 => new DayEntryRecord(
                    dayOfWeek: 5,
                    block1: new ShiftBlockRecord(7, 30, 15, 30),
                    dayNote: 'Privat: Arztbesuch',
                    timesheetRemarkOverride: 'Geheimer-Timesheet-Hinweis',
                    dayEvents: [
                        new DayEventRecord(
                            id: 'evt-1',
                            templateId: null,
                            code: DayEventTemplateRecord::CODE_SPRINGEN,
                            title: 'Aushelfen / Springen',
                            startHour: 10,
                            startMinute: 0,
                            endHour: 12,
                            endMinute: 0,
                            countsInGroupCoverage: true,
                            targetAreaId: $this->areaBId,
                            note: 'Geheime-Springen-Notiz',
                            privateNote: 'Vertraulich-Private',
                        ),
                        new DayEventRecord(
                            id: 'evt-2',
                            templateId: null,
                            code: DayEventTemplateRecord::CODE_MPA,
                            title: 'MPA',
                            note: 'Geheime-MPA-Bemerkung',
                            privateNote: 'Kind-Initialen-XY',
                        ),
                    ],
                    employeeTimesheetNote: 'Streng-Vertrauliche-Mitarbeiternotiz',
                ),
            ]),
            $colleague2->id->toString() => new EmployeeWeekRecord($colleague2->id, [
                1 => new DayEntryRecord(1, dayNote: 'Kind krank'),
                2 => new DayEntryRecord(2, dayNote: 'KA'),
                3 => new DayEntryRecord(3, dayNote: 'KO'),
                4 => new DayEntryRecord(4, dayNote: 'BU'),
                5 => new DayEntryRecord(5, dayNote: 'Beschaeftigungsverbot'),
                6 => new DayEntryRecord(6, dayNote: 'Kur'),
                7 => new DayEntryRecord(7, dayNote: 'AZV'),
            ]),
        ];

        $content = $this->builder->build(
            scope: SchedulePublishEmailScope::OwnArea,
            facilityName: 'Kita Datenschutz',
            isoWeek: $this->isoWeek,
            recipient: $anna,
            allStaffMembers: [$anna, $colleague1, $colleague2],
            areas: [
                new FacilityAreaSummary($this->areaAId, $this->facilityId, 'Etage 1', 1),
                new FacilityAreaSummary($this->areaBId, $this->facilityId, 'Etage 2', 2),
            ],
            rowsByStaffId: $rows,
            facilityDayNotices: [],
            publishNote: 'Info <script>alert(1)</script>',
            publisherName: 'Leitung',
        );

        foreach ([$content->textBody, $content->htmlBody] as $body) {
            // Positive assertions: colleague shortName, neutral Abwesend, work shift window, safe operational transfer
            self::assertStringContainsString('B.V.', $body);
            self::assertStringContainsString('C.Z.', $body);
            self::assertStringContainsString('Abwesend', $body);
            self::assertStringContainsString('07:30-15:30', $body);
            self::assertStringContainsString('Springen', $body);
            self::assertStringContainsString('Etage 2', $body);

            // CRITICAL DSGVO negative assertions: NEVER reveal full name, personnel number, sick/leave reasons,
            // private notes, timesheet remarks, MPA private remarks, balances, or email addresses!
            foreach ([
                'Berta Vertraulich',
                'Carla Zweitkollegin',
                'PN-9876',
                'Krank',
                'Kind krank',
                'KK',
                'KA',
                'KO',
                'BU',
                'W1',
                'Urlaub',
                'AZV',
                'Beschaeftigungsverbot',
                'Privat: Arztbesuch',
                'Geheimer-Timesheet-Hinweis',
                'Geheime-Springen-Notiz',
                'Vertraulich-Private',
                'Geheime-MPA-Bemerkung',
                'Kind-Initialen-XY',
                'Streng-Vertrauliche-Mitarbeiternotiz',
                '12:30',
                '750',
                '18',
                '@',
            ] as $forbidden) {
                self::assertStringNotContainsString(
                    $forbidden,
                    $body,
                    sprintf('DSGVO leak detected: "%s" must NEVER appear in published schedule email!', $forbidden),
                );
            }

            self::assertDoesNotMatchRegularExpression('/\bKur\b/', $body);
        }

        // HTML escaping verification (zero raw script injection)
        self::assertStringNotContainsString('<script>', $content->htmlBody);
        self::assertStringContainsString('&lt;script&gt;', $content->htmlBody);
    }

    public function testBundledEmailCombinesMultipleWeeksChronologicallyWithStrictDsgvoMasking(): void
    {
        $anna = $this->makeStaff('019b1000-0000-7000-8000-000000000101', 'Anna Empfaengerin', 'A.E.', $this->areaAId, 1);
        $berta = $this->makeStaff('019b1000-0000-7000-8000-000000000102', 'Berta Geheimname', 'B.G.', $this->areaAId, 2);

        $kw02 = new IsoWeek(2027, 2);
        $kw03 = new IsoWeek(2027, 3);

        $rowsKw02 = [
            $anna->id->toString() => new EmployeeWeekRecord($anna->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0), dayNote: 'Eigene Notiz KW02'),
            ]),
            $berta->id->toString() => new EmployeeWeekRecord($berta->id, [
                1 => new DayEntryRecord(1, null, dayNote: 'Kind krank'),
                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 15, 0)),
            ]),
        ];

        $rowsKw03 = [
            $anna->id->toString() => new EmployeeWeekRecord($anna->id, [
                3 => new DayEntryRecord(3, new ShiftBlockRecord(9, 0, 16, 30), dayNote: 'Eigene Notiz KW03'),
            ]),
            $berta->id->toString() => new EmployeeWeekRecord($berta->id, [
                3 => new DayEntryRecord(3, null, dayNote: 'Beschaeftigungsverbot', timesheetRemarkOverride: 'Geheim-Override'),
                4 => new DayEntryRecord(4, new ShiftBlockRecord(10, 0, 17, 0)),
            ]),
        ];

        // Pass KW 03 before KW 02 intentionally to assert chronological sorting
        $content = $this->builder->buildBundled(
            scope: SchedulePublishEmailScope::OwnArea,
            facilityName: 'Kita Nordlicht',
            weekSections: [
                new PublishedWeekEmailSection(
                    isoWeek: $kw03,
                    rowsByStaffId: $rowsKw03,
                    facilityDayNotices: [5 => 'Elterncafe'],
                    changeSummary: 'Mi: 09:00-16:30 statt 08:00-15:00',
                    wasRepublish: true,
                ),
                new PublishedWeekEmailSection(
                    isoWeek: $kw02,
                    rowsByStaffId: $rowsKw02,
                    facilityDayNotices: [1 => 'Jahresstart'],
                    changeSummary: null,
                    wasRepublish: false,
                ),
            ],
            recipient: $anna,
            allStaffMembers: [$anna, $berta],
            areas: [new FacilityAreaSummary($this->areaAId, $this->facilityId, 'Sonnengruppe', 1)],
            publishNote: 'Bitte beide Wochen beachten.',
            publisherName: 'Leitung Nord',
        );

        self::assertSame(SchedulePublishEmailScope::OwnArea, $content->appliedScope);

        foreach ([$content->textBody, $content->htmlBody] as $body) {
            $posKw02 = strpos($body, 'KW 02/2027');
            $posKw03 = strpos($body, 'KW 03/2027');
            self::assertIsInt($posKw02);
            self::assertIsInt($posKw03);
            self::assertLessThan($posKw03, $posKw02, 'Bundled email must render weeks in chronological order.');

            self::assertStringContainsString('07:30-14:00', $body);
            self::assertStringContainsString('09:00-16:30', $body);
            self::assertStringContainsString('Eigene Notiz KW02', $body);
            self::assertStringContainsString('Eigene Notiz KW03', $body);
            self::assertStringContainsString('Jahresstart', $body);
            self::assertStringContainsString('Elterncafe', $body);
            self::assertStringContainsString('Bitte beide Wochen beachten.', $body);
            self::assertStringContainsString('Mi: 09:00-16:30 statt 08:00-15:00', $body);
            self::assertStringContainsString('B.G.', $body);
            self::assertStringContainsString('Abwesend', $body);
            self::assertStringContainsString('08:00-15:00', $body);
            self::assertStringContainsString('10:00-17:00', $body);

            foreach (['Berta Geheimname', 'Kind krank', 'Beschaeftigungsverbot', 'Geheim-Override', '@'] as $forbidden) {
                self::assertStringNotContainsString(
                    $forbidden,
                    $body,
                    sprintf('DSGVO leak in bundled email: "%s" must NEVER appear.', $forbidden),
                );
            }
        }
    }

    public function testBundledEmailWithSingleWeekDelegatesCleanlyToSingleWeekLayout(): void
    {
        $anna = $this->makeStaff('019b1000-0000-7000-8000-000000000101', 'Anna Muster', 'A.M.', $this->areaAId, 1);
        $rows = [
            $anna->id->toString() => new EmployeeWeekRecord($anna->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
            ]),
        ];

        $single = $this->builder->build(
            scope: SchedulePublishEmailScope::OwnOnly,
            facilityName: 'Kita Test',
            isoWeek: $this->isoWeek,
            recipient: $anna,
            allStaffMembers: [$anna],
            areas: [],
            rowsByStaffId: $rows,
            facilityDayNotices: [],
            publishNote: null,
            publisherName: 'Planer',
        );

        $bundled = $this->builder->buildBundled(
            scope: SchedulePublishEmailScope::OwnOnly,
            facilityName: 'Kita Test',
            weekSections: [
                new PublishedWeekEmailSection(
                    isoWeek: $this->isoWeek,
                    rowsByStaffId: $rows,
                ),
            ],
            recipient: $anna,
            allStaffMembers: [$anna],
            areas: [],
            publishNote: null,
            publisherName: 'Planer',
        );

        self::assertSame($single->textBody, $bundled->textBody);
        self::assertSame($single->htmlBody, $bundled->htmlBody);
        self::assertSame($single->appliedScope, $bundled->appliedScope);
    }

    private function makeStaff(
        string $id,
        string $displayName,
        ?string $shortName,
        ?AreaId $areaId,
        int $sortOrder,
        bool $isActive = true,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: StaffId::fromString($id),
            displayName: $displayName,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: $isActive,
            shortName: $shortName,
        );
    }

    public function testCustomSensitiveCodeIsStrictlyMaskedAsAbwesendForColleaguesInEmails(): void
    {
        $customCatalog = ScheduleCodeCatalog::merge(
            facilityCodes: [
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000501',
                    code: 'K-CUSTOM',
                    fullName: 'Medizinischer Sonderfall',
                    effect: ScheduleCodeEffect::PaidNeutralDay,
                    counter: ScheduleCodeCounter::Krank,
                    counterDelta: 1.0,
                    absenceFraction: 1.0,
                    isSensitive: true,
                    origin: ScheduleCodeOrigin::Facility,
                ),
            ],
        );

        $anna = $this->makeStaff('019b1000-0000-7000-8000-000000000511', 'Anna Empfaengerin', 'A.E.', $this->areaAId, 1);
        $berta = $this->makeStaff('019b1000-0000-7000-8000-000000000512', 'Berta Kollegin', 'B.K.', $this->areaAId, 2);

        $rows = [
            $anna->id->toString() => new EmployeeWeekRecord($anna->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0)),
            ]),
            $berta->id->toString() => new EmployeeWeekRecord($berta->id, [
                1 => new DayEntryRecord(1, null, dayNote: 'K-CUSTOM'),
            ]),
        ];

        $content = $this->builder->build(
            scope: SchedulePublishEmailScope::OwnArea,
            facilityName: 'Kita Sonnenschein',
            isoWeek: new IsoWeek(2026, 20),
            recipient: $anna,
            allStaffMembers: [$anna, $berta],
            areas: [new FacilityAreaSummary($this->areaAId, $this->facilityId, 'Etage 1', 1)],
            rowsByStaffId: $rows,
            facilityDayNotices: [],
            publishNote: null,
            publisherName: 'Leitung',
            customCatalog: $customCatalog,
        );

        foreach ([$content->textBody, $content->htmlBody] as $body) {
            self::assertStringContainsString('B.K.', $body);
            self::assertStringContainsString('Abwesend', $body);
            self::assertStringNotContainsString('K-CUSTOM', $body);
            self::assertStringNotContainsString('Medizinischer Sonderfall', $body);
        }
    }
}
