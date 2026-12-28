<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Support\Application\Port\SupportTicketRepositoryInterface;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;
use App\Tests\Support\MutableClock;
use Symfony\Component\Uid\Uuid;

final class Phase26DWorkflowTest extends DatabaseWebTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];

        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testSystemMaintenanceAction5RequiresStepUpKeyRotationDefaultsToDryRunAndTripleRepetitionRemoved(): void
    {
        $superAdmin = $this->createUser(
            email: 'super26d-sys@example.test',
            displayName: 'Super 26D',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $plainSecret = $this->enrollTotpForUser($superAdmin);
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();

        // Action #5 button opens Step-Up dialog instead of immediate submit
        self::assertCount(1, $crawler->filter('button[data-dialog-open="dialog-step-up-retention"]'));
        self::assertCount(1, $crawler->filter('#dialog-step-up-retention form[action="/admin/system/account-retention/run"]'));
        self::assertCount(1, $crawler->filter('#dialog-step-up-retention [data-step-up-section]'));

        // Key rotation dialog defaults to Dry-Run checked
        $dryRunCheckbox = $crawler->filter('#dialog-step-up-rotate input[name="dry_run"]');
        self::assertCount(1, $dryRunCheckbox);
        self::assertNotNull($dryRunCheckbox->attr('checked'));

        // Plain-German labels & streamlined MFA card (no duplicate "Verschluesselung & MFA-Status")
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Verschluesselung &amp; MFA-Status', $html);
        self::assertStringContainsString('MFA-Abdeckung &amp; Verschluesselungspruefung', $html);
        self::assertStringContainsString('Cache-Speicher &amp; Vorlagen', $html);
        self::assertStringContainsString('Sicherheitsnotfall', $html);

        // Action #5 rejected without Step-Up
        $retentionToken = (string) $crawler->filter('#dialog-step-up-retention input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system/account-retention/run', [
            '_token' => $retentionToken,
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Passwort');

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        self::assertNotEmpty($auditRepo->findLatest(10, SecurityAuditAction::SystemMaintenanceStepUpFailed->value));
        self::assertCount(0, $auditRepo->findLatest(10, SecurityAuditAction::RetentionRunExecuted->value));

        // Action #5 succeeds with valid Step-Up (password + fresh TOTP)
        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $this->client->request('POST', '/admin/system/account-retention/run', [
            '_token' => $retentionToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => $totpService->computeCode($plainSecret),
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Aufbewahrungspruefung');
        self::assertNotEmpty($auditRepo->findLatest(10, SecurityAuditAction::RetentionRunExecuted->value));
    }

    public function testSixHighImpactConfirmationDialogsAndAccountSecurityEnhancements(): void
    {
        $carrier = $this->createCarrier('Traeger 26D Dialoge');
        $carrier->setExportZipPasswordEncrypted('v2:dummy-encrypted-value-for-ui-state');
        $facility = $this->createFacility('Kita 26D Dialoge', FacilityType::Kita, 2026, $carrier->getId());
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Sonne', 1));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Mina Dialog',
            areaId: $area->getId(),
            weeklyHours: 39.0,
        ));

        $rawAvatarDir = static::getContainer()->getParameter('app.avatar_storage_dir');
        self::assertIsString($rawAvatarDir);
        $avatarDir = $rawAvatarDir;
        if (!is_dir($avatarDir)) {
            mkdir($avatarDir, 0775, true);
        }
        $superAvatarFile = 'super-26d-test.webp';
        $targetAvatarFile = 'mina-26d-test.webp';
        file_put_contents($avatarDir.\DIRECTORY_SEPARATOR.$superAvatarFile, 'RIFF0000WEBP');
        file_put_contents($avatarDir.\DIRECTORY_SEPARATOR.$targetAvatarFile, 'RIFF0000WEBP');
        $this->tempFiles[] = $avatarDir.\DIRECTORY_SEPARATOR.$superAvatarFile;
        $this->tempFiles[] = $avatarDir.\DIRECTORY_SEPARATOR.$targetAvatarFile;

        $superAdmin = $this->createUser('super-26d-dlg@example.test', 'Super Dialog', 'SuperPass123!', UserRole::SuperAdmin);
        $superAdmin->setAvatarFilename($superAvatarFile);
        $superAdmin->setKioskPinHash(password_hash('1234', \PASSWORD_DEFAULT), new \DateTimeImmutable('2026-06-01 10:00:00', new \DateTimeZone('UTC')));

        $targetUser = $this->createUser(
            email: 'mina-26d-dlg@example.test',
            displayName: 'Mina Dialog',
            plainPassword: 'UserPass123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
        );
        $targetUser->setAvatarFilename($targetAvatarFile);

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($superAdmin);
        $userRepo->save($targetUser);

        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $superAdmin->getId(),
            facilityId: $facility->getId(),
            type: NotificationType::ShiftSwapRequested,
            title: 'Test-Benachrichtigung 26D',
            body: 'Bestaetigungsdialog pruefen.',
            actionUrl: null,
        ));

        $this->loginUserWithMfa($superAdmin);

        // 1 + 6a: /account/security (Kiosk PIN delete dialog, unique avatar delete dialog, new title, top jump badges, unsaved root)
        $secCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Mein Konto, Einstellungen & Sicherheit');
        self::assertCount(1, $secCrawler->filter('a.badge-jump-link[href="#security-kiosk-pin-card"]'));
        self::assertCount(1, $secCrawler->filter('a.badge-jump-link[href="#security-start-page-card"]'));
        self::assertCount(1, $secCrawler->filter('[data-unsaved-root]'));
        self::assertCount(1, $secCrawler->filter('dialog#security-unsaved-dialog'));
        self::assertCount(1, $secCrawler->filter('button[data-dialog-open="dialog-confirm-delete-kiosk-pin"]'));
        self::assertCount(1, $secCrawler->filter('dialog#dialog-confirm-delete-kiosk-pin form input[name="_token"]'));
        self::assertCount(1, $secCrawler->filter('button[data-dialog-open="security-avatar-file-delete-dialog"]'));
        self::assertCount(1, $secCrawler->filter('dialog#security-avatar-file-delete-dialog form input[name="_token"]'));
        self::assertCount(1, $secCrawler->filter('input#account-idle-timeout-seconds[data-seconds-preview="account-idle-timeout-preview"]'));

        // 2 + 3 + 6b: /accounts/{id}/edit (Lock dialog, Promote dialog, unique user-edit avatar delete dialog, data-track-unsaved)
        $editCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $targetUser->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $editCrawler->filter('form[data-account-form][data-track-unsaved]'));
        self::assertCount(1, $editCrawler->filter('form#account-promote-form[data-track-unsaved]'));
        self::assertCount(1, $editCrawler->filter('button[data-promote-confirm-open]'));
        self::assertCount(1, $editCrawler->filter('dialog#dialog-confirm-promote-user button[type="submit"][form="account-promote-form"]'));
        self::assertCount(1, $editCrawler->filter('button[data-dialog-open="dialog-confirm-lock-user"]'));
        self::assertCount(1, $editCrawler->filter('dialog#dialog-confirm-lock-user form input[name="active"][value="0"]'));
        self::assertCount(1, $editCrawler->filter('button[data-dialog-open="user-edit-avatar-file-delete-dialog"]'));
        self::assertCount(1, $editCrawler->filter('dialog#user-edit-avatar-file-delete-dialog form input[name="_token"]'));

        // 4: /carriers/{id}/export-password (Clear password dialog)
        $carrierPwCrawler = $this->client->request('GET', sprintf('/carriers/%s/export-password', $carrier->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $carrierPwCrawler->filter('button[data-dialog-open="dialog-confirm-clear-carrier-export-pw"]'));
        self::assertCount(1, $carrierPwCrawler->filter('dialog#dialog-confirm-clear-carrier-export-pw form input[name="action"][value="clear"]'));

        // 5: /notifications (Delete selected dialog + retention info tip)
        $notifCrawler = $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $notifCrawler->filter('button[data-dialog-open="notifications-delete-selected-dialog"]'));
        self::assertCount(1, $notifCrawler->filter('dialog#notifications-delete-selected-dialog [data-notifications-delete-selected-count]'));
        self::assertCount(1, $notifCrawler->filter('dialog#notifications-delete-selected-dialog button[type="submit"][form="notifications-bulk-delete-form"]'));
        self::assertCount(1, $notifCrawler->filter('[data-info-tip]'));
    }

    public function testMailSettingsThreeTabsCronDisclosureFallbackNoticeAndSupportSingleReplyChannel(): void
    {
        $carrier = $this->createCarrier('Traeger 26D Mail');
        $facility = $this->createFacility('Kita 26D Mail', FacilityType::Kita, 2026, $carrier->getId());
        $superAdmin = $this->createUser('super-26d-mail@example.test', 'Super Mail', 'SuperPass123!', UserRole::SuperAdmin);
        $reporter = $this->createUser('melder-26d@example.test', 'Melder 26D', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId());

        // Seed a support ticket with legacy reporterReply
        /** @var SupportTicketRepositoryInterface $ticketRepo */
        $ticketRepo = static::getContainer()->get(SupportTicketRepositoryInterface::class);
        $now = new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('UTC'));
        $ticket = new SupportTicketEntity(
            id: Uuid::v7()->toRfc4122(),
            ticketNumber: 'SUP-2026-9901',
            category: SupportTicketCategory::Bug,
            urgency: SupportTicketUrgency::High,
            subject: 'Legacy Reply Preservation Test',
            description: 'Prueft den einzigen oeffentlichen Antwortkanal.',
            reporterUserId: $reporter->getId(),
            reporterNameSnapshot: $reporter->getDisplayName(),
            reporterRoleSnapshot: $reporter->highestRole()->label(),
            contextCarrierId: $carrier->getId(),
            contextFacilityId: $facility->getId(),
            contextFacilityName: $facility->getName(),
            contextRoute: '/schedule/week',
            createdAt: $now,
        );
        $ticket->updateNotes('Alte Notiz', 'Historischer Alttext bleibt erhalten.', $now);
        $ticketRepo->save($ticket);

        $this->loginUserWithMfa($superAdmin);

        // 1. Carrier Mail Settings: 3 calm tabs, hidden cron secret row when disabled, locked global fallback notice
        $mailCrawler = $this->client->request('GET', sprintf('/carriers/%s/mail-settings', $carrier->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $mailCrawler->filter('[data-section-tabs="mail-settings"][data-unsaved-root]'));
        self::assertCount(1, $mailCrawler->filter('#mail-tab-btn-versand'));
        self::assertCount(1, $mailCrawler->filter('#mail-tab-btn-ausloeser'));
        self::assertCount(1, $mailCrawler->filter('#mail-tab-btn-cron'));
        self::assertCount(1, $mailCrawler->filter('form#mail-settings-form[data-track-unsaved]'));
        self::assertNotNull($mailCrawler->filter('[data-mail-custom-cron-secret-row]')->attr('hidden'));
        $mailHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Globaler Fallback ist durch den Superadmin gesperrt.', $mailHtml);
        self::assertStringContainsString('Aktuell ohne Wirkung:', $mailHtml);
        self::assertStringContainsString('Standard-Verschluesselung (STARTTLS, Port 587)', $mailHtml);
        self::assertStringContainsString('OAuth2 Erneuerungstoken (Refresh-Token)', $mailHtml);

        // 2. Support Admin Detail: no editable textarea[name="reporter_reply"], legacy text read-only & preserved on save
        $supportCrawler = $this->client->request('GET', '/admin/support/'.$ticket->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $supportCrawler->filter('textarea[name="reporter_reply"]'));
        self::assertCount(1, $supportCrawler->filter('[data-legacy-reporter-reply]'));
        self::assertSelectorTextContains('[data-legacy-reporter-reply]', 'Historischer Alttext bleibt erhalten.');

        $this->client->submit($supportCrawler->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::InProgress->value,
            'urgency' => SupportTicketUrgency::High->value,
            'assigned_admin_user_id' => $superAdmin->getIdString(),
            'new_tags' => '',
            'internal_note' => 'Aktualisierte interne Notiz',
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticket->getId());

        $this->entityManager->clear();
        $reloadedTicket = $ticketRepo->findById($ticket->getId());
        self::assertNotNull($reloadedTicket);
        self::assertSame('Historischer Alttext bleibt erhalten.', $reloadedTicket->getReporterReply());
        self::assertSame('Aktualisierte interne Notiz', $reloadedTicket->getInternalNote());
    }

    public function testDeclutteredListsSecuritySettingsAndAuditLogFilters(): void
    {
        $carrier = $this->createCarrier('Traeger 26D Listen');
        $facilityA = $this->createFacility('Kita Liste A', FacilityType::Kita, 2026, $carrier->getId());
        $facilityB = $this->createFacility('Kita Liste B', FacilityType::Kita, 2026, $carrier->getId());
        $superAdmin = $this->createUser('super-26d-list@example.test', 'Super Listen', 'SuperPass123!', UserRole::SuperAdmin);
        $this->createUser('leitung-list-a@example.test', 'Leitung A', 'UserPass123!', UserRole::Leitung, facilityId: $facilityA->getId());
        $this->createUser('leitung-list-b@example.test', 'Leitung B', 'UserPass123!', UserRole::Leitung, facilityId: $facilityB->getId());

        /** @var SecurityAuditLogger $auditLogger */
        $auditLogger = static::getContainer()->get(SecurityAuditLogger::class);
        $auditLogger->record($superAdmin, SecurityAuditAction::FacilityDataExported, 'facility', 'fac-audit-target-26d');
        $auditLogger->record($superAdmin, SecurityAuditAction::UserCreated, 'user', 'usr-audit-target-26d');

        $this->loginUserWithMfa($superAdmin);

        // 1. /accounts: list on top + filter bar + collapsed create details
        $accountsCrawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $accountsHtml = (string) $this->client->getResponse()->getContent();
        $posList = strpos($accountsHtml, 'Vorhandene Konten');
        $posCreate = strpos($accountsHtml, 'Neues Benutzerkonto anlegen');
        self::assertIsInt($posList);
        self::assertIsInt($posCreate);
        self::assertLessThan($posCreate, $posList);
        self::assertCount(1, $accountsCrawler->filter('[data-accounts-list-root] [data-accounts-filter-search]'));
        self::assertCount(1, $accountsCrawler->filter('[data-accounts-filter-facility]'));
        self::assertNull($accountsCrawler->filter('#accounts-create-details')->attr('open'));

        // 2. /admin/permission-groups, /admin/facility-types, /admin/terminology: list on top
        foreach (
            [
                ['/admin/permission-groups', 'Vorhandene Berechtigungsgruppen', 'Neue Berechtigungsgruppe anlegen'],
                ['/admin/facility-types', 'Vorhandene Einrichtungstypen', 'Neuen Einrichtungstyp anlegen'],
                ['/admin/terminology', 'Vorhandene 3-Ebenen-Vorlagen', 'Neue 3-Ebenen-Vorlage anlegen'],
            ] as [$route, $listHeading, $createHeading]
        ) {
            $this->client->request('GET', $route);
            self::assertResponseIsSuccessful();
            $pageHtml = (string) $this->client->getResponse()->getContent();
            $listIdx = strpos($pageHtml, $listHeading);
            $createIdx = strpos($pageHtml, $createHeading);
            self::assertIsInt($listIdx, sprintf('List heading missing on %s', $route));
            self::assertIsInt($createIdx, sprintf('Create heading missing on %s', $route));
            self::assertLessThan($createIdx, $listIdx, sprintf('List must appear before Create form on %s', $route));
        }

        // 3. /admin/security-settings: seconds previews, data-track-unsaved, no duplicate overview card
        $secSettingsCrawler = $this->client->request('GET', '/admin/security-settings');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $secSettingsCrawler->filter('form[data-track-unsaved]'));
        self::assertCount(5, $secSettingsCrawler->filter('input[data-seconds-preview]'));
        self::assertStringNotContainsString('Aktuelle Richtlinie im Ueberblick', (string) $this->client->getResponse()->getContent());

        // 4. /admin/audit-log: search, category=export, date range, count banner, German timestamps
        $this->client->request('GET', '/admin/audit-log?category=export&q=fac-audit-target-26d');
        self::assertResponseIsSuccessful();
        $auditHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('fac-audit-target-26d', $auditHtml);
        self::assertStringNotContainsString('usr-audit-target-26d', $auditHtml);
        self::assertStringContainsString('Zeige 1 von 1 Eintraegen', $auditHtml);
        self::assertMatchesRegularExpression('/\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2} UTC/', $auditHtml);

        // Date filter excluding future year yields 0
        $this->client->request('GET', '/admin/audit-log?from=2099-01-01&to=2099-12-31');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Zeige 0 von 0 Eintraegen', (string) $this->client->getResponse()->getContent());
    }

    public function testReportsYearRolloverExportAutoScheduleAndFunctionsUxFixes(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('UTC')));

        $carrier = $this->createCarrier('Traeger 26D Berichte');
        $facility = $this->createFacility('Kita 26D Berichte', FacilityType::Kita, 2026, $carrier->getId());
        $facility->setAnnualSummaryCutoffOverride(new AnnualCutoffDate(7, 31));
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe', 1));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $expiringSoonIso = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+20 days')->format('Y-m-d');
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Eva Bericht',
            areaId: $area->getId(),
            weeklyHours: 39.0,
            kitaRoles: [
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, $expiringSoonIso),
            ],
        ));

        // Seed existing target year 2027 workspace with 1 planned week to trigger #rollover-overwrite-dialog
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $sourceSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($sourceSnapshot);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $sourceSnapshot->facilityId,
            planningYear: 2027,
            facilityName: $sourceSnapshot->facilityName,
            facilityType: $sourceSnapshot->facilityType,
            breakCalculationSetting: $sourceSnapshot->breakCalculationSetting,
            areas: $sourceSnapshot->areas,
            staffMembers: $sourceSnapshot->staffMembers,
            weeks: [new WeekScheduleRecord(1, [])],
            automationConfig: $sourceSnapshot->automationConfig,
        ));

        $superAdmin = $this->createUser('super-26d-rep@example.test', 'Super Berichte', 'SuperPass123!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);

        // 1. Year rollover overwrite dialog states planned weeks remain preserved
        $rolloverCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $rolloverDialog = $rolloverCrawler->filter('#rollover-overwrite-dialog');
        self::assertCount(1, $rolloverDialog);
        self::assertStringContainsString('bleiben vollstaendig erhalten', $rolloverDialog->text());
        self::assertStringNotContainsString('Zieljahr 2027 ueberschreiben?', $rolloverDialog->text());

        // 2. Area schedule preserves weekend=1 in nav links & selects + unified Drucken / Als PDF speichern
        $areaCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/10?weekend=1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('button[data-print-trigger]', 'Drucken');
        self::assertStringNotContainsString('Drucken / PDF', (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('body', 'Als PDF speichern');
        $navLinks = $areaCrawler->filter('.report-toolbar a[href*="reports/areas"]');
        self::assertGreaterThanOrEqual(2, $navLinks->count());
        foreach ($navLinks as $linkNode) {
            self::assertInstanceOf(\DOMElement::class, $linkNode);
            self::assertStringContainsString('weekend=1', $linkNode->getAttribute('href'));
        }
        $weekOptionHref = (string) $areaCrawler->filter('#area-report-week-select option')->first()->attr('value');
        self::assertStringContainsString('weekend=1', $weekOptionHref);

        // 3. Annual summary links to real annualPeriod start month/year (August 2025 for 31.07. cutoff!)
        $annualCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $timesheetLinkHref = (string) $annualCrawler->filter('a.report-link')->first()->attr('href');
        self::assertStringContainsString('/reports/timesheet/'.$staff->id->toString().'/2025/8', $timesheetLinkHref);
        self::assertGreaterThanOrEqual(5, $annualCrawler->filter('[data-info-tip]')->count());

        // 4. Workspace export: password helpers + exact #tab-export-passwort fragment
        $exportCrawler = $this->client->request('GET', sprintf('/facilities/%s/export', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $exportCrawler->filter('a[href$="#tab-export-passwort"]'));
        self::assertCount(1, $exportCrawler->filter('button[data-password-generate][data-password-target="export-one-time-password"]'));
        self::assertCount(2, $exportCrawler->filter('button[data-password-toggle]'));

        // 5. Auto-schedule: Zum Wochenplan link + tooltips
        $autoCrawler = $this->client->request('GET', sprintf('/facilities/%s/automation/auto-schedule', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-header .card-actions', 'Zum Wochenplan');
        self::assertGreaterThanOrEqual(2, $autoCrawler->filter('[data-info-tip]')->count());

        // 6. Functions overview: collapsible details filter + dirty badge + 60-day expiry tooltip
        $fnCrawler = $this->client->request('GET', sprintf('/facilities/%s/functions', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $fnCrawler->filter('details.settings-collapsible form[data-functions-filter-form]'));
        self::assertCount(1, $fnCrawler->filter('[data-functions-filter-dirty]'));
        self::assertStringContainsString('60 Tagen', (string) $this->client->getResponse()->getContent());
    }
}
