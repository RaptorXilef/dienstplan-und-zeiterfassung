<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;

final class CustomScheduleCodesAndLegendWorkflowTest extends DatabaseWebTestCase
{
    public function testEndToEndCarrierInheritanceRbacCustomCssCalculationsLegendAndDsgvoMasking(): void
    {
        $carrier = $this->createCarrier('Traegerverbund Regenbogen');
        $facility = $this->createFacility(
            name: 'Kita Regenbogen',
            type: FacilityType::Kita,
            planningYear: 2026,
            storageMode: FacilityStorageMode::Database,
            carrierId: $carrier->getId(),
        );

        $staffAnnaId = StaffId::fromString('019b14c0-0000-7000-8000-000000000001');
        $staffBertaId = StaffId::fromString('019b14c0-0000-7000-8000-000000000002');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepository */
        $workspaceRepository = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepository->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffAnnaId,
                    displayName: 'Anna Planerin',
                    personnelNumber: 'A-100',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 2.0,
                    regenerationDays: 2.0,
                    sortOrder: 1,
                    isActive: true,
                    shortName: 'A.P.',
                ),
                new StaffMemberRecord(
                    id: $staffBertaId,
                    displayName: 'Berta Kollegin',
                    personnelNumber: 'B-200',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 2.0,
                    regenerationDays: 2.0,
                    sortOrder: 2,
                    isActive: true,
                    shortName: 'B.K.',
                ),
            ],
        ));

        $carrierUser = $this->createUser(
            email: 'carrier-14c@example.test',
            displayName: 'Traeger Leitung',
            plainPassword: 'Password12345!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $leitungUser = $this->createUser(
            email: 'leitung-14c@example.test',
            displayName: 'Kita Leitung',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $planerUser = $this->createUser(
            email: 'planer-14c@example.test',
            displayName: 'Planer Test',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );
        $employeeUser = $this->createUser(
            email: 'anna-14c@example.test',
            displayName: 'Anna Planerin',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAnnaId,
        );

        // 1. Carrier creates custom code FOBI (PaidNeutralDay, #1d4ed8 / #dbeafe)
        $this->loginUserWithMfa($carrierUser);
        $carrierPageUrl = sprintf('/carriers/%s/schedule-codes', $carrier->getIdString());
        $crawler = $this->client->request('GET', $carrierPageUrl);
        self::assertResponseIsSuccessful();

        $carrierForm = $crawler->selectButton('Traeger-Code anlegen')->form([
            'code' => 'FOBI',
            'full_name' => 'Fortbildung extern',
            'effect' => ScheduleCodeEffect::PaidNeutralDay->value,
            'counter' => ScheduleCodeCounter::None->value,
            'factor' => '1.0',
            'use_custom_text_color' => '1',
            'text_color_hex' => '#1d4ed8',
            'use_custom_bg_color' => '1',
            'badge_background_hex' => '#dbeafe',
        ]);
        $this->client->submit($carrierForm);
        self::assertResponseRedirects($carrierPageUrl);

        /** @var ScheduleCodeTemplateRepositoryInterface $templateRepository */
        $templateRepository = static::getContainer()->get(ScheduleCodeTemplateRepositoryInterface::class);
        $carrierTemplates = $templateRepository->findByCarrierId($carrier->getId());
        self::assertCount(1, $carrierTemplates);
        $carrierFobiEntity = $carrierTemplates[0];
        self::assertSame('FOBI', $carrierFobiEntity->getCode());
        self::assertSame('Fortbildung extern', $carrierFobiEntity->getFullName());

        // 2. Mitarbeiter and Planer MUST receive 403 Forbidden on /settings/schedule-codes
        $facilityCodesUrl = sprintf('/facilities/%s/settings/schedule-codes', $facility->getIdString());

        $this->loginUserWithMfa($employeeUser);
        $this->client->request('GET', $facilityCodesUrl);
        self::assertResponseStatusCodeSame(403);

        $this->loginUserWithMfa($planerUser);
        $this->client->request('GET', $facilityCodesUrl);
        self::assertResponseStatusCodeSame(403);

        // 3. Facility Leitung sees Carrier's FOBI as inherited & non-deletable
        $this->loginUserWithMfa($leitungUser);
        $crawler = $this->client->request('GET', $facilityCodesUrl);
        self::assertResponseIsSuccessful();
        $facilityPageHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('FOBI', $facilityPageHtml);
        self::assertStringContainsString('Fortbildung extern', $facilityPageHtml);
        self::assertStringContainsString('Vom Traeger vorgegeben - nicht loeschbar', $facilityPageHtml);
        self::assertStringNotContainsString(sprintf('/schedule-codes/%s/delete', $carrierFobiEntity->getId()), $facilityPageHtml);

        // Extract valid facility CSRF token from the create form to attempt a forged delete of Carrier's FOBI
        $facilityCsrfToken = (string) $crawler->filter('form[data-schedule-code-form="facility-code-create"] input[name="_token"]')->attr('value');
        self::assertNotSame('', $facilityCsrfToken);

        // Forged POST delete against Carrier's FOBI MUST return 403 Forbidden and leave FOBI intact!
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/settings/schedule-codes/%s/delete', $facility->getIdString(), $carrierFobiEntity->getId()),
            ['_token' => $facilityCsrfToken],
        );
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($templateRepository->findById($carrierFobiEntity->getId()));

        // Facility Leitung attempting to create colliding FOBI gets clear German error message
        $crawler = $this->client->request('GET', $facilityCodesUrl);
        $collisionForm = $crawler->selectButton('Einrichtungs-Code anlegen')->form([
            'code' => 'FOBI',
            'full_name' => 'Eigene Kollision',
            'effect' => ScheduleCodeEffect::HintOnly->value,
        ]);
        $this->client->submit($collisionForm);
        self::assertResponseRedirects($facilityCodesUrl);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Dieses Kuerzel ist bereits durch den Traeger vorgegeben.');

        // 4. Facility Leitung creates TEAM (#7c2d12 / #ffedd5), edits a disposable code, and deletes it
        $crawler = $this->client->request('GET', $facilityCodesUrl);
        $teamForm = $crawler->selectButton('Einrichtungs-Code anlegen')->form([
            'code' => 'TEAM',
            'full_name' => 'Team-Nachmittag',
            'effect' => ScheduleCodeEffect::HintOnly->value,
            'counter' => ScheduleCodeCounter::None->value,
            'factor' => '0.0',
            'use_custom_text_color' => '1',
            'text_color_hex' => '#7c2d12',
            'use_custom_bg_color' => '1',
            'badge_background_hex' => '#ffedd5',
        ]);
        $this->client->submit($teamForm);
        self::assertResponseRedirects($facilityCodesUrl);

        // Also create a custom sensitive facility code to verify DSGVO legend & cell masking
        $crawler = $this->client->request('GET', $facilityCodesUrl);
        $sensForm = $crawler->selectButton('Einrichtungs-Code anlegen')->form([
            'code' => 'K-SPEZIAL',
            'full_name' => 'Vertraulicher Krankheitsfall',
            'effect' => ScheduleCodeEffect::PaidNeutralDay->value,
            'counter' => ScheduleCodeCounter::Krank->value,
            'factor' => '1.0',
            'is_sensitive' => '1',
            'use_custom_text_color' => '1',
            'text_color_hex' => '#991b1b',
            'use_custom_bg_color' => '1',
            'badge_background_hex' => '#fee2e2',
        ]);
        $this->client->submit($sensForm);
        self::assertResponseRedirects($facilityCodesUrl);

        // Create and delete a disposable facility code to verify full Facility CRUD
        $crawler = $this->client->request('GET', $facilityCodesUrl);
        $tempForm = $crawler->selectButton('Einrichtungs-Code anlegen')->form([
            'code' => 'TEMP1',
            'full_name' => 'Temporaer',
            'effect' => ScheduleCodeEffect::HintOnly->value,
        ]);
        $this->client->submit($tempForm);
        self::assertResponseRedirects($facilityCodesUrl);

        /** @var ScheduleCodeTemplateRepositoryInterface $freshRepo */
        $freshRepo = static::getContainer()->get(ScheduleCodeTemplateRepositoryInterface::class);
        $facilityTemplates = $freshRepo->findByFacilityId($facility->getId());
        $tempEntity = null;
        $teamEntity = null;
        foreach ($facilityTemplates as $tpl) {
            if ($tpl->getCode() === 'TEMP1') {
                $tempEntity = $tpl;
            }
            if ($tpl->getCode() === 'TEAM') {
                $teamEntity = $tpl;
            }
        }
        self::assertNotNull($tempEntity);
        self::assertNotNull($teamEntity);

        // Edit TEMP1 -> TEMP2
        $crawler = $this->client->request('GET', $facilityCodesUrl);
        $facilityCsrfToken = (string) $crawler->filter('form[data-schedule-code-form="facility-code-create"] input[name="_token"]')->attr('value');
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/settings/schedule-codes/%s/update', $facility->getIdString(), $tempEntity->getId()),
            [
                '_token' => $facilityCsrfToken,
                'code' => 'TEMP2',
                'full_name' => 'Temporaer Bearbeitet',
                'effect' => ScheduleCodeEffect::HintOnly->value,
                'counter' => ScheduleCodeCounter::None->value,
                'factor' => '0.0',
            ],
        );
        self::assertResponseRedirects($facilityCodesUrl);
        /** @var ScheduleCodeTemplateRepositoryInterface $afterUpdateRepo */
        $afterUpdateRepo = static::getContainer()->get(ScheduleCodeTemplateRepositoryInterface::class);
        self::assertSame('TEMP2', $afterUpdateRepo->findById($tempEntity->getId())?->getCode());

        // Delete TEMP2
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/settings/schedule-codes/%s/delete', $facility->getIdString(), $tempEntity->getId()),
            ['_token' => $facilityCsrfToken],
        );
        self::assertResponseRedirects($facilityCodesUrl);
        /** @var ScheduleCodeTemplateRepositoryInterface $afterDeleteRepo */
        $afterDeleteRepo = static::getContainer()->get(ScheduleCodeTemplateRepositoryInterface::class);
        self::assertNull($afterDeleteRepo->findById($tempEntity->getId()));

        // 5. Planner/Leitung saves week KW 12/2026 using FOBI, TEAM, U, U0,5 (Anna) and K / K-SPEZIAL (Berta)
        $weekUrl = sprintf('/facilities/%s/schedule/2026/12', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        $scheduleCsrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        self::assertNotSame('', $scheduleCsrfToken);

        $savePayload = [
            'detailLevel' => 6,
            'rows' => [
                [
                    'staffId' => $staffAnnaId->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'dayNote' => 'FOBI'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '16:30', 'dayNote' => 'TEAM'],
                        '3' => ['dayOfWeek' => 3, 'dayNote' => 'U'],
                        '4' => ['dayOfWeek' => 4, 'block1Start' => '08:00', 'block1End' => '12:00', 'dayNote' => 'U0,5'],
                        '5' => ['dayOfWeek' => 5, 'block1Start' => '08:00', 'block1End' => '16:30'],
                    ],
                ],
                [
                    'staffId' => $staffBertaId->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'dayNote' => 'K'],
                        '2' => ['dayOfWeek' => 2, 'dayNote' => 'K-SPEZIAL'],
                        '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '4' => ['dayOfWeek' => 4, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '5' => ['dayOfWeek' => 5, 'block1Start' => '08:00', 'block1End' => '16:30'],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/12/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $scheduleCsrfToken,
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, schedule: array<string, mixed>} $saveJson */
        $saveJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($saveJson['ok']);

        // Assert live calculations:
        // Anna: Mon FOBI (8h), Tue TEAM + 08:00-16:30 (8h), Wed U (8h, -1.0 U), Thu U0,5 + 4h (8h, -0.5 U), Fri 8h -> 40h Ist / 40h Soll (+/- 0), Urlaub 28.5
        /** @var list<array<string, mixed>> $savedRows */
        $savedRows = $saveJson['schedule']['rows'];
        $annaRow = $savedRows[0];
        $bertaRow = $savedRows[1];

        self::assertSame(2400, $annaRow['weeklyTargetMinutes']);
        self::assertSame(2400, $annaRow['weeklyActualMinutes']);
        self::assertSame(0, $annaRow['weeklyDeltaMinutes']);
        self::assertSame(28.5, $annaRow['remainingLeaveDays']);

        // Berta: K (+1) + K-SPEZIAL (+1) -> total K = 2, weeklyDelta = 0
        self::assertSame(2400, $bertaRow['weeklyActualMinutes']);
        self::assertSame(0, $bertaRow['weeklyDeltaMinutes']);
        /** @var array<string, int> $bertaCounters */
        $bertaCounters = $bertaRow['annualCounters'];
        self::assertSame(2, $bertaCounters['krank']);

        // 6. Verify CSP-safe dynamic CSS endpoint returns exact validated rules & ZERO inline style= in week HTML
        $cssUrl = sprintf('/facilities/%s/schedule/code-styles.css', $facility->getIdString());
        $this->client->request('GET', $cssUrl);
        self::assertResponseIsSuccessful();
        $contentType = (string) $this->client->getResponse()->headers->get('Content-Type', '');
        self::assertStringContainsString('text/css', $contentType);
        $cssBody = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('@layer components', $cssBody);
        self::assertStringContainsString('.schedule-code-badge--'.$carrierFobiEntity->toDefinition()->cssSlug(), $cssBody);
        self::assertStringContainsString('color: #1d4ed8;', $cssBody);
        self::assertStringContainsString('background-color: #dbeafe;', $cssBody);
        self::assertStringContainsString('.schedule-code-badge--'.$teamEntity->toDefinition()->cssSlug(), $cssBody);
        self::assertStringContainsString('color: #7c2d12;', $cssBody);
        self::assertStringContainsString('background-color: #ffedd5;', $cssBody);

        // 7. Verify week HTML has stylesheet link, zero inline style=, and dynamic Used-Badges Legend
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $weekHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('/schedule/code-styles.css', $weekHtml);
        self::assertDoesNotMatchRegularExpression('/\bstyle\s*=/i', $weekHtml);

        $legendText = $crawler->filter('[data-used-codes-legend]')->text();
        self::assertStringContainsString('Verwendete Codes & Badges in dieser Woche', $legendText);
        self::assertStringContainsString('FOBI', $legendText);
        self::assertStringContainsString('= Fortbildung extern', $legendText);
        self::assertStringContainsString('TEAM', $legendText);
        self::assertStringContainsString('= Team-Nachmittag', $legendText);
        self::assertStringContainsString('U', $legendText);
        self::assertStringContainsString('= Urlaub', $legendText);
        self::assertStringContainsString('U0,5', $legendText);
        self::assertStringContainsString('= Halber Urlaubstag', $legendText);

        // 8. Publish week KW 12/2026 so Mitarbeiter (Anna) can view published team schedule
        $publishForm = $crawler->selectButton('Jetzt freigeben & benachrichtigen')->form();
        $this->client->submit($publishForm);
        self::assertResponseRedirects();

        // Employee view (Anna): sees her own FOBI, TEAM, U, U0,5 in the dynamic legend,
        // AND NEVER leaks colleague Berta's "K" / "Krankheit" / "K-SPEZIAL" / "Vertraulicher Krankheitsfall" into legend or cells!
        $this->loginUserWithMfa($employeeUser);
        $empCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $empHtml = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/\bstyle\s*=/i', $empHtml);

        $empLegendText = $empCrawler->filter('[data-used-codes-legend]')->text();
        self::assertStringContainsString('FOBI', $empLegendText);
        self::assertStringContainsString('Fortbildung extern', $empLegendText);
        self::assertStringContainsString('TEAM', $empLegendText);
        self::assertStringContainsString('Team-Nachmittag', $empLegendText);
        self::assertStringNotContainsString('K-SPEZIAL', $empLegendText);
        self::assertStringNotContainsString('Vertraulicher Krankheitsfall', $empLegendText);
        self::assertStringNotContainsString('Krankheit', $empLegendText);
        self::assertStringNotContainsString('K-SPEZIAL', $empHtml);
        self::assertStringNotContainsString('Vertraulicher Krankheitsfall', $empHtml);
        self::assertStringContainsString('Abwesend', $empHtml);
    }

    public function testFileZipArchiveRoundtripPreservesCustomScheduleCodesAndSupportsLegacyZip(): void
    {
        $facility = $this->createFacility(
            name: 'Kita FileZip Codes',
            type: FacilityType::Kita,
            planningYear: 2026,
            storageMode: FacilityStorageMode::FileZip,
        );

        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        /** @var WorkspaceSnapshotSerializer $serializer */
        $serializer = static::getContainer()->get(WorkspaceSnapshotSerializer::class);

        $customCode = new ScheduleCodeDefinition(
            id: '019b14c0-0000-7000-8000-000000000099',
            code: 'TEAM',
            fullName: 'Team-Nachmittag',
            effect: ScheduleCodeEffect::HintOnly,
            counter: ScheduleCodeCounter::None,
            counterDelta: 0.0,
            absenceFraction: 0.0,
            isSensitive: false,
            textColorHex: '#7c2d12',
            badgeBackgroundHex: '#ffedd5',
            origin: ScheduleCodeOrigin::Facility,
            sortOrder: 5,
            isActive: true,
            aliases: ['Teamtag'],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            scheduleCodeTemplates: [$customCode],
        );

        // 1. Roundtrip through real ZIP archive
        $zipBinary = $codec->encode($snapshot);
        $decoded = $codec->decode($zipBinary, expectedFacilityId: $facility->getId());
        self::assertCount(1, $decoded->scheduleCodeTemplates);
        $restored = $decoded->scheduleCodeTemplates[0];
        self::assertSame('TEAM', $restored->code);
        self::assertSame('Team-Nachmittag', $restored->fullName);
        self::assertSame(['Teamtag'], $restored->aliases);
        self::assertSame(ScheduleCodeEffect::HintOnly, $restored->effect);
        self::assertSame('#7c2d12', $restored->textColorHex);
        self::assertSame('#ffedd5', $restored->badgeBackgroundHex);

        // 2. Legacy payload without `schedule_code_templates` key deserializes cleanly
        $legacyArray = $serializer->toArray($snapshot);
        unset($legacyArray['schedule_code_templates']);
        $legacySnapshot = $serializer->fromArray($legacyArray);
        self::assertSame([], $legacySnapshot->scheduleCodeTemplates);
    }
}
