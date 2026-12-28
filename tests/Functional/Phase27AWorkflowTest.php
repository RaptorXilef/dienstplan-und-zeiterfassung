<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Identity\Application\SystemOperations\SetupDetectionResult;
use App\Identity\Application\SystemOperations\SetupState;
use App\Identity\Infrastructure\Persistence\Entity\PasswordResetTokenEntity;
use App\SharedKernel\Domain\StaffId;
use App\Support\Application\Port\SupportTicketRepositoryInterface;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;
use App\Tests\Support\MutableClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

final class Phase27AWorkflowTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        unset($_ENV['APP_DEPLOY_TOKEN'], $_SERVER['APP_DEPLOY_TOKEN']);

        parent::tearDown();
    }

    public function testClusterAFacilitySwitcherSubpagesCarrierTerminologyAndDashboardCleanup(): void
    {
        $carrier = $this->createCarrier('Waermewerke Nord GmbH');
        $carrier->updateDetails(
            name: $carrier->getName(),
            termOrgSingular: 'Unternehmen',
            termOrgPlural: 'Unternehmen',
            termRegionSingular: 'Bezirk',
            termRegionPlural: 'Bezirke',
            termUnitSingular: 'Heizwerk',
            termUnitPlural: 'Heizwerke',
            updateTerminology: true,
        );
        $carrier->setExportZipPasswordEncrypted('v2:test-encrypted-carrier-pw');
        $this->entityManager->flush();

        $facilityA = $this->createFacility('Heizwerk Nord', FacilityType::Kita, 2026, $carrier->getId());
        $facilityB = $this->createFacility('Heizwerk Sued', FacilityType::Kita, 2026, $carrier->getId());

        $superAdmin = $this->createUser(
            email: 'super-27a@example.test',
            displayName: 'Super 27A',
            plainPassword: 'SuperPassword27A!',
            role: UserRole::SuperAdmin,
        );
        $this->loginUserWithMfa($superAdmin);

        $idA = $facilityA->getIdString();
        $idB = $facilityB->getIdString();
        $carrierId = $carrier->getIdString();

        // 1. Facility switcher preserves schedule codes, mail settings, lead approval settings, and annual summary
        $switcherChecks = [
            sprintf('/facilities/%s/settings/schedule-codes', $idA) => sprintf('/facilities/%s/settings/schedule-codes', $idB),
            sprintf('/facilities/%s/mail-settings', $idA) => sprintf('/facilities/%s/mail-settings', $idB),
            sprintf('/facilities/%s/lead-approval-settings', $idA) => sprintf('/facilities/%s/lead-approval-settings', $idB),
            sprintf('/facilities/%s/reports/annual/2026', $idA) => sprintf('/facilities/%s/reports/annual-summary', $idB),
        ];

        foreach ($switcherChecks as $sourceUrl => $expectedTargetHref) {
            $crawler = $this->client->request('GET', $sourceUrl);
            self::assertResponseIsSuccessful(sprintf('Expected 200 OK on %s', $sourceUrl));
            $optionHrefs = $crawler->filter('#facility-switcher-popover a[data-facility-switcher-item]')->each(
                static fn ($node): string => (string) $node->attr('href'),
            );
            self::assertContains(
                $expectedTargetHref,
                $optionHrefs,
                sprintf('Switcher on %s must preserve target subpage %s.', $sourceUrl, $expectedTargetHref),
            );
        }

        // 2. Harmonized back-links and org_terms_for_carrier across all 5 carrier sub-pages + _carrier_subnav
        $carrierPages = [
            sprintf('/carriers/%s/branding', $carrierId),
            sprintf('/carriers/%s/ees-settings', $carrierId),
            sprintf('/carriers/%s/export-password', $carrierId),
            sprintf('/carriers/%s/terminology', $carrierId),
            sprintf('/carriers/%s/schedule-codes', $carrierId),
        ];

        foreach ($carrierPages as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful(sprintf('Failed to load %s', $url));
            $html = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString('Zurueck zur Unternehmen-Verwaltung', $html, sprintf('Missing harmonized back-link on %s', $url));
            self::assertStringNotContainsString('Zurueck zu Traegern', $html, sprintf('Legacy back-link still present on %s', $url));
            self::assertSame(
                'Unternehmen-Konfiguration: Waermewerke Nord GmbH',
                $crawler->filter('nav.carrier-subnav')->attr('aria-label'),
            );
        }

        // schedule_codes_carrier & settings use dynamic org_terms
        $codesHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Neue Unternehmen-Vorlage anlegen', $codesHtml);
        self::assertStringContainsString('Unternehmen-Vorgaben (vererbt an alle Heizwerke)', $codesHtml);

        $this->client->request('GET', sprintf('/facilities/%s/settings', $idA));
        self::assertResponseIsSuccessful();
        $settingsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Unternehmen (optional)', $settingsHtml);
        self::assertStringContainsString('Vom Unternehmen vorgegeben', $settingsHtml);
        self::assertStringContainsString('Von Unternehmen uebernehmen', $settingsHtml);

        // 3. DashboardController::show() renders cleanly after unused flag cleanup
        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $idA));
        self::assertResponseIsSuccessful();
    }

    public function testClusterBReleasesKioskSickLeaveCalendarContinuityAndOvertimeCredits(): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Cluster B 27A', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Sonne', 1));

        $staffId = StaffId::fromString('019b7700-0000-7000-8000-000000000021');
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
                    id: $staffId,
                    displayName: 'Mina Musterkraft',
                    personnelNumber: 'M-27A',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-27a-b@example.test',
            displayName: 'Leitung 27A',
            plainPassword: 'LeitungPassword27A!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $id = $facility->getIdString();

        // 1. Public Kiosk pages: /kiosk code-source hint & /kiosk/{facilityId} PWA help trigger
        $entryCrawler = $this->client->request('GET', '/kiosk');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $entryCrawler->filter('[data-kiosk-code-source-hint]'));
        self::assertStringContainsString(
            'Den Einrichtungs-Code erhalten Sie von Ihrer Einrichtungsleitung.',
            $entryCrawler->filter('[data-kiosk-code-source-hint]')->text(),
        );

        $kioskCrawler = $this->client->request('GET', sprintf('/kiosk/%s', $id));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $kioskCrawler->filter('[data-kiosk-install-btn]'));
        self::assertCount(1, $kioskCrawler->filter('[data-kiosk-pwa-help-trigger]'));
        self::assertCount(1, $kioskCrawler->filter('#kiosk-pwa-help[data-kiosk-pwa-help]'));

        $this->loginUserWithMfa($leitung);

        // 2. Releases page: year-switch guard dialog, JS-hideable submit button, plain-German copy
        $releasesCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/releases', $id));
        self::assertResponseIsSuccessful();
        $releasesHtml = (string) $this->client->getResponse()->getContent();
        self::assertCount(1, $releasesCrawler->filter('dialog#release-year-leave-dialog[data-release-year-leave-dialog]'));
        self::assertCount(1, $releasesCrawler->filter('button[data-release-year-submit]'));
        self::assertCount(2, $releasesCrawler->filter('a[data-release-year-link]'));
        self::assertStringNotContainsString('ISO-8601', $releasesHtml);
        self::assertStringNotContainsString('Anti-Spam-Buendelung', $releasesHtml);
        self::assertStringNotContainsString('1-zu-1-Einzel-E-Mail', $releasesHtml);
        self::assertStringContainsString('deutschem Kalenderstandard', $releasesHtml);
        self::assertStringContainsString('eigene persoenliche E-Mail', $releasesHtml);
        self::assertStrictCspHtml($releasesHtml);

        // 3. Browser clock dashboard: Kiosk-PIN discovery hint linking to /account/security
        $clockCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $id));
        self::assertResponseIsSuccessful();
        $pinHint = $clockCrawler->filter('[data-tt-kiosk-pin-hint]');
        self::assertCount(1, $pinHint);
        self::assertSame('/account/security', $pinHint->filter('a')->attr('href'));

        // 4. Management sick-leave form: live workday status element + confirmation dialog + intact POST submit
        $sickCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=sick_leave', $id));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $sickCrawler->filter('form[data-sick-leave-wizard-form][data-today-iso="2026-06-15"]'));
        self::assertCount(1, $sickCrawler->filter('[data-sick-wizard-workdays]'));
        self::assertCount(1, $sickCrawler->filter('dialog#sick-leave-confirm-dialog[data-sick-leave-confirm-dialog]'));

        $sickForm = $sickCrawler->selectButton('Krankmeldung in Dienstplan eintragen')->form([
            'staff_id' => $staffId->toString(),
            'sick_leave_type' => 'Krank mit Attest',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-16',
            'note' => 'AU Test 27A',
        ]);
        $this->client->submit($sickForm);
        self::assertResponseRedirects();

        // 5. Calendar Year <-> Month continuity via ?month= query param
        $monthCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/4/%s', $id, $staffId->toString()));
        self::assertResponseIsSuccessful();
        $yearSwitcherHref = (string) $monthCrawler->filter('nav[aria-label="Kalenderansicht wechseln"] a')->first()->attr('href');
        self::assertStringContainsString('/calendar/year/2026/'.$staffId->toString(), $yearSwitcherHref);
        self::assertStringContainsString('month=4', $yearSwitcherHref);

        $yearWithMonthCrawler = $this->client->request('GET', $yearSwitcherHref);
        self::assertResponseIsSuccessful();
        $monthSwitcherHref = (string) $yearWithMonthCrawler->filter('nav[aria-label="Kalenderansicht wechseln"] a')->first()->attr('href');
        self::assertSame(sprintf('/facilities/%s/calendar/month/2026/4/%s', $id, $staffId->toString()), $monthSwitcherHref);
        self::assertStringContainsString(
            sprintf('/facilities/%s/reports/timesheet/%s/2026/4', $id, $staffId->toString()),
            (string) $this->client->getResponse()->getContent(),
        );
        $prevYearHref = (string) $yearWithMonthCrawler->filter('.cal-nav-controls a')->first()->attr('href');
        self::assertStringContainsString('/calendar/year/2025/'.$staffId->toString(), $prevYearHref);
        self::assertStringContainsString('month=4', $prevYearHref);

        // Direct bookmark without ?month= on a past year falls back cleanly to January (month 1)
        $directPastYearCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/year/2025/%s', $id, $staffId->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame(
            sprintf('/facilities/%s/calendar/month/2025/1/%s', $id, $staffId->toString()),
            (string) $directPastYearCrawler->filter('nav[aria-label="Kalenderansicht wechseln"] a')->first()->attr('href'),
        );

        // 6. Overtime Credits: MPA spelled out + data-track-unsaved on grant POST form ONLY + unsaved dialog
        $creditsCrawler = $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $id));
        self::assertResponseIsSuccessful();
        $creditsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('MPA (mittelbare paedagogische Arbeit)', $creditsHtml);
        self::assertCount(1, $creditsCrawler->filter('form[data-overtime-credit-form][data-track-unsaved]'));
        self::assertCount(0, $creditsCrawler->filter('form[method="get"][data-track-unsaved]'));
        self::assertCount(1, $creditsCrawler->filter('dialog#unsaved-changes-dialog[data-unsaved-dialog]'));
        self::assertStrictCspHtml($creditsHtml);
    }

    public function testClusterCAuthPasswordTogglesSupportCollapsedDetailsMfaDeploySecurityCopyAndAdminHitCount(): void
    {
        // 1. /setup responds 200 before any SuperAdmin exists, and Step 2 renders password toggles for both setup inputs
        $this->client->request('GET', '/setup');
        self::assertResponseIsSuccessful();

        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);
        /** @var RequestStack $requestStack */
        $requestStack = static::getContainer()->get(RequestStack::class);
        $setupRequest = Request::create('/setup');
        $setupRequest->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($setupRequest);
        try {
            $setupHtml = $twig->render('identity/setup.html.twig', [
                'detection' => new SetupDetectionResult(
                    state: SetupState::NoSuperAdmin,
                    driverName: 'pdo_sqlite',
                ),
                'migrationStatus' => null,
                'tablesReady' => true,
                'isProduction' => false,
                'tokenRequired' => false,
                'setupBlockedByMissingProdToken' => false,
                'minTokenLength' => 16,
                'minPasswordLength' => 12,
            ]);
        } finally {
            $requestStack->pop();
        }
        $setupCrawler = new Crawler($setupHtml);
        self::assertCount(1, $setupCrawler->filter('button.touch-action[data-password-toggle][data-password-target="setup-password"]'));
        self::assertCount(1, $setupCrawler->filter('button.touch-action[data-password-toggle][data-password-target="setup-confirm-password"]'));
        self::assertStrictCspHtml($setupHtml);

        // 2. /login renders password toggle for #login-password
        $loginCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $loginCrawler->filter('button.touch-action[data-password-toggle][data-password-target="login-password"]'));
        self::assertStrictCspHtml((string) $this->client->getResponse()->getContent());

        // 3. /reset-password/{token} renders password toggles for both reset inputs
        $admin = $this->createUser(
            email: 'admin-27a-c@example.test',
            displayName: 'Admin 27A',
            plainPassword: 'AdminPassword27A!',
            role: UserRole::SuperAdmin,
        );
        $rawToken = bin2hex(random_bytes(32));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->entityManager->persist(new PasswordResetTokenEntity(
            id: Uuid::v7()->toRfc4122(),
            userId: $admin->getId(),
            tokenHash: hash('sha256', $rawToken),
            expiresAt: $now->modify('+30 minutes'),
            createdAt: $now,
            requestedFromIp: '127.0.0.1',
        ));
        $this->entityManager->flush();

        $resetCrawler = $this->client->request('GET', '/reset-password/'.$rawToken);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $resetCrawler->filter('button.touch-action[data-password-toggle][data-password-target="reset-new-password"]'));
        self::assertCount(1, $resetCrawler->filter('button.touch-action[data-password-toggle][data-password-target="reset-confirm-password"]'));
        self::assertStrictCspHtml((string) $this->client->getResponse()->getContent());

        // 4. /deploy highlights Status Preview as btn-primary, guards Migrate with dialog, and includes Vite script
        $_ENV['APP_DEPLOY_TOKEN'] = 'deploy-token-phase-27a-test-secret';
        $_SERVER['APP_DEPLOY_TOKEN'] = 'deploy-token-phase-27a-test-secret';

        $deployCrawler = $this->client->request('GET', '/deploy');
        self::assertResponseIsSuccessful();
        $deployHtml = (string) $this->client->getResponse()->getContent();
        self::assertCount(1, $deployCrawler->filter('button.btn-primary[name="action"][value="status_preview"]'));
        self::assertCount(1, $deployCrawler->filter('button.btn-secondary[name="action"][value="migrate_and_clear_cache"][data-deploy-migrate-trigger]'));
        self::assertCount(1, $deployCrawler->filter('dialog#deploy-migrate-confirm-dialog[data-deploy-migrate-dialog]'));
        self::assertCount(1, $deployCrawler->filter('script[type="module"]'));
        self::assertStrictCspHtml($deployHtml);

        // 5. /mfa/verify keeps RFC 6238 inside the calm (i) info tooltip
        $this->enrollTotpForUser($admin);
        $loginForm = $this->client->request('GET', '/login')->selectButton('Anmelden')->form([
            '_username' => 'admin-27a-c@example.test',
            '_password' => 'AdminPassword27A!',
        ]);
        $this->client->submit($loginForm);
        $mfaCrawler = $this->client->request('GET', '/mfa/verify');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $mfaCrawler->filter('#info-tip-mfa-verify-totp-tip'));
        self::assertStringContainsString('RFC 6238', $mfaCrawler->filter('#info-tip-mfa-verify-totp-tip')->text());

        // Complete MFA login for authenticated checks
        $this->loginUserWithMfa($admin);

        // 6. /account/security uses plain-German "eigene persoenliche E-Mail-Adresse"
        $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $securityHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('eigene persoenliche E-Mail-Adresse', $securityHtml);
        self::assertStringNotContainsString('per 1-zu-1-E-Mail', $securityHtml);

        // 7. /support hides technical context_route inside collapsed <details> while preserving prefilled value on POST
        $supportCrawler = $this->client->request('GET', '/support?from=%2Ffacilities%2Fdemo%2Fschedule');
        self::assertResponseIsSuccessful();
        $details = $supportCrawler->filter('details[data-support-technical-details]');
        self::assertCount(1, $details);
        self::assertNull($details->attr('open'));
        self::assertSame('/facilities/demo/schedule', $details->filter('#support-context-route')->attr('value'));

        $supportForm = $supportCrawler->selectButton('Meldung absenden')->form([
            'category' => SupportTicketCategory::Bug->value,
            'urgency' => SupportTicketUrgency::High->value,
            'subject' => 'Phase 27A Kontextpfad-Test',
            'description' => 'Der vorausgefuellte Pfad muss trotz zugeklapptem Details-Block uebermittelt werden.',
        ]);
        $this->client->submit($supportForm);
        self::assertResponseRedirects();

        /** @var SupportTicketRepositoryInterface $ticketRepo */
        $ticketRepo = static::getContainer()->get(SupportTicketRepositoryInterface::class);
        $tickets = $ticketRepo->findForReporter($admin->getId(), 'all', 10);
        self::assertCount(1, $tickets);
        self::assertSame('/facilities/demo/schedule', $tickets[0]->getContextRoute());

        // Add a second resolved ticket to verify both sort hints on /admin/support
        $resolvedTicket = new SupportTicketEntity(
            id: Uuid::v7()->toRfc4122(),
            ticketNumber: 'SUP-2026-0999',
            category: SupportTicketCategory::Bug,
            urgency: SupportTicketUrgency::Normal,
            subject: 'Bereits erledigt 27A',
            description: 'Erledigter Test-Eintrag',
            reporterUserId: $admin->getId(),
            reporterNameSnapshot: $admin->getDisplayName(),
            reporterRoleSnapshot: $admin->highestRole()->label(),
            contextCarrierId: null,
            contextFacilityId: null,
            contextFacilityName: null,
            contextRoute: null,
            createdAt: $now->modify('-1 hour'),
        );
        $resolvedTicket->changeStatus(SupportTicketStatus::Resolved, $admin->getId(), $now);
        $ticketRepo->save($resolvedTicket);

        // 8. /admin/support displays visible hit count and accurate sort hint for active vs resolved
        $adminSupportActive = $this->client->request('GET', '/admin/support');
        self::assertResponseIsSuccessful();
        $activeMeta = trim($adminSupportActive->filter('[data-support-admin-results-meta]')->text());
        self::assertStringContainsString('1 Treffer angezeigt', $activeMeta);
        self::assertStringContainsString('Sortierung: nach Dringlichkeit, aelteste zuerst', $activeMeta);

        $adminSupportResolved = $this->client->request('GET', '/admin/support?status=resolved');
        self::assertResponseIsSuccessful();
        $resolvedMeta = trim($adminSupportResolved->filter('[data-support-admin-results-meta]')->text());
        self::assertStringContainsString('1 Treffer angezeigt', $resolvedMeta);
        self::assertStringContainsString('Sortierung: zuletzt erledigt zuerst', $resolvedMeta);
    }

    private static function assertStrictCspHtml(string $html): void
    {
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=\s*["\']/i', $html, 'Inline style attributes are forbidden by strict CSP.');
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=\s*["\']/i', $html, 'Inline event handlers are forbidden by strict CSP.');
    }
}
