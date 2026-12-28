<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;

final class PinnedReleaseAndCompactLiveWarningsWorkflowTest extends DatabaseWebTestCase
{
    public function testEmptyAndAutoCellsAreNotPinnedReleasedCellsPersistAndFillRemainingReplansThem(): void
    {
        $facility = $this->createFacility('Kita Pin Release', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Muster',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            isKeyHolder: true,
        ));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Dora Muster',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            isKeyHolder: true,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $earlyTypeId = $baseConfig->shiftTypes[0]->id;
        $coreTypeId = $baseConfig->shiftTypes[2]->id;
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord(
                id: 'rule-early',
                name: 'Fruehdienst (Mindestbesetzung)',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $earlyTypeId,
                startHour: 6,
                startMinute: 15,
                endHour: 7,
                endMinute: 30,
                minStaff: 1,
                idealStaff: null,
                maxStaff: null,
                minQualifiedAdults: 1,
                requireKeyHolder: true,
            ),
            new StaffingRuleRecord(
                id: 'rule-core',
                name: 'Kernzeit',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $coreTypeId,
                startHour: 8,
                startMinute: 0,
                endHour: 14,
                endMinute: 0,
                minStaff: 2,
                idealStaff: null,
                maxStaff: null,
                minQualifiedAdults: 1,
                requireKeyHolder: false,
            ),
        ]);
        $workspaceRepo->save($snapshot->withAutomationConfig($config));

        $leitung = $this->createUser(
            email: 'leitung-pin-release@example.test',
            displayName: 'Leitung Pin',
            plainPassword: 'PasswordPin123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $weekUrl = sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        // 1. Fresh empty week: NO cell is pinned, all [data-pinned-badge] carry hidden, bulk-unpin is hidden, toolbar fill button exists
        self::assertSame('0', $crawler->filter('[data-schedule-matrix]')->attr('data-pinned-count'));
        self::assertSelectorExists('[data-schedule-fill-remaining-toolbar]');
        self::assertSelectorExists('#schedule-unpin-week-dialog');
        self::assertNotNull($crawler->filter('[data-planning-unpin-all]')->attr('hidden'));

        $allDayCells = $crawler->filter('[data-day-cell]');
        self::assertGreaterThanOrEqual(10, $allDayCells->count());
        foreach ($allDayCells as $cellNode) {
            self::assertInstanceOf(\DOMElement::class, $cellNode);
            self::assertSame('auto', $cellNode->getAttribute('data-planning-status'));
            self::assertSame('0', $cellNode->getAttribute('data-auto-generated'));
        }
        foreach ($crawler->filter('[data-pinned-badge]') as $badgeNode) {
            self::assertInstanceOf(\DOMElement::class, $badgeNode);
            self::assertTrue($badgeNode->hasAttribute('hidden'), 'Empty cells must keep [data-pinned-badge] hidden.');
        }

        // 2. Compact, day-grouped Live-Hinweise with deduplicated scope & time window and accessible popovers
        $livePanel = $crawler->filter('[data-schedule-live-warnings]');
        self::assertCount(1, $livePanel);
        self::assertSame('warnings', $livePanel->attr('data-warning-state'));
        self::assertSame('10', $livePanel->attr('data-warning-count'));
        self::assertCount(5, $livePanel->filter('[data-live-warning-day]'));

        $monRow = $livePanel->filter('[data-live-warning-day="1"]');
        self::assertStringContainsString('Mo:', $monRow->text());
        $monChips = $monRow->filter('[data-live-warning-chip]');
        self::assertCount(2, $monChips);
        self::assertSame('Fruehdienst (0/1)', trim($monChips->eq(0)->text()));
        self::assertSame('Kernzeit (0/2)', trim($monChips->eq(1)->text()));

        $firstPopover = $monRow->filter('[data-info-tip-panel]')->eq(0);
        $firstPopoverNode = $firstPopover->getNode(0);
        self::assertInstanceOf(\DOMElement::class, $firstPopoverNode);
        self::assertTrue($firstPopoverNode->hasAttribute('hidden'));
        $popoverText = trim(preg_replace('/\s+/', ' ', $firstPopover->text()) ?? '');
        self::assertStringContainsString(
            'Gesamthaus, 06:15-07:30: Es fehlen 1 Person, 1 qual. Fach-/Ergaenzungskraft und 1 Schluesseltraeger.',
            $popoverText,
        );
        self::assertSame(1, substr_count($popoverText, '06:15-07:30'), 'Time range must never be duplicated.');
        self::assertSame(1, substr_count($popoverText, 'Gesamthaus'), 'Scope label must never be duplicated.');

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // 3. Save manual (Mon), pinned (Tue), and auto (Wed) shifts -> verify only Tue shows Fixiert
        $this->client->request(
            'POST',
            $weekUrl.'/save',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'detailLevel' => 6,
                'rows' => [
                    [
                        'staffId' => $ma1->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '06:15', 'block1End' => '14:45', 'planningStatus' => 'manual'],
                            '2' => ['dayOfWeek' => 2, 'block1Start' => '09:00', 'block1End' => '17:30', 'planningStatus' => 'pinned'],
                            '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '16:30', 'autoGenerated' => true, 'planningStatus' => 'auto'],
                        ],
                    ],
                    [
                        'staffId' => $ma2->id->toString(),
                        'days' => [],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $reloaded = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('1', $reloaded->filter('[data-schedule-matrix]')->attr('data-pinned-count'));
        self::assertNull($reloaded->filter('[data-planning-unpin-all]')->attr('hidden'));

        $ma1Mon = $reloaded->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="1"]', $ma1->id->toString()));
        $ma1Tue = $reloaded->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="2"]', $ma1->id->toString()));
        $ma1Wed = $reloaded->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="3"]', $ma1->id->toString()));
        $ma1Thu = $reloaded->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="4"]', $ma1->id->toString()));

        self::assertSame('manual', $ma1Mon->attr('data-planning-status'));
        self::assertNotNull($ma1Mon->filter('[data-pinned-badge]')->attr('hidden'));
        self::assertSame('pinned', $ma1Tue->attr('data-planning-status'));
        self::assertNull($ma1Tue->filter('[data-pinned-badge]')->attr('hidden'));
        self::assertSame('auto', $ma1Wed->attr('data-planning-status'));
        self::assertNotNull($ma1Wed->filter('[data-pinned-badge]')->attr('hidden'));
        self::assertSame('auto', $ma1Thu->attr('data-planning-status'));
        self::assertNotNull($ma1Thu->filter('[data-pinned-badge]')->attr('hidden'));

        // 4. Release BOTH manual (Mon) and pinned (Tue) cells back to auto -> persists cleanly across reload!
        $this->client->request(
            'POST',
            $weekUrl.'/save',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'detailLevel' => 6,
                'rows' => [
                    [
                        'staffId' => $ma1->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '06:15', 'block1End' => '14:45', 'planningStatus' => 'auto', 'autoGenerated' => true],
                            '2' => ['dayOfWeek' => 2, 'block1Start' => '09:00', 'block1End' => '17:30', 'planningStatus' => 'auto', 'autoGenerated' => true],
                            '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '16:30', 'planningStatus' => 'auto', 'autoGenerated' => true],
                        ],
                    ],
                    [
                        'staffId' => $ma2->id->toString(),
                        'days' => [],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $afterRelease = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('0', $afterRelease->filter('[data-schedule-matrix]')->attr('data-pinned-count'));
        self::assertNotNull($afterRelease->filter('[data-planning-unpin-all]')->attr('hidden'));
        self::assertSame('auto', $afterRelease->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="1"]', $ma1->id->toString()))->attr('data-planning-status'));
        self::assertSame('auto', $afterRelease->filter(sprintf('[data-day-cell][data-staff-id="%s"][data-day="2"]', $ma1->id->toString()))->attr('data-planning-status'));

        // 5. fill-remaining with replaceAutoGenerated=true fills/replans released cells (Mon & Tue) cleanly
        $this->client->request(
            'POST',
            $weekUrl.'/fill-remaining',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'detailLevel' => 6,
                'replaceAutoGenerated' => true,
                'variationSeed' => 1,
                'rows' => [
                    [
                        'staffId' => $ma1->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '06:15', 'block1End' => '14:45', 'planningStatus' => 'auto'],
                            '2' => ['dayOfWeek' => 2, 'block1Start' => '09:00', 'block1End' => '17:30', 'planningStatus' => 'auto'],
                        ],
                    ],
                    [
                        'staffId' => $ma2->id->toString(),
                        'days' => [],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, assignedShiftsCount: int, preservedManualShiftsCount: int, schedule: array{rows: list<array<string, mixed>>}} $fillData */
        $fillData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($fillData['ok']);
        self::assertSame(0, $fillData['preservedManualShiftsCount'], 'Released cells must NOT be treated as protected manual/pinned shifts.');
        self::assertGreaterThan(0, $fillData['assignedShiftsCount']);

        // Confirm MA1 Tue was replanned as auto (not frozen at pinned)
        $filledRowsById = [];
        foreach ($fillData['schedule']['rows'] as $row) {
            $filledRowsById[$row['staffId']] = $row;
        }
        self::assertSame('auto', $filledRowsById[$ma1->id->toString()]['days']['2']['planningStatus']);
        self::assertNotNull($filledRowsById[$ma1->id->toString()]['days']['2']['block1']);
    }
}
