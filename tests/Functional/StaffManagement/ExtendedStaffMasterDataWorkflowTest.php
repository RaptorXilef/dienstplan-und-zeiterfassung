<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ExtendedStaffMasterDataWorkflowTest extends DatabaseWebTestCase
{
    public function testExtendedStaffWorkflowPrivacySchedulePreviewAndDbPersistence(): void
    {
        $facility = $this->createFacility('Kita Phase 8A', FacilityType::Kita, 2027, FacilityStorageMode::Database);

        $leitung = $this->createUser(
            email: 'leitung-8a@example.test',
            displayName: 'Leitung 8A',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $planer = $this->createUser(
            email: 'planer-8a@example.test',
            displayName: 'Planer 8A',
            plainPassword: 'PlanerPassword123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );

        // 1. Leitung creates staff with 2 contract phases (35h -> 30h), birthDate turning 18 mid-year,
        //    entryDate, KitaRole with expiry date, confidential additionalLeaveDays, shortName, Mutterschutz, and IT-Tag
        $this->client->loginUser($leitung);
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $csrfToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facility->getIdString()), [
            '_token' => $csrfToken,
            'display_name' => 'Kim Mustermann',
            'short_name' => 'K.M.',
            'personnel_number' => 'MA-800',
            'area_id' => '',
            'education_status' => EducationStatus::Facherzieher->value,
            'education_specialization' => 'Integration',
            'counts_as_qualified_specialist_present' => '1',
            'counts_as_qualified_specialist' => '1',
            'is_key_holder' => '1',
            'is_active' => '1',
            'weekly_work_days' => '5',
            'weekly_hours' => '35.0',
            'entry_date' => '2027-02-01',
            'annual_leave_days' => '27.5',
            'additional_leave_days' => '5.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0.0',
            'regeneration_days' => '0.0',
            'birth_date' => '2009-05-12',
            'contract_end_date' => '2027-12-31',
            'probation_end_date' => '2027-07-31',
            'contract_phases' => [
                [
                    'valid_from' => '2027-01-01',
                    'valid_to' => '2027-04-30',
                    'weekly_hours' => '35.0',
                    'weekly_work_days' => '5',
                    'distribution_mode' => DailyDistributionMode::Even->value,
                ],
                [
                    'valid_from' => '2027-05-01',
                    'valid_to' => '2027-12-31',
                    'weekly_hours' => '30.0',
                    'weekly_work_days' => '5',
                    'distribution_mode' => DailyDistributionMode::Even->value,
                ],
            ],
            'non_facility_enabled' => '1',
            'non_facility_mode' => NonFacilityDayMode::AutoFromSelection->value,
            'non_facility_kind' => NonFacilityDayKind::ExternalWorkDay->value,
            'non_facility_label' => 'IT-Tag',
            'non_facility_external_hours' => '6.0',
            'non_facility_days_per_week' => '1',
            'non_facility_candidate_weekdays' => ['3', '4', '5'],
            'kita_roles' => [
                KitaAdditionalRole::Ersthelfer->value => [
                    'enabled' => '1',
                    'valid_until' => '2027-01-15',
                ],
            ],
            'inactive_periods' => [
                [
                    'type' => InactivePeriodType::Mutterschutz->value,
                    'from_date' => '2027-08-01',
                    'to_date' => '2027-09-30',
                    'note' => 'Vertrauliche Notiz',
                ],
            ],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        // Reload from DB and verify all fields persisted cleanly
        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snapshot);
        self::assertCount(1, $snapshot->staffMembers);
        $staff = $snapshot->staffMembers[0];

        self::assertSame('K.M.', $staff->shortName);
        self::assertSame('2009-05-12', $staff->birthDate);
        self::assertSame(5.0, $staff->additionalLeaveDays);
        self::assertCount(2, $staff->contractPhases);
        self::assertNotNull($staff->nonFacilityDayRule);
        self::assertSame('IT-Tag', $staff->nonFacilityDayRule->label);
        self::assertCount(1, $staff->kitaRoles);
        self::assertCount(1, $staff->inactivePeriods);

        // 2. Verify weekly schedule shows 35h in April (KW 15: 2027-04-12..16) vs 30h in May (KW 19: 2027-05-10..14)
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/15', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '35,0 h / 5 T');
        self::assertSelectorTextContains('body', 'Noch +35:00 h offen');

        $crawlerMay = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/19', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '30,0 h / 5 T');
        self::assertSelectorTextContains('body', 'Noch +30:00 h offen');

        // 3. Live /preview updates remainingPlannableMinutes accurately
        $matrixToken = (string) $crawlerMay->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $this->client->request(
            method: 'POST',
            uri: sprintf('/facilities/%s/schedule/2027/19/preview', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $matrixToken,
            ],
            content: json_encode([
                'selectedAreaId' => null,
                'detailLevel' => 6,
                'rows' => [
                    [
                        'staffId' => $staff->id->toString(),
                        'weeklyWorkDaysOverride' => null,
                        'extraRowVisible' => false,
                        'days' => [
                            '1' => [
                                'dayOfWeek' => 1,
                                'block1Start' => '08:00',
                                'block1End' => '14:00',
                                'block2Start' => null,
                                'block2End' => null,
                                'dayNote' => null,
                                'manualBreakCorrectionMinutes' => 0,
                                'manualOvertimeCorrectionDecimal' => 0,
                                'manualOvertimeCorrectionMinutes' => 0,
                                'weeklyHoursOverride' => null,
                            ],
                            '3' => [
                                'dayOfWeek' => 3,
                                'block1Start' => null,
                                'block1End' => null,
                                'block2Start' => null,
                                'block2End' => null,
                                'dayNote' => 'IT-Tag',
                                'manualBreakCorrectionMinutes' => 0,
                                'manualOvertimeCorrectionDecimal' => 0,
                                'manualOvertimeCorrectionMinutes' => 0,
                                'weeklyHoursOverride' => null,
                            ],
                        ],
                    ],
                ],
            ], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, schedule: array{rows: list<array<string, mixed>>}} $previewJson */
        $previewJson = json_decode((string) $this->client->getResponse()->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        self::assertTrue($previewJson['ok']);
        // Mon 2027-05-10 (age 17 -> JArbSchG 30m break on 6h shift => 5:30 = 330m net)
        // + Wed 2027-05-12 IT-Tag (6:00 = 360m net) = 11:30 (690m) out of 30:00 (1800m) => 18:30 (1110m) remaining!
        self::assertSame(1110, $previewJson['schedule']['rows'][0]['remainingPlannableMinutes']);
        self::assertSame('Noch +18:30 h offen', $previewJson['schedule']['rows'][0]['remainingPlannableLabel']);
        self::assertSame(30, $previewJson['schedule']['rows'][0]['days']['1']['automaticBreakMinutes']);

        // 4. Compact shortName in area schedule (?compact=1)
        $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2027/19?compact=1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.area-schedule-table', 'K.M.');

        // 5. Privacy check: ROLE_PLANER and ROLE_MITARBEITER NEVER see birthDate, additionalLeaveDays, or Mutterschutz
        // Also delegate StaffEdit to Planer and verify confidential fields are hidden AND preserved on update!
        $crawlerAcc = $this->client->request('GET', sprintf('/accounts/%s/edit', $planer->getIdString()));
        self::assertResponseIsSuccessful();
        $accToken = (string) $crawlerAcc->filter('input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', sprintf('/accounts/%s/edit', $planer->getIdString()), [
            '_token' => $accToken,
            'display_name' => 'Planer 8A',
            'role' => UserRole::Planer->value,
            'facility_id' => $facility->getIdString(),
            'delegated_permissions' => [Permission::StaffEdit->value],
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedPlaner = $userRepo->findById($planer->getId());
        self::assertNotNull($reloadedPlaner);

        $this->client->loginUser($reloadedPlaner);

        // Staff index for Planer
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $planerIndexHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Kim Mustermann', $planerIndexHtml);
        self::assertStringNotContainsString('2009-05-12', $planerIndexHtml);
        self::assertStringNotContainsString('Zusatzurlaub', $planerIndexHtml);
        self::assertStringNotContainsString('Mutterschutz', $planerIndexHtml);

        // Schedule in August (Mutterschutz period, KW 32: 2027-08-09..13) masks Mutterschutz as "Ruhend" for Planer
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/32', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $planerAugHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Ruhend', $planerAugHtml);
        self::assertStringNotContainsString('Mutterschutz', $planerAugHtml);

        // Delegated Planer edits staff -> confidential fields must NOT appear in form AND must be preserved untouched!
        $crawlerPlanerEdit = $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseIsSuccessful();
        $planerEditHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('2009-05-12', $planerEditHtml);
        self::assertStringNotContainsString('additional_leave_days', $planerEditHtml);
        self::assertStringNotContainsString('Mutterschutz', $planerEditHtml);

        $editForm = $crawlerPlanerEdit->selectButton('Aenderungen speichern')->form([
            'display_name' => 'Kim Mustermann Geaendert',
        ]);
        $this->client->submit($editForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->entityManager->clear();
        $afterPlanerEdit = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($afterPlanerEdit);
        $updatedStaff = $afterPlanerEdit->staffMembers[0];
        self::assertSame('Kim Mustermann Geaendert', $updatedStaff->displayName);
        self::assertSame('2009-05-12', $updatedStaff->birthDate);
        self::assertSame(5.0, $updatedStaff->additionalLeaveDays);
        self::assertCount(1, $updatedStaff->inactivePeriods);
        self::assertSame(InactivePeriodType::Mutterschutz, $updatedStaff->inactivePeriods[0]->type);

        // ROLE_MITARBEITER viewing another employee's row never sees remainingPlannableMinutes or Mutterschutz
        $mitarbeiter = $this->createUser(
            email: 'ma-8a@example.test',
            displayName: 'Mitarbeiter 8A',
            plainPassword: 'MitarbeiterPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($mitarbeiter);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/32', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $maHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Mutterschutz', $maHtml);
        self::assertStringNotContainsString('data-metric="remainingPlannable"', $maHtml);
        self::assertStringNotContainsString('2009-05-12', $maHtml);
    }

    public function testFileZipExportClearAndReimportPreservesAllExtendedStaffMasterData(): void
    {
        $facility = $this->createFacility('Kita 8A FileZip', FacilityType::Kita, 2027, FacilityStorageMode::FileZip);
        $leitung = $this->createUser(
            email: 'leitung-8a-zip@example.test',
            displayName: 'Leitung 8A ZIP',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // Initialize empty workspace
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        $this->client->submit($crawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();

        // Create staff with extended data in FileZip session mode
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        $csrfToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facility->getIdString()), [
            '_token' => $csrfToken,
            'display_name' => 'Tara Zipkraft',
            'short_name' => 'TZ',
            'education_status' => EducationStatus::SozialKindheitspaedagoge->value,
            'counts_as_qualified_specialist_present' => '1',
            'counts_as_qualified_specialist' => '1',
            'is_active' => '1',
            'weekly_work_days' => '4',
            'weekly_hours' => '32.0',
            'entry_date' => '2027-03-01',
            'annual_leave_days' => '25.0',
            'additional_leave_days' => '3.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0.0',
            'regeneration_days' => '0.0',
            'birth_date' => '1994-07-19',
            'contract_phases' => [
                [
                    'valid_from' => '2027-01-01',
                    'valid_to' => '2027-12-31',
                    'weekly_hours' => '32.0',
                    'weekly_work_days' => '5',
                    'distribution_mode' => DailyDistributionMode::CustomFixed->value,
                    'fixed_weekday_hours' => [1 => '6', 2 => '6', 3 => '6', 4 => '6', 5 => '8'],
                ],
            ],
            'non_facility_enabled' => '1',
            'non_facility_mode' => NonFacilityDayMode::Fixed->value,
            'non_facility_kind' => NonFacilityDayKind::ExternalWorkDay->value,
            'non_facility_label' => 'IT-Tag',
            'non_facility_external_hours' => '6.0',
            'non_facility_days_per_week' => '1',
            'non_facility_fixed_weekdays' => ['3'],
            'kita_roles' => [
                KitaAdditionalRole::Brandschutzhelfer->value => ['enabled' => '1', 'valid_until' => '2028-12-31'],
            ],
        ]);
        self::assertResponseRedirects();

        // Download ZIP
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotEmpty($zipBinary);

        // Clear session workspace
        $crawlerWs = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        $this->client->submit($crawlerWs->selectButton('Sitzung schliessen')->form());
        self::assertResponseRedirects();

        // Re-import ZIP
        $tmpFile = tempnam(sys_get_temp_dir(), 'dpz_8a_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, $zipBinary);

        try {
            $crawlerWs = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
            $uploadToken = (string) $crawlerWs->filter('form[action$="/workspace/upload"] input[name="_token"]')->attr('value');
            $uploadedFile = new UploadedFile($tmpFile, 'kita-8a.zip', 'application/zip', null, true);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facility->getIdString()),
                ['_token' => $uploadToken],
                ['workspace_archive' => $uploadedFile],
            );
            self::assertResponseRedirects();
        } finally {
            @unlink($tmpFile);
        }

        // Verify staff index reflects restored extended fields!
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Tara Zipkraft', $html);
        self::assertStringContainsString('TZ', $html);
        self::assertStringContainsString('Brandschutzhelfer', $html);
        self::assertStringContainsString('IT-Tag', $html);
        self::assertStringContainsString('davon 3,00 T Zusatzurlaub', $html);
    }
}
