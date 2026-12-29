<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use Symfony\Component\Uid\Uuid;

final class DayDetailsAndCompositeNotesTest extends DatabaseWebTestCase
{
    public function testCompositePipeSeparatedNotesAcrossSaveMaskingTimesheetAndAutoScheduler(): void
    {
        $facility = $this->createFacility('Kita Kombi-Notizen 10B2', FacilityType::Kita, 2026);
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Mitte', 1);
        $this->entityManager->flush();

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $automationConfig = new AutomationConfigRecord(
            shiftTypes: [
                new ShiftTypeRecord(
                    id: 'st-early',
                    code: 'FD',
                    name: 'Fruehdienst',
                    startHour: 8,
                    startMinute: 0,
                    endHour: 16,
                    endMinute: 30,
                ),
            ],
            staffingRules: [
                new StaffingRuleRecord(
                    id: 'rule-mid',
                    name: 'Kernzeit',
                    areaId: $areaId,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: null,
                    startHour: 8,
                    startMinute: 0,
                    endHour: 16,
                    endMinute: 0,
                    minStaff: 1,
                ),
            ],
        );

        $this->seedWorkspace(
            facility: $facility,
            areas: [new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Mitte', 1)],
            staffMembers: [
                $this->makeStaff($staffAId, 'Anna Alpha', 'PN-10B2-1', 'A.A.', $areaId, 1, 40.0),
                $this->makeStaff($staffBId, 'Bernd Beta', 'PN-10B2-2', 'B.B.', $areaId, 2, 40.0),
            ],
            weeks: [],
            automationConfig: $automationConfig,
        );

        $leitung = $this->createUser(
            email: 'leitung.10b2@example.test',
            displayName: 'Leitung 10B2',
            plainPassword: 'Password1234!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $colleague = $this->createUser(
            email: 'bernd.10b2@example.test',
            displayName: 'Bernd Beta',
            plainPassword: 'Password1234!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffBId,
        );

        $this->loginUserWithMfa($leitung);

        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        self::assertNotSame('', $csrfToken);

        // Save composite |-separated notes for Anna Alpha
        $savePayload = [
            'selectedAreaId' => null,
            'detailLevel' => 6,
            'rows' => [
                [
                    'staffId' => $staffAId->toString(),
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'dayNote' => 'W1 | Urlaub',
                        ],
                        '2' => [
                            'dayOfWeek' => 2,
                            'dayNote' => 'Springer Mitte | Krank',
                        ],
                        '3' => [
                            'dayOfWeek' => 3,
                            'block1Start' => '08:00',
                            'block1End' => '16:30',
                            'dayNote' => 'MPA | DB | Jour-Fixe',
                        ],
                        '4' => [
                            'dayOfWeek' => 4,
                            'block1Start' => '08:00',
                            'block1End' => '16:30',
                            'dayNote' => 'ohnePause | Dienstberatung',
                        ],
                        '5' => [
                            'dayOfWeek' => 5,
                            'block1Start' => '08:00',
                            'block1End' => '12:00',
                            'dayNote' => 'W1 | Urlaub 0,5',
                        ],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            $weekUrl.'/save',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $saveJson */
        $saveJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($saveJson['ok']);
        $annaRow = $saveJson['schedule']['rows'][0];

        // Leave deducted 1.0 (Day 1) + 0.5 (Day 5) = 1.5 -> 28.50 remaining
        self::assertSame(28.5, $annaRow['remainingLeaveDays']);
        // Sick counter K incremented by 1 ("Springer Mitte | Krank")
        self::assertSame(1, $annaRow['annualCounters']['krank']);
        // Keyword color highlighting matches composite tokens
        self::assertSame('vacation', $annaRow['days']['1']['colorKey']);
        self::assertSame('sickness', $annaRow['days']['2']['colorKey']);
        // Day 3 ("MPA | DB | Jour-Fixe"): normal 30m break -> 480m net
        self::assertSame(30, $annaRow['days']['3']['totalBreakMinutes']);
        self::assertSame(480, $annaRow['days']['3']['netMinutes']);
        // Day 4 ("ohnePause | Dienstberatung"): 0m break -> 510m net
        self::assertSame(0, $annaRow['days']['4']['totalBreakMinutes']);
        self::assertSame(510, $annaRow['days']['4']['netMinutes']);
        // Day 5 ("W1 | Urlaub 0,5" + 4h work): 0m break -> 480m net
        self::assertSame(480, $annaRow['days']['5']['netMinutes']);

        // Auto-Scheduler / fill-remaining must protect "W1 | Urlaub" & "Springer Mitte | Krank" and never assign shifts there
        $this->client->request(
            'POST',
            $weekUrl.'/fill-remaining',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $fillJson */
        $fillJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($fillJson['ok']);
        self::assertGreaterThanOrEqual(2, $fillJson['preservedAbsencesCount']);
        $filledAnnaRow = $fillJson['schedule']['rows'][0];
        self::assertNull($filledAnnaRow['days']['1']['block1']);
        self::assertSame('W1 | Urlaub', $filledAnnaRow['days']['1']['dayNote']);
        self::assertNull($filledAnnaRow['days']['2']['block1']);
        self::assertSame('Springer Mitte | Krank', $filledAnnaRow['days']['2']['dayNote']);

        // Release KW 10 so completed-month timesheet, employee schedule, and area report reflect published shifts
        $publishCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($publishCrawler->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();

        // Monthly Timesheet expands each |-separated token individually
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facility->getIdString(), $staffAId->toString()),
        );
        self::assertResponseIsSuccessful();
        $timesheetHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Mittelbare paed. Arbeit | Dienstberatung | Jour-Fixe', $timesheetHtml);
        self::assertStringContainsString('W1 | Urlaub', $timesheetHtml);
        self::assertStringContainsString('Springer Mitte | Krank', $timesheetHtml);

        // Uninvolved ROLE_MITARBEITER sees ALL colleague absences ("Springer Mitte | Krank" AND "W1 | Urlaub")
        // uniformly masked to "Abwesend" (prevents S1-03 "Abwesend = Sick" side-channel!)
        $this->loginUserWithMfa($colleague);
        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $colleagueWeekHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Abwesend', $colleagueWeekHtml);
        self::assertStringNotContainsString('Springer Mitte | Krank', $colleagueWeekHtml);
        self::assertStringNotContainsString('Springer Mitte', $colleagueWeekHtml);
        self::assertStringNotContainsString('W1 | Urlaub', $colleagueWeekHtml);

        // Area schedule also masks composite sick note cleanly
        $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/10', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $colleagueAreaHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Abwesend', $colleagueAreaHtml);
        self::assertStringNotContainsString('Springer Mitte', $colleagueAreaHtml);
    }

    public function testThreeActualCorrectionBlocksAndSpaciousDialogEndToEndWithDbAndZipRoundtrip(): void
    {
        $facility = $this->createFacility('Hort Ist-3Bloecke 10B2', FacilityType::Hort, 2026);
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Hort Sued', 1);
        $this->entityManager->flush();

        $staffId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $this->seedWorkspace(
            facility: $facility,
            areas: [new FacilityAreaSummary($areaId, $facility->getId(), 'Hort Sued', 1)],
            staffMembers: [
                $this->makeStaff($staffId, 'Clara Drei', 'PN-10B2-3', 'C.D.', $areaId, 1, 40.0),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 10,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        );

        $leitung = $this->createUser(
            email: 'leitung.3actual@example.test',
            displayName: 'Leitung Ist3',
            plainPassword: 'Password1234!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        // 1) Open week schedule and verify spacious redesigned Day Details <dialog> controls exist
        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        self::assertSelectorExists('#day-detail-dialog.schedule-day-detail-dialog');
        self::assertSelectorExists('#day-detail-dialog .schedule-dialog-header');
        self::assertSelectorExists('#day-detail-dialog .schedule-dialog-body');
        self::assertSelectorExists('#day-detail-dialog .schedule-dialog-footer');
        self::assertSelectorExists('#day-detail-dialog [data-dialog-field="block1Start"]');
        self::assertSelectorExists('#day-detail-dialog [data-dialog-field="dayNote"]');
        self::assertSelectorExists('#day-detail-dialog [data-note-append-select]');
        self::assertSelectorExists('#day-detail-dialog [data-note-append-btn]');
        self::assertSelectorExists('#day-detail-dialog [data-dialog-field="timesheetRemarkOverride"]');
        self::assertSelectorExists('#day-detail-dialog [data-actual-details]');
        self::assertSelectorExists('#day-detail-dialog [data-actual-additional-block-add]');

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        self::assertNotSame('', $csrfToken);

        // 2) Preview 3-block actual correction -> exact 9h15 (555m) net, 0m extra break, concise matrix badge
        $threeActualPayload = [
            'selectedAreaId' => null,
            'detailLevel' => 4,
            'rows' => [
                [
                    'staffId' => $staffId->toString(),
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '08:00',
                            'block1End' => '14:00',
                            'dayNote' => 'DB',
                            'timesheetRemarkOverride' => 'Sonderdienst bestaetigt',
                            'actualBlock1Start' => '07:30',
                            'actualBlock1End' => '13:30',
                            'actualBlock2Start' => '14:00',
                            'actualBlock2End' => '16:00',
                            'actualAdditionalBlocks' => [
                                ['start' => '16:15', 'end' => '17:30'],
                            ],
                            'actualCorrectionReason' => 'Elternabend und Dienstberatung',
                        ],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            $weekUrl.'/preview',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($threeActualPayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $previewJson */
        $previewJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $previewDay = $previewJson['schedule']['rows'][0]['days']['1'];
        self::assertSame('08:00', $previewDay['block1']['start']);
        self::assertSame('14:00', $previewDay['block1']['end']);
        self::assertSame('07:30', $previewDay['actualBlock1']['start']);
        self::assertSame('13:30', $previewDay['actualBlock1']['end']);
        self::assertSame('14:00', $previewDay['actualBlock2']['start']);
        self::assertSame('16:00', $previewDay['actualBlock2']['end']);
        self::assertCount(1, $previewDay['actualAdditionalBlocks']);
        self::assertSame('16:15', $previewDay['actualAdditionalBlocks'][0]['start']);
        self::assertSame('17:30', $previewDay['actualAdditionalBlocks'][0]['end']);
        self::assertSame('Ist: 07:30-13:30, 14:00-16:00 +1', $previewDay['actualSummaryLabel']);
        self::assertSame(555, $previewDay['netMinutes']);
        self::assertSame(0, $previewDay['totalBreakMinutes']);
        self::assertSame('Sonderdienst bestaetigt', $previewDay['timesheetRemarkOverride']);

        // 3) Overlapping 3rd actual block must be rejected with HTTP 422 on /save
        $overlappingPayload = $threeActualPayload;
        $overlappingPayload['rows'][0]['days']['1']['actualAdditionalBlocks'] = [
            ['start' => '15:45', 'end' => '17:30'],
        ];
        $this->client->request(
            'POST',
            $weekUrl.'/save',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($overlappingPayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(422);

        // 4) Save valid 3-block actual correction
        $this->client->request(
            'POST',
            $weekUrl.'/save',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($threeActualPayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // 5) Reload weekly schedule, verify concise matrix badge + data attributes, and release week for completed-month timesheet
        $reloadedWeek = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-actual-summary]', 'Ist: 07:30-13:30, 14:00-16:00 +1');
        $reloadedHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('16:15', $reloadedHtml);
        self::assertStringContainsString('17:30', $reloadedHtml);
        self::assertStringContainsString('Sonderdienst bestaetigt', $reloadedHtml);
        $this->client->submit($reloadedWeek->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();

        // 6) Verify DB persistence AND snapshot serializer roundtrip preserve all 3 actual blocks & original plan
        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $savedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($savedSnapshot);

        /** @var WorkspaceSnapshotSerializer $serializer */
        $serializer = static::getContainer()->get(WorkspaceSnapshotSerializer::class);
        $decodedSnapshot = $serializer->fromArray($serializer->toArray($savedSnapshot));

        $decodedMonday = $decodedSnapshot->weeks[0]->employeeRows[0]->days[1];
        self::assertNotNull($decodedMonday->block1);
        self::assertSame(8, $decodedMonday->block1->startHour);
        self::assertSame(14, $decodedMonday->block1->endHour);
        self::assertNotNull($decodedMonday->actualBlock1);
        self::assertSame(7, $decodedMonday->actualBlock1->startHour);
        self::assertSame(30, $decodedMonday->actualBlock1->startMinute);
        self::assertNotNull($decodedMonday->actualBlock2);
        self::assertSame(14, $decodedMonday->actualBlock2->startHour);
        self::assertSame(16, $decodedMonday->actualBlock2->endHour);
        self::assertCount(1, $decodedMonday->actualAdditionalBlocks);
        self::assertSame(16, $decodedMonday->actualAdditionalBlocks[0]->startHour);
        self::assertSame(15, $decodedMonday->actualAdditionalBlocks[0]->startMinute);
        self::assertSame(17, $decodedMonday->actualAdditionalBlocks[0]->endHour);
        self::assertSame(30, $decodedMonday->actualAdditionalBlocks[0]->endMinute);
        self::assertSame('Sonderdienst bestaetigt', $decodedMonday->timesheetRemarkOverride);

        // 7) Verify Monthly Timesheet displays all 3 actual blocks, exact 09:15 net hours, and Plan note
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facility->getIdString(), $staffId->toString()),
        );
        self::assertResponseIsSuccessful();
        $timesheetHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('07:30', $timesheetHtml);
        self::assertStringContainsString('13:30', $timesheetHtml);
        self::assertStringContainsString('14:00', $timesheetHtml);
        self::assertStringContainsString('16:00', $timesheetHtml);
        self::assertStringContainsString('16:15-17:30', $timesheetHtml);
        self::assertStringContainsString('09:15', $timesheetHtml);
        self::assertStringContainsString('Plan: 08:00-14:00 (Ist-Korrektur)', $timesheetHtml);
        self::assertStringContainsString('Elternabend und Dienstberatung', $timesheetHtml);
        self::assertStringContainsString('Sonderdienst bestaetigt', $timesheetHtml);
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     * @param list<StaffMemberRecord>   $staffMembers
     * @param list<WeekScheduleRecord>  $weeks
     */
    private function seedWorkspace(
        FacilityEntity $facility,
        array $areas,
        array $staffMembers,
        array $weeks,
        ?AutomationConfigRecord $automationConfig = null,
    ): void {
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: $facility->getPlanningYear(),
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: $staffMembers,
            weeks: $weeks,
            automationConfig: $automationConfig,
        );

        $workspaceRepo->save($snapshot);
    }

    private function makeStaff(
        StaffId $id,
        string $displayName,
        string $personnelNumber,
        ?string $shortName,
        AreaId $areaId,
        int $sortOrder,
        float $weeklyHours = 40.0,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $displayName,
            personnelNumber: $personnelNumber,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
            shortName: $shortName,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        );
    }
}
