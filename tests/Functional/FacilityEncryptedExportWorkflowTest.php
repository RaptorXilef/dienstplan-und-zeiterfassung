<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\ManagePermissionGroups\CreatePermissionGroupCommand;
use App\Identity\Application\ManagePermissionGroups\CreatePermissionGroupHandler;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyCommand;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyHandler;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\HttpFoundation\Response;

final class FacilityEncryptedExportWorkflowTest extends DatabaseWebTestCase
{
    public function testRbacAndCarrierDelegationViaGroupAndDirectGrant(): void
    {
        $carrier = $this->createCarrier('Traeger Export Governance');
        $facility = $this->createFacility('Kita Governance', planningYear: 2026, carrierId: $carrier->getId());

        $superAdmin = $this->createUser('super@export-test.local', 'Super Admin', 'SuperPass2026!', UserRole::SuperAdmin);
        $carrierUser = $this->createUser('carrier@export-test.local', 'Traeger Leitung', 'CarrierPass2026!', UserRole::Carrier, carrierId: $carrier->getId());
        $leitung = $this->createUser('leitung@export-test.local', 'Einrichtungsleitung', 'LeitungPass2026!', UserRole::Leitung, facilityId: $facility->getId());
        $planer = $this->createUser('planer@export-test.local', 'Dienstplaner', 'PlanerPass2026!', UserRole::Planer, facilityId: $facility->getId());
        $mitarbeiter = $this->createUser('ma@export-test.local', 'Mitarbeiterin', 'MaPass2026!', UserRole::Mitarbeiter, facilityId: $facility->getId());

        $exportUrl = sprintf('/facilities/%s/export', $facility->getIdString());
        $downloadUrl = sprintf('/facilities/%s/export/download', $facility->getIdString());
        $dashboardUrl = sprintf('/facilities/%s/dashboard', $facility->getIdString());

        // Leitung, Planer, and Mitarbeiter receive 403 by default and do NOT see "Datenexport" in subnav
        foreach ([$leitung, $planer, $mitarbeiter] as $deniedUser) {
            $this->loginUserWithMfa($deniedUser);

            $this->client->request('GET', $dashboardUrl);
            self::assertResponseIsSuccessful();
            $dashboardHtml = (string) $this->client->getResponse()->getContent();
            self::assertStringNotContainsString($exportUrl, $dashboardHtml);
            self::assertStringNotContainsString('>Datenexport<', $dashboardHtml);

            $this->client->request('GET', $exportUrl);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', $downloadUrl, [
                'export_mode' => FacilityExportMode::FullFacility->value,
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }

        // Carrier CAN access export and sees "Datenexport" in subnav
        $this->loginUserWithMfa($carrierUser);
        $this->client->request('GET', $dashboardUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($exportUrl, (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', $exportUrl);
        self::assertResponseIsSuccessful();

        // Carrier delegates Permission::FacilityExportData directly to Leitung via /accounts/{id}/edit
        $editCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $leitung->getIdString()));
        self::assertResponseIsSuccessful();
        $editToken = (string) $editCrawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $leitung->getIdString()), [
            '_token' => $editToken,
            'display_name' => $leitung->getDisplayName(),
            'role' => UserRole::Leitung->value,
            'facility_id' => $facility->getIdString(),
            'delegated_permissions' => [Permission::FacilityExportData->value],
        ]);
        self::assertResponseRedirects();

        // Leitung now sees "Datenexport" and can access and download with a one-time password
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', $exportUrl);
        self::assertResponseIsSuccessful();
        $downloadToken = (string) $crawler->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', $downloadUrl, [
            '_token' => $downloadToken,
            'export_mode' => FacilityExportMode::FullFacility->value,
            'year_scope' => 'all',
            'one_time_password' => 'LeitungOneTimePass2026!',
            'one_time_password_confirm' => 'LeitungOneTimePass2026!',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('application/zip', $this->client->getResponse()->headers->get('Content-Type'));

        // Carrier revokes delegated permission -> Leitung immediately gets 403 again
        $this->loginUserWithMfa($carrierUser);
        $revokeCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $leitung->getIdString()));
        $revokeToken = (string) $revokeCrawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $leitung->getIdString()), [
            '_token' => $revokeToken,
            'display_name' => $leitung->getDisplayName(),
            'role' => UserRole::Leitung->value,
            'facility_id' => $facility->getIdString(),
            'delegated_permissions' => [],
        ]);
        self::assertResponseRedirects();

        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', $exportUrl);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Also verify delegation via custom PermissionGroup for Leitung works and revoking restores 403
        /** @var CreatePermissionGroupHandler $groupHandler */
        $groupHandler = static::getContainer()->get(CreatePermissionGroupHandler::class);
        $group = $groupHandler->handle(new CreatePermissionGroupCommand(
            code: 'leitung_with_export',
            name: 'Leitung mit Datenexport',
            description: 'Erlaubt AES-256 Datenexport fuer ausgewaehlte Leitungen',
            targetRole: UserRole::Leitung,
            permissions: [
                Permission::FacilityView,
                Permission::FacilityManageSettings,
                Permission::FacilityExportData,
            ],
            actor: $superAdmin,
        ));

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedLeitung = $userRepo->findById($leitung->getId());
        self::assertNotNull($managedLeitung);
        $managedLeitung->assignPermissionGroup($group);
        $userRepo->save($managedLeitung);

        $this->loginUserWithMfa($managedLeitung);
        $this->client->request('GET', $exportUrl);
        self::assertResponseIsSuccessful();

        /** @var UserRepositoryInterface $userRepoAfter */
        $userRepoAfter = static::getContainer()->get(UserRepositoryInterface::class);
        $managedLeitungAfter = $userRepoAfter->findById($leitung->getId());
        self::assertNotNull($managedLeitungAfter);
        $managedLeitungAfter->assignPermissionGroup(null);
        $userRepoAfter->save($managedLeitungAfter);

        $this->loginUserWithMfa($managedLeitungAfter);
        $this->client->request('GET', $exportUrl);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testPasswordHierarchyFailClosedAndKeyRotation(): void
    {
        $carrier = $this->createCarrier('Traeger Passwort Hierarchie');
        $facility = $this->createFacility('Kita Passworttest', planningYear: 2026, carrierId: $carrier->getId());

        $superAdmin = $this->createUser('super-pw@export-test.local', 'Super Admin', 'SuperPass2026!', UserRole::SuperAdmin);
        $carrierUser = $this->createUser('carrier-pw@export-test.local', 'Traeger', 'CarrierPass2026!', UserRole::Carrier, carrierId: $carrier->getId());

        $exportUrl = sprintf('/facilities/%s/export', $facility->getIdString());
        $downloadUrl = sprintf('/facilities/%s/export/download', $facility->getIdString());

        // 1. Without any password set -> export fails closed (no ZIP returned, flash error shown)
        $this->loginUserWithMfa($carrierUser);
        $crawler = $this->client->request('GET', $exportUrl);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', $downloadUrl, [
            '_token' => $token,
            'export_mode' => FacilityExportMode::FullFacility->value,
            'year_scope' => 'all',
            'one_time_password' => '',
            'one_time_password_confirm' => '',
        ]);
        self::assertResponseRedirects($exportUrl);
        $this->client->followRedirect();
        self::assertStringContainsString('Kein Export-Passwort hinterlegt', (string) $this->client->getResponse()->getContent());

        // 2. Set Carrier default password -> stored v2:-encrypted (NEVER plaintext!), audit logged without password
        $carrierPwPlain = 'CarrierMasterSecret2026!';
        $carrierPwPage = $this->client->request('GET', sprintf('/carriers/%s/export-password', $carrier->getIdString()));
        self::assertResponseIsSuccessful();
        $carrierPwToken = (string) $carrierPwPage->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/carriers/%s/export-password', $carrier->getIdString()), [
            '_token' => $carrierPwToken,
            'action' => 'set',
            'export_password' => $carrierPwPlain,
            'export_password_confirm' => $carrierPwPlain,
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var ?CarrierEntity $reloadedCarrier */
        $reloadedCarrier = $this->entityManager->find(CarrierEntity::class, $carrier->getIdString());
        self::assertNotNull($reloadedCarrier);
        $carrierCiphertext = $reloadedCarrier->getExportZipPasswordEncrypted();
        self::assertIsString($carrierCiphertext);
        self::assertStringStartsWith('v2:', $carrierCiphertext);
        self::assertStringNotContainsString($carrierPwPlain, $carrierCiphertext);

        // Facility export now succeeds and decrypts ONLY with Carrier password
        $crawler2 = $this->client->request('GET', $exportUrl);
        $token2 = (string) $crawler2->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $downloadUrl, [
            '_token' => $token2,
            'export_mode' => FacilityExportMode::FullFacility->value,
            'year_scope' => 'all',
        ]);
        self::assertResponseIsSuccessful();
        $zipWithCarrierPw = (string) $this->client->getResponse()->getContent();
        $this->assertZipDecryptsOnlyWith($zipWithCarrierPw, $carrierPwPlain, 'WrongPassword1234!');

        // 3. Set Facility override password -> stored v2:-encrypted, Facility export now decrypts ONLY with Facility password
        $facilityPwPlain = 'FacilityOverrideSecret2026!';
        $this->loginUserWithMfa($superAdmin);
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $facilityPwToken = (string) $settingsCrawler->filter(sprintf('form[action="/facilities/%s/export-password"] input[name="_token"]', $facility->getIdString()))->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/export-password', $facility->getIdString()), [
            '_token' => $facilityPwToken,
            'action' => 'set',
            'redirect_to' => 'settings',
            'export_password' => $facilityPwPlain,
            'export_password_confirm' => $facilityPwPlain,
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var ?FacilityEntity $reloadedFacility */
        $reloadedFacility = $this->entityManager->find(FacilityEntity::class, $facility->getIdString());
        self::assertNotNull($reloadedFacility);
        $facilityCiphertextBeforeRotation = $reloadedFacility->getExportZipPasswordEncrypted();
        self::assertIsString($facilityCiphertextBeforeRotation);
        self::assertStringStartsWith('v2:', $facilityCiphertextBeforeRotation);
        self::assertStringNotContainsString($facilityPwPlain, $facilityCiphertextBeforeRotation);

        $crawler3 = $this->client->request('GET', $exportUrl);
        $token3 = (string) $crawler3->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $downloadUrl, [
            '_token' => $token3,
            'export_mode' => FacilityExportMode::FullFacility->value,
            'year_scope' => 'all',
        ]);
        self::assertResponseIsSuccessful();
        $zipWithFacilityPw = (string) $this->client->getResponse()->getContent();
        $this->assertZipDecryptsOnlyWith($zipWithFacilityPw, $facilityPwPlain, $carrierPwPlain);

        // 4. Verify key rotation participant re-encrypts both Carrier & Facility export passwords cleanly
        /** @var RotateEncryptionKeyHandler $rotationHandler */
        $rotationHandler = static::getContainer()->get(RotateEncryptionKeyHandler::class);
        $currentKey = static::getContainer()->getParameter('kernel.secret');
        self::assertIsString($currentKey);
        $rotationResult = $rotationHandler->handle(new RotateEncryptionKeyCommand(
            actor: $superAdmin,
            oldKey: $currentKey,
            dryRun: false,
        ));
        self::assertGreaterThanOrEqual(2, $rotationResult->totalInspected);

        // Export still decrypts with the exact same Facility password after rotation
        $crawler4 = $this->client->request('GET', $exportUrl);
        $token4 = (string) $crawler4->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $downloadUrl, [
            '_token' => $token4,
            'export_mode' => FacilityExportMode::FullFacility->value,
            'year_scope' => 'all',
        ]);
        self::assertResponseIsSuccessful();
        $this->assertZipDecryptsOnlyWith((string) $this->client->getResponse()->getContent(), $facilityPwPlain, $carrierPwPlain);

        // Verify ExportPasswordUpdated audit entries exist and NEVER contain plaintext passwords
        /** @var list<SecurityAuditLogEntity> $pwAuditEntries */
        $pwAuditEntries = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => SecurityAuditAction::ExportPasswordUpdated->value,
        ]);
        self::assertCount(2, $pwAuditEntries);
        foreach ($pwAuditEntries as $entry) {
            $serializedMeta = json_encode($entry->getMetadata(), \JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($carrierPwPlain, $serializedMeta);
            self::assertStringNotContainsString($facilityPwPlain, $serializedMeta);
        }
    }

    public function testAllThreeExportModesSecurityExclusionsDsgvoIsolationAndAuditLog(): void
    {
        $carrier = $this->createCarrier('Traeger Volltest');
        $facility = $this->createFacility('Kita Sonnenschein', planningYear: 2026, carrierId: $carrier->getId());
        $otherFacility = $this->createFacility('Kita FremdMandant', planningYear: 2026, carrierId: $carrier->getId());

        $areaId = AreaId::fromString('0193c8a1-0000-7000-8000-000000000101');
        $facility->addArea($areaId, 'Krippe');
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::Schedule,
        );
        $this->entityManager->flush();

        // Seed sensitive user credentials & mail secret that MUST NEVER appear in any export
        $carrierUser = $this->createUser('carrier-full@export-test.local', 'Traeger Volltest', 'CarrierPass2026!', UserRole::Carrier, carrierId: $carrier->getId());
        $totpSecret = $this->enrollTotpForUser($carrierUser);

        $secretMailApiKey = 're_super_secret_mail_api_key_998877';
        $mailConfig = new MailConfigurationEntity(
            id: '0193c8a1-0000-7000-8000-000000000999',
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->getIdString(),
            isActive: true,
            globalFallbackAllowed: false,
            driver: MailDriverType::ResendApi,
            fromEmail: 'kita@example.invalid',
            fromName: 'Kita Sonnenschein',
            replyToEmail: null,
            settings: new MailTransportSettings(),
            encryptedSecretsJson: 'v2:dummy_secret_'.$secretMailApiKey,
            triggers: MailTriggerSettings::allDisabled(),
            updatedByDisplayName: 'Test Admin',
            now: new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $this->entityManager->persist($mailConfig);

        // Seed two staff members in target facility + one staff member in OTHER facility
        $staffA = StaffId::fromString('0193c8a1-0000-7000-8000-000000000201');
        $staffB = StaffId::fromString('0193c8a1-0000-7000-8000-000000000202');
        $otherStaff = StaffId::fromString('0193c8a1-0000-7000-8000-000000000203');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffA,
                    displayName: 'Anna Testperson',
                    personnelNumber: 'A-01',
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
                    shortName: 'AT',
                ),
                new StaffMemberRecord(
                    id: $staffB,
                    displayName: 'Bernd KollegeGeheim',
                    personnelNumber: 'B-02',
                    areaId: $areaId,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 38.5,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                    shortName: 'BK',
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 2,
                    facilityDayNotices: [1 => 'Teamtag'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffA,
                            days: [
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: new ShiftBlockRecord(8, 0, 16, 30),
                                    dayNote: 'Fruehdienst Anna KW02',
                                ),
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staffB,
                            days: [
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: new ShiftBlockRecord(9, 0, 17, 0),
                                    dayNote: 'Vertrauliche Notiz Bernd',
                                ),
                            ],
                        ),
                    ],
                ),
                new WeekScheduleRecord(
                    weekNumber: 20,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffA,
                            days: [
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: new ShiftBlockRecord(8, 0, 16, 0),
                                    dayNote: 'Ausserhalb Zeitraum Mai',
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        );
        $workspaceRepo->save($snapshot);

        // Other facility data that MUST NEVER leak
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $otherFacility->getId(),
            planningYear: 2026,
            facilityName: $otherFacility->getName(),
            facilityType: $otherFacility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [
                new StaffMemberRecord(
                    id: $otherStaff,
                    displayName: 'FremdMandant GeheimName',
                    personnelNumber: 'F-99',
                    areaId: null,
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
                    shortName: 'FG',
                ),
            ],
            weeks: [],
        ));

        // Overtime credit for Anna (inside Jan 2026) and Bernd
        /** @var OvertimeCreditRepositoryInterface $creditRepo */
        $creditRepo = static::getContainer()->get(OvertimeCreditRepositoryInterface::class);
        $nowUtc = new \DateTimeImmutable('2026-01-10 10:00:00', new \DateTimeZone('UTC'));
        $creditRepo->save(new OvertimeCreditRecord(
            id: '0193c8a1-0000-7000-8000-000000000301',
            facilityId: $facility->getIdString(),
            staffId: $staffA->toString(),
            creditDate: '2026-01-08',
            minutes: 90,
            reasonPreset: 'sonstiges',
            reason: 'Elternabend Anna',
            grantedByUserId: $carrierUser->getIdString(),
            grantedByName: 'Traeger Volltest',
            grantedAt: $nowUtc,
        ));
        $creditRepo->save(new OvertimeCreditRecord(
            id: '0193c8a1-0000-7000-8000-000000000302',
            facilityId: $facility->getIdString(),
            staffId: $staffB->toString(),
            creditDate: '2026-01-08',
            minutes: 60,
            reasonPreset: 'sonstiges',
            reason: 'Bernd Kollege Gutschrift',
            grantedByUserId: $carrierUser->getIdString(),
            grantedByName: 'Traeger Volltest',
            grantedAt: $nowUtc,
        ));

        // Time tracking records for Anna and Bernd
        $timeA = new TimeRecordEntity(
            id: '0193c8a1-0000-7000-8000-000000000401',
            facilityId: $facility->getId(),
            staffId: $staffA,
            workDate: new \DateTimeImmutable('2026-01-05', new \DateTimeZone('UTC')),
        );
        $timeB = new TimeRecordEntity(
            id: '0193c8a1-0000-7000-8000-000000000402',
            facilityId: $facility->getId(),
            staffId: $staffB,
            workDate: new \DateTimeImmutable('2026-01-05', new \DateTimeZone('UTC')),
        );
        $this->entityManager->persist($timeA);
        $this->entityManager->persist($timeB);

        // Absence request for Anna and Bernd
        $absA = new AbsenceRequestEntity(
            id: '0193c8a1-0000-7000-8000-000000000501',
            facilityId: $facility->getId(),
            staffId: $staffA,
            requestedByUserId: $carrierUser->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-01-12', new \DateTimeZone('UTC')),
            endDate: new \DateTimeImmutable('2026-01-13', new \DateTimeZone('UTC')),
            employeeNote: 'Urlaub Anna Januar',
        );
        $absB = new AbsenceRequestEntity(
            id: '0193c8a1-0000-7000-8000-000000000502',
            facilityId: $facility->getId(),
            staffId: $staffB,
            requestedByUserId: $carrierUser->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-01-12', new \DateTimeZone('UTC')),
            endDate: new \DateTimeImmutable('2026-01-13', new \DateTimeZone('UTC')),
            employeeNote: 'Urlaub Bernd Geheim',
        );
        $this->entityManager->persist($absA);
        $this->entityManager->persist($absB);
        $this->entityManager->flush();

        // Set Carrier export password
        $this->loginUserWithMfa($carrierUser);
        $carrierMasterPw = 'CarrierFullTestPass2026!';
        $pwPage = $this->client->request('GET', sprintf('/carriers/%s/export-password', $carrier->getIdString()));
        $pwToken = (string) $pwPage->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/carriers/%s/export-password', $carrier->getIdString()), [
            '_token' => $pwToken,
            'action' => 'set',
            'export_password' => $carrierMasterPw,
            'export_password_confirm' => $carrierMasterPw,
        ]);
        self::assertResponseRedirects();

        $exportUrl = sprintf('/facilities/%s/export', $facility->getIdString());
        $downloadUrl = sprintf('/facilities/%s/export/download', $facility->getIdString());

        // --- MODE 1: FullFacility ---
        $crawler = $this->client->request('GET', $exportUrl);
        $token = (string) $crawler->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', $downloadUrl, [
            '_token' => $token,
            'export_mode' => FacilityExportMode::FullFacility->value,
            'year_scope' => 'all',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('application/zip', $this->client->getResponse()->headers->get('Content-Type'));
        $downloadCacheControl = strtolower((string) $this->client->getResponse()->headers->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $downloadCacheControl);
        self::assertStringContainsString('private', $downloadCacheControl);
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));

        $fullFiles = $this->decryptAndVerifyZip((string) $this->client->getResponse()->getContent(), $carrierMasterPw);
        self::assertArrayHasKey('manifest.json', $fullFiles);
        self::assertArrayHasKey('facility.json', $fullFiles);
        self::assertArrayHasKey('staff.json', $fullFiles);
        self::assertArrayHasKey('schedules/2026.json', $fullFiles);
        self::assertArrayHasKey('overtime_credits.json', $fullFiles);
        self::assertArrayHasKey('time_tracking.json', $fullFiles);
        self::assertArrayHasKey('absence_requests.json', $fullFiles);

        $fullConcat = implode("\n", $fullFiles);
        self::assertStringContainsString('Anna Testperson', $fullConcat);
        self::assertStringContainsString('Elternabend Anna', $fullConcat);
        self::assertStringContainsString('Urlaub Anna Januar', $fullConcat);
        // HARD SECURITY EXCLUSIONS: zero credentials, TOTP secrets, mail secrets, passwords, or other facility data
        self::assertStringNotContainsString($totpSecret, $fullConcat);
        self::assertStringNotContainsString($secretMailApiKey, $fullConcat);
        self::assertStringNotContainsString($carrierMasterPw, $fullConcat);
        self::assertStringNotContainsString($carrierUser->getPassword(), $fullConcat);
        self::assertStringNotContainsString('FremdMandant GeheimName', $fullConcat);

        // --- MODE 2: SingleEmployee (DSGVO Art. 15/20) ---
        // 2a. Must REJECT empty one-time password even though Carrier master password is set!
        $crawlerSingle1 = $this->client->request('GET', $exportUrl);
        $tokenSingle1 = (string) $crawlerSingle1->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $downloadUrl, [
            '_token' => $tokenSingle1,
            'export_mode' => FacilityExportMode::SingleEmployee->value,
            'staff_id' => $staffA->toString(),
            'from_date' => '2026-01-01',
            'to_date' => '2026-01-31',
            'one_time_password' => '',
            'one_time_password_confirm' => '',
        ]);
        self::assertResponseRedirects($exportUrl);
        $this->client->followRedirect();
        self::assertStringContainsString('Einmal-Passwort', (string) $this->client->getResponse()->getContent());

        // 2b. With fresh one-time password -> succeeds and contains ONLY Anna's data strictly inside Jan 2026
        $singleOneTimePw = 'DsgvoAnnaOneTime2026!';
        $crawlerSingle2 = $this->client->request('GET', $exportUrl);
        $tokenSingle2 = (string) $crawlerSingle2->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $downloadUrl, [
            '_token' => $tokenSingle2,
            'export_mode' => FacilityExportMode::SingleEmployee->value,
            'staff_id' => $staffA->toString(),
            'from_date' => '2026-01-01',
            'to_date' => '2026-01-31',
            'one_time_password' => $singleOneTimePw,
            'one_time_password_confirm' => $singleOneTimePw,
        ]);
        self::assertResponseIsSuccessful();

        $singleZipBinary = (string) $this->client->getResponse()->getContent();
        $this->assertZipDecryptsOnlyWith($singleZipBinary, $singleOneTimePw, $carrierMasterPw);
        $singleFiles = $this->decryptAndVerifyZip($singleZipBinary, $singleOneTimePw);

        self::assertArrayHasKey('manifest.json', $singleFiles);
        self::assertArrayHasKey('employee.json', $singleFiles);
        self::assertArrayHasKey('schedule.json', $singleFiles);
        self::assertArrayHasKey('time_tracking.json', $singleFiles);
        self::assertArrayHasKey('overtime_credits.json', $singleFiles);
        self::assertArrayHasKey('absence_requests.json', $singleFiles);

        $singleConcat = implode("\n", $singleFiles);
        self::assertStringContainsString('Anna Testperson', $singleConcat);
        self::assertStringContainsString('Fruehdienst Anna KW02', $singleConcat);
        self::assertStringContainsString('Elternabend Anna', $singleConcat);
        self::assertStringContainsString('Urlaub Anna Januar', $singleConcat);
        // Outside date range (KW20 in May) MUST NOT be included
        self::assertStringNotContainsString('Ausserhalb Zeitraum Mai', $singleConcat);
        // ZERO colleague data!
        self::assertStringNotContainsString('Bernd KollegeGeheim', $singleConcat);
        self::assertStringNotContainsString('Vertrauliche Notiz Bernd', $singleConcat);
        self::assertStringNotContainsString('Bernd Kollege Gutschrift', $singleConcat);
        self::assertStringNotContainsString('Urlaub Bernd Geheim', $singleConcat);
        self::assertStringNotContainsString($staffB->toString(), $singleConcat);

        // --- MODE 3: AnnualSummaries ---
        $crawlerAnnual = $this->client->request('GET', $exportUrl);
        $tokenAnnual = (string) $crawlerAnnual->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $downloadUrl, [
            '_token' => $tokenAnnual,
            'export_mode' => FacilityExportMode::AnnualSummaries->value,
            'year_scope' => 'selected',
            'selected_years' => ['2026'],
        ]);
        self::assertResponseIsSuccessful();

        $annualFiles = $this->decryptAndVerifyZip((string) $this->client->getResponse()->getContent(), $carrierMasterPw);
        self::assertArrayHasKey('manifest.json', $annualFiles);
        self::assertArrayHasKey('annual_summaries/2026.json', $annualFiles);

        /** @var array{period_key: string, employees: list<array{display_name: string, total_overtime_credit_minutes: int}>} $annual2026 */
        $annual2026 = json_decode($annualFiles['annual_summaries/2026.json'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('2026', $annual2026['period_key']);
        $annaRow = null;
        foreach ($annual2026['employees'] as $emp) {
            if ($emp['display_name'] === 'Anna Testperson') {
                $annaRow = $emp;
            }
        }
        self::assertNotNull($annaRow);
        self::assertSame(90, $annaRow['total_overtime_credit_minutes']);

        // Assert EVERY successful export wrote a SecurityAuditAction::FacilityDataExported entry without logging passwords
        $this->entityManager->clear();
        /** @var list<SecurityAuditLogEntity> $exportAuditEntries */
        $exportAuditEntries = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => SecurityAuditAction::FacilityDataExported->value,
        ]);
        self::assertCount(3, $exportAuditEntries);
        foreach ($exportAuditEntries as $entry) {
            $metaJson = json_encode($entry->getMetadata(), \JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($carrierMasterPw, $metaJson);
            self::assertStringNotContainsString($singleOneTimePw, $metaJson);
        }
    }

    private function assertZipDecryptsOnlyWith(string $zipBinary, string $expectedPassword, string $wrongPassword): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'dpz_func_zip_');
        self::assertNotFalse($tempFile);

        try {
            file_put_contents($tempFile, $zipBinary);

            $wrongZip = new \ZipArchive();
            self::assertTrue($wrongZip->open($tempFile) === true);
            $wrongZip->setPassword($wrongPassword);
            self::assertFalse($wrongZip->getFromName('manifest.json'));
            $wrongZip->close();

            $goodZip = new \ZipArchive();
            self::assertTrue($goodZip->open($tempFile) === true);
            $goodZip->setPassword($expectedPassword);
            $manifest = $goodZip->getFromName('manifest.json');
            self::assertIsString($manifest);
            $goodZip->close();
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function decryptAndVerifyZip(string $zipBinary, string $password): array
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'dpz_func_zip_');
        self::assertNotFalse($tempFile);

        try {
            file_put_contents($tempFile, $zipBinary);

            $zip = new \ZipArchive();
            self::assertTrue($zip->open($tempFile) === true);
            $zip->setPassword($password);

            $manifestRaw = $zip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);

            /** @var array{schema_version: string, encryption: string, files: array<string, array{sha256: string, bytes: int}>} $manifest */
            $manifest = json_decode($manifestRaw, true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame('2.0', $manifest['schema_version']);
            self::assertSame('AES-256', $manifest['encryption']);

            $result = ['manifest.json' => $manifestRaw];
            foreach ($manifest['files'] as $entryPath => $meta) {
                $content = $zip->getFromName($entryPath);
                self::assertIsString($content, sprintf('Could not decrypt %s', $entryPath));
                self::assertSame($meta['sha256'], hash('sha256', $content), sprintf('SHA-256 mismatch for %s', $entryPath));
                self::assertSame($meta['bytes'], strlen($content));
                $result[$entryPath] = $content;
            }

            $zip->close();

            return $result;
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }
}
