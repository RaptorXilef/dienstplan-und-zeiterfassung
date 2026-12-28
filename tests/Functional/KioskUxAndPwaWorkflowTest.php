<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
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
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use App\Tests\Support\MutableIdleTimeoutClock;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class KioskUxAndPwaWorkflowTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /** @var CacheItemPoolInterface $cachePool */
        $cachePool = static::getContainer()->get('cache.app');
        $cachePool->clear();
    }

    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testLiveWorkTimeBreakdownDisplaysGrossBreakNetAndOvertimeOnKioskAndPersonalDashboard(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:00:00', $utc));

        $facility = $this->createKioskEnabledFacility('Kita Live Werte', 'kita-live');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c201');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Mia Muster', '2027-01-11');

        $employee = $this->createUser(
            email: 'mia.live@example.test',
            displayName: 'Mia Muster',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        // Enroll PIN via Kiosk password login
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());

        $crawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($crawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '4321',
            'pin_confirm' => '4321',
        ]));
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());

        // Switch to Kiosk PIN session and punch in at 08:00
        $pinCrawler = $this->client->followRedirect();
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '4321',
        ]));
        self::assertResponseRedirects($punchUrl);
        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($punchCrawler->selectButton('Einchecken')->form());
        self::assertResponseRedirects($punchUrl);
        $punchCrawler = $this->client->followRedirect();

        // Take a 1-minute short smoke break within the 120s idle window: 08:01 -> 08:02
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:01:00', $utc));
        $this->client->submit($punchCrawler->selectButton('Pause starten')->form());
        $punchCrawler = $this->client->followRedirect();

        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:02:00', $utc));
        $this->client->submit($punchCrawler->selectButton('Pause beenden')->form());
        $this->client->followRedirect();

        // Advance to 08:03:00 -> presence 3 min (00:03 h), break 1 min, net 2 min (00:02 h), planned 360 min -> delta -05:58 h
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:03:00', $utc));
        $liveCrawler = $this->client->request('GET', $punchUrl);
        self::assertResponseIsSuccessful();

        $summaryText = $liveCrawler->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('Geplanter Dienst', $summaryText);
        self::assertStringContainsString('08:00 - 14:00', $summaryText);
        self::assertStringContainsString('06:00 h', $summaryText);
        self::assertStringContainsString('Anwesenheit', $summaryText);
        self::assertStringContainsString('Brutto', $summaryText);
        self::assertStringContainsString('00:03 h', $summaryText);
        self::assertStringContainsString('Pausen', $summaryText);
        self::assertStringContainsString('1 min', $summaryText);
        self::assertStringContainsString('Arbeitszeit', $summaryText);
        self::assertStringContainsString('Netto', $summaryText);
        self::assertStringContainsString('00:02 h', $summaryText);
        self::assertStringContainsString('Mehrzeit', $summaryText);
        self::assertStringContainsString('-05:58 h', $summaryText);

        // Also check personal time-tracking dashboard renders the same live summary
        $this->client->submit($liveCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($kioskUrl);

        $this->loginUserWithMfa($employee);
        $clock->setNow(new \DateTimeImmutable('2027-01-11 14:06:00', $utc));
        $personalCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $personalText = $personalCrawler->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('Anwesenheit', $personalText);
        self::assertStringContainsString('Brutto', $personalText);
        self::assertStringContainsString('06:06 h', $personalText);
        self::assertStringContainsString('1 min', $personalText);
        self::assertStringContainsString('06:05 h', $personalText);
        self::assertStringContainsString('+00:05 h', $personalText);
    }

    public function testPrivacySafeKioskEntryKioskCodeSettingsHintAndDashboardShortcut(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:00:00', $utc));

        $facility = $this->createKioskEnabledFacility('Kita Sonnenschein', null);
        $secondFacility = $this->createKioskEnabledFacility('Kita Regenbogen', null);

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c210');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Lukas Leitung', '2027-01-11');

        $leitung = $this->createUser(
            email: 'leitung.code@example.test',
            displayName: 'Lukas Leitung',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'eva.code@example.test',
            displayName: 'Eva Eintritt',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $admin = $this->createUser(
            email: 'admin.code@example.test',
            displayName: 'Admin Code',
            plainPassword: 'Password12345!',
            role: UserRole::Admin,
        );

        // 1. /login links cleanly to /kiosk
        $loginCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $loginCrawler->filter('a[href="/kiosk"]'));
        self::assertStringContainsString('Zum Stempeluhr-Kiosk', $loginCrawler->filter('a[href="/kiosk"]')->text());

        // 2. Settings clarification label + set memorable kioskCode ("Kita-Sonne" -> normalized "kita-sonne")
        $this->loginUserWithMfa($admin);
        $settingsUrl = sprintf('/facilities/%s/settings', $facility->getIdString());
        $settingsCrawler = $this->client->request('GET', $settingsUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Live-Stempeluhr fuer diese Einrichtung aktivieren (aktiviert auch die Kiosk- / Karten-Login-Seite)',
            $settingsCrawler->text(),
        );

        $settingsForm = $settingsCrawler->selectButton('Einstellungen speichern')->form([
            'kiosk_code' => 'Kita-Sonne',
            'time_tracking_enabled' => '1',
        ]);
        $this->client->submit($settingsForm);
        self::assertResponseRedirects($settingsUrl);
        $updatedSettingsCrawler = $this->client->followRedirect();
        self::assertStringContainsString('kita-sonne', $updatedSettingsCrawler->text());

        // 3. Duplicate kioskCode on another facility is rejected with a clear German validation error
        $secondSettingsUrl = sprintf('/facilities/%s/settings', $secondFacility->getIdString());
        $secondCrawler = $this->client->request('GET', $secondSettingsUrl);
        $this->client->submit($secondCrawler->selectButton('Einstellungen speichern')->form([
            'kiosk_code' => 'kita-sonne',
            'time_tracking_enabled' => '1',
        ]));
        self::assertResponseRedirects($secondSettingsUrl);
        $secondErrorCrawler = $this->client->followRedirect();
        self::assertStringContainsString('wird bereits von einer anderen Einrichtung verwendet', $secondErrorCrawler->text());

        // 4. Dashboard shortcut button when Kiosk is active + authenticated /kiosk auto-redirect
        $this->loginUserWithMfa($leitung);
        $dashboardCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $expectedKioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        self::assertCount(1, $dashboardCrawler->filter(sprintf('#main-content a[href="%s"]', $expectedKioskUrl)));
        self::assertCount(1, $dashboardCrawler->filter(sprintf('nav.app-sidebar-nav a[data-nav-item="kiosk_open"][href="%s"]', $expectedKioskUrl)));
        self::assertStringContainsString('Stempeluhr-Kiosk oeffnen', $dashboardCrawler->text());

        // Authenticated user belonging to active kiosk facility hitting GET /kiosk -> auto-redirect!
        $this->client->request('GET', '/kiosk');
        self::assertResponseRedirects($expectedKioskUrl);

        // 5. Anonymous browser on /kiosk: zero tenant leakage + code lookup
        $this->client->getCookieJar()->clear();
        $entryCrawler = $this->client->request('GET', '/kiosk');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Kita Sonnenschein', $entryCrawler->text());
        self::assertStringNotContainsString('Kita Regenbogen', $entryCrawler->text());

        // Unknown code -> generic notice, zero enumeration
        $this->client->submit($entryCrawler->selectButton('Kiosk oeffnen')->form([
            'kiosk_code' => 'unbekannt-999',
        ]));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-kiosk-entry-error]', 'Kein aktiver Stempeluhr-Kiosk fuer diesen Code gefunden');

        // Valid code -> 302 redirect to /kiosk/{facilityId}
        $entryCrawler = $this->client->request('GET', '/kiosk');
        $this->client->submit($entryCrawler->selectButton('Kiosk oeffnen')->form([
            'kiosk_code' => 'KITA-SONNE',
        ]));
        self::assertResponseRedirects($expectedKioskUrl);

        // 6. Browser enrolled via kiosk_device_id cookie -> GET /kiosk auto-redirects to /kiosk/{facilityId}
        $kioskLoginCrawler = $this->client->followRedirect();
        $this->client->submit($kioskLoginCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '9876',
            'pin_confirm' => '9876',
        ]));

        // Log out so user is anonymous, keep kiosk_device_id cookie
        $afterSetupCrawler = $this->client->followRedirect();
        $this->client->submit($afterSetupCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($expectedKioskUrl);

        // Now anonymous browser WITH enrolled device cookie hits GET /kiosk -> auto-redirects to /kiosk/{facilityId}!
        $this->client->request('GET', '/kiosk');
        self::assertResponseRedirects($expectedKioskUrl);
    }

    public function testKioskOriginPasswordLoginLogoutRedirectsBackToKioskWhileNormalLoginRedirectsToLogin(): void
    {
        $this->client->disableReboot();

        $facility = $this->createKioskEnabledFacility('Kita Logout Origin', 'kita-logout');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c220');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Nora Normal', '2027-01-11');

        $employee = $this->createUser(
            email: 'nora.logout@example.test',
            displayName: 'Nora Normal',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $dashboardUrl = sprintf('/facilities/%s/dashboard', $facility->getIdString());

        // 1. Login via /kiosk/{facilityId}/password-login and SKIP PIN setup -> go to normal dashboard
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($setupCrawler->selectButton('Nein, normal weiter (ohne PIN-Karte)')->form());
        self::assertResponseRedirects($dashboardUrl);
        $dashboardCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Hit global header /logout -> MUST redirect back to /kiosk/{facilityId} (NOT /login)!
        $this->client->submit($dashboardCrawler->filter('form[action="/logout"]')->form());
        self::assertResponseRedirects($kioskUrl);

        // 2. Normal login via /login -> global /logout MUST still redirect to /login!
        $loginCrawler = $this->client->request('GET', '/login');
        $this->client->submit($loginCrawler->selectButton('Anmelden')->form([
            '_username' => $employee->getEmail(),
            '_password' => 'Password12345!',
        ]));
        $this->client->followRedirect();
        $normalDashboard = $this->client->request('GET', $dashboardUrl);
        self::assertResponseIsSuccessful();

        $this->client->submit($normalDashboard->filter('form[action="/logout"]')->form());
        self::assertResponseRedirects('/login');
    }

    public function testInstallableKioskPwaManifestServiceWorkerIconsAndStrictCsp(): void
    {
        $this->client->disableReboot();

        $facility = $this->createKioskEnabledFacility('Kita PWA Test', 'kita-pwa');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c230');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Paul Pwa', '2027-01-11');

        $employee = $this->createUser(
            email: 'paul.pwa@example.test',
            displayName: 'Paul Pwa',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $manifestUrl = sprintf('/kiosk/%s/manifest.webmanifest', $facility->getIdString());
        $swUrl = sprintf('/kiosk/%s/sw.js', $facility->getIdString());

        // 1. Normal App (/login) exposes dedicated App favicons & touch icons on disk under /brand-icons/
        $loginCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $loginCrawler->filter('link[href^="/icons/"]'));
        self::assertCount(1, $loginCrawler->filter('link[rel="icon"][href="/favicon.ico"]'));
        foreach ([
            '/brand-icons/app-favicon-16x16.png',
            '/brand-icons/app-favicon-32x32.png',
            '/brand-icons/app-favicon-48x48.png',
            '/brand-icons/app-favicon-96x96.png',
            '/brand-icons/app-android-chrome-192x192.png',
            '/brand-icons/app-android-chrome-512x512.png',
        ] as $appIconHref) {
            self::assertCount(1, $loginCrawler->filter(sprintf('link[rel="icon"][href="%s"]', $appIconHref)));
        }
        foreach ([
            '/brand-icons/app-apple-touch-icon.png',
            '/brand-icons/app-apple-touch-icon-167x167.png',
            '/brand-icons/app-apple-touch-icon-152x152.png',
            '/brand-icons/app-apple-touch-icon-120x120.png',
        ] as $appTouchHref) {
            self::assertCount(1, $loginCrawler->filter(sprintf('link[rel="apple-touch-icon"][href="%s"]', $appTouchHref)));
        }

        $projectDir = static::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($projectDir);
        self::assertDirectoryDoesNotExist($projectDir.'/public/icons');

        $icoFile = $projectDir.'/public/favicon.ico';
        self::assertFileExists($icoFile);
        $icoBytes = file_get_contents($icoFile);
        self::assertIsString($icoBytes);
        self::assertGreaterThan(0, strlen($icoBytes));
        self::assertStringStartsWith("\x00\x00\x01\x00", $icoBytes);

        foreach ([
            '/brand-icons/app-favicon-16x16.png',
            '/brand-icons/app-favicon-32x32.png',
            '/brand-icons/app-favicon-48x48.png',
            '/brand-icons/app-favicon-96x96.png',
            '/brand-icons/app-apple-touch-icon.png',
            '/brand-icons/app-apple-touch-icon-120x120.png',
            '/brand-icons/app-apple-touch-icon-152x152.png',
            '/brand-icons/app-apple-touch-icon-167x167.png',
            '/brand-icons/app-android-chrome-192x192.png',
            '/brand-icons/app-android-chrome-512x512.png',
            '/brand-icons/kiosk-favicon-16x16.png',
            '/brand-icons/kiosk-favicon-32x32.png',
            '/brand-icons/kiosk-favicon-48x48.png',
            '/brand-icons/kiosk-favicon-96x96.png',
            '/brand-icons/kiosk-apple-touch-icon.png',
            '/brand-icons/kiosk-apple-touch-icon-120x120.png',
            '/brand-icons/kiosk-apple-touch-icon-152x152.png',
            '/brand-icons/kiosk-apple-touch-icon-167x167.png',
            '/brand-icons/kiosk-android-chrome-192x192.png',
            '/brand-icons/kiosk-android-chrome-512x512.png',
        ] as $pngPath) {
            $pngFile = $projectDir.'/public'.$pngPath;
            self::assertFileExists($pngFile);
            $pngBytes = file_get_contents($pngFile);
            self::assertIsString($pngBytes);
            self::assertGreaterThan(0, strlen($pngBytes));
            self::assertStringStartsWith("\x89PNG", $pngBytes);
        }

        // 2. Kiosk login page exposes dedicated Kiosk icons, PWA meta tags, install button, and strict CSP
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $kioskCrawler->filter('link[href^="/icons/"]'));
        self::assertCount(0, $kioskCrawler->filter('link[href$="kiosk-favicon.ico"]'));
        foreach ([
            '/brand-icons/kiosk-favicon-32x32.png',
            '/brand-icons/kiosk-favicon-16x16.png',
            '/brand-icons/kiosk-favicon-48x48.png',
            '/brand-icons/kiosk-favicon-96x96.png',
        ] as $kioskIconHref) {
            self::assertCount(1, $kioskCrawler->filter(sprintf('link[rel="icon"][href="%s"]', $kioskIconHref)));
        }
        foreach ([
            '/brand-icons/kiosk-apple-touch-icon.png',
            '/brand-icons/kiosk-apple-touch-icon-167x167.png',
            '/brand-icons/kiosk-apple-touch-icon-152x152.png',
            '/brand-icons/kiosk-apple-touch-icon-120x120.png',
        ] as $kioskTouchHref) {
            self::assertCount(1, $kioskCrawler->filter(sprintf('link[rel="apple-touch-icon"][href="%s"]', $kioskTouchHref)));
        }
        self::assertCount(1, $kioskCrawler->filter(sprintf('link[rel="manifest"][href="%s"]', $manifestUrl)));
        self::assertCount(1, $kioskCrawler->filter('[data-kiosk-install-btn]'));

        $csp = (string) $this->client->getResponse()->headers->get('Content-Security-Policy', '');
        self::assertStringContainsString("manifest-src 'self'", $csp);
        self::assertStringContainsString("worker-src 'self'", $csp);
        self::assertStringContainsString("script-src 'self'", $csp);

        // 3. Dynamic manifest returns valid JSON + existing PNG icons on disk
        $this->client->request('GET', $manifestUrl);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        self::assertStringContainsString('application/manifest+json', (string) $this->client->getResponse()->headers->get('Content-Type'));

        /** @var array{id: string, name: string, short_name: string, start_url: string, scope: string, display: string, icons: list<array{src: string, sizes: string, type: string, purpose: string}>} $manifest */
        $manifest = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($kioskUrl, $manifest['start_url']);
        self::assertSame($kioskUrl, $manifest['scope']);
        self::assertSame('standalone', $manifest['display']);
        self::assertSame('Stempeluhr - Kita PWA Test', $manifest['name']);
        self::assertSame([
            [
                'src' => '/brand-icons/kiosk-android-chrome-192x192.png',
                'sizes' => '192x192',
                'type' => 'image/png',
                'purpose' => 'any',
            ],
            [
                'src' => '/brand-icons/kiosk-android-chrome-512x512.png',
                'sizes' => '512x512',
                'type' => 'image/png',
                'purpose' => 'any maskable',
            ],
        ], $manifest['icons']);

        foreach ($manifest['icons'] as $icon) {
            $iconFile = $projectDir.'/public'.$icon['src'];
            self::assertFileExists($iconFile);
            $bytes = file_get_contents($iconFile);
            self::assertIsString($bytes);
            self::assertGreaterThan(0, strlen($bytes));
            self::assertStringStartsWith("\x89PNG", $bytes);
        }

        // 4. Privacy-safe Service Worker headers, stateless (zero Set-Cookie) & zero Cache Storage usage
        $this->client->request('GET', $swUrl);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        self::assertStringContainsString('application/javascript', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Service-Worker-Allowed'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $swBody = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('caches.open', $swBody);
        self::assertStringContainsString('Keine Serververbindung', $swBody);

        // 4. Both PWA endpoints remain accessible during strict Kiosk PIN punch-only session
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '1357',
            'pin_confirm' => '1357',
        ]));
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());

        $pinCrawler = $this->client->followRedirect();
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '1357',
        ]));
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));

        $this->client->request('GET', $manifestUrl);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', $swUrl);
        self::assertResponseIsSuccessful();
    }

    public function testExpiredCsrfTokensRecoverGracefullyOnKioskAndPublicAuthForms(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:00:00', $utc));

        $facility = $this->createKioskEnabledFacility('Kita CSRF Recovery', 'kita-csrf');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c240');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Klara Kiosk', '2027-01-11');

        $employee = $this->createUser(
            email: 'klara.csrf@example.test',
            displayName: 'Klara Kiosk',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());
        $kioskNotice = 'Die Kiosk-Sitzung ist abgelaufen und wurde automatisch aktualisiert. Bitte melden Sie sich erneut an.';

        // 1. POST /kiosk with invalid/expired CSRF token redirects 303 back to /kiosk with notice & fresh token
        $this->client->request('POST', '/kiosk', [
            '_token' => 'expired-entry-token',
            'kiosk_code' => 'kita-csrf',
        ]);
        self::assertResponseRedirects('/kiosk', 303);

        $refreshedEntryCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-warning', $kioskNotice);

        // Fresh CSRF token on /kiosk works immediately
        $this->client->submit($refreshedEntryCrawler->selectButton('Kiosk oeffnen')->form([
            'kiosk_code' => 'kita-csrf',
        ]));
        self::assertResponseRedirects($kioskUrl);

        // 2. Kiosk login page exposes proactive idle auto-refresh attribute (1200s = 20 min)
        $kioskCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('1200', $kioskCrawler->filter('[data-kiosk-page]')->attr('data-kiosk-auto-refresh-seconds'));

        // 3. POST /kiosk/{facilityId}/password-login with expired CSRF does NOT throw 400 and does NOT authenticate
        $this->client->request('POST', sprintf('/kiosk/%s/password-login', $facility->getIdString()), [
            '_token' => 'expired-password-token',
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]);
        self::assertResponseRedirects($kioskUrl, 303);
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        $refreshedKioskCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-warning', $kioskNotice);

        // Submitting the freshly rendered password-login form succeeds and allows PIN setup
        $this->client->submit($refreshedKioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Invalid CSRF on POST /kiosk/{facilityId}/pin-setup redirects 303 cleanly to /kiosk/{facilityId}
        $this->client->request('POST', sprintf('/kiosk/%s/pin-setup', $facility->getIdString()), [
            '_token' => 'expired-pin-setup-token',
            'decision' => 'enable',
            'pin' => '4321',
            'pin_confirm' => '4321',
        ]);
        self::assertResponseRedirects($kioskUrl, 303);

        // Re-open pin-setup and activate PIN legitimately
        $setupCrawler = $this->client->request('GET', sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '4321',
            'pin_confirm' => '4321',
        ]));

        // Simulate expired PHP session while retaining the kiosk_device_id cookie
        $kioskCookie = $this->client->getCookieJar()->get(KioskDeviceCookieManager::COOKIE_NAME, '/kiosk');
        self::assertNotNull($kioskCookie);
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($kioskCookie);

        // 4. POST /kiosk/{facilityId}/pin-login with expired CSRF does NOT throw 400 and does NOT authenticate
        $this->client->request('POST', sprintf('/kiosk/%s/pin-login', $facility->getIdString()), [
            '_token' => 'expired-pin-token',
            'user_id' => $employee->getIdString(),
            'pin' => '4321',
        ]);
        self::assertResponseRedirects($kioskUrl, 303);
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        $refreshedPinCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-warning', $kioskNotice);
        self::assertCount(1, $refreshedPinCrawler->filter('[data-kiosk-card]'));

        // 5. POST /kiosk/{facilityId}/forget-card with expired CSRF redirects 303 and keeps the enrolled card intact
        $this->client->request('POST', sprintf('/kiosk/%s/forget-card', $facility->getIdString()), [
            '_token' => 'expired-forget-token',
            'user_id' => $employee->getIdString(),
        ]);
        self::assertResponseRedirects($kioskUrl, 303);

        $afterForgetAttemptCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-warning', $kioskNotice);
        self::assertCount(1, $afterForgetAttemptCrawler->filter('[data-kiosk-card]'));

        // Freshly rendered PIN form authenticates cleanly to /kiosk/{facilityId}/punch
        $this->client->submit($afterForgetAttemptCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '4321',
        ]));
        self::assertResponseRedirects($punchUrl);

        // 6. Public password-reset forms also recover gracefully via 303 redirect on expired CSRF
        $this->client->getCookieJar()->clear();
        $resetNotice = 'Die Sitzung ist abgelaufen und wurde automatisch aktualisiert. Bitte senden Sie das Formular erneut ab.';

        $this->client->request('POST', '/forgot-password', [
            '_token' => 'expired-forgot-token',
            'email' => $employee->getEmail(),
        ]);
        self::assertResponseRedirects('/forgot-password', 303);
        $forgotCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-warning', $resetNotice);
        self::assertNotSame('', (string) $forgotCrawler->filter('input[name="_token"]')->attr('value'));

        $this->client->request('POST', '/reset-password/sample-expired-csrf-token', [
            '_token' => 'expired-reset-token',
            'new_password' => 'NewPassword12345!',
            'confirm_password' => 'NewPassword12345!',
        ]);
        self::assertResponseRedirects('/reset-password/sample-expired-csrf-token', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-warning', $resetNotice);
    }

    public function testKioskLogoutAlwaysRedirectsToKioskAcrossPinPasswordMfaExpiredCsrfAndIdleScenarios(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $baseNow = new \DateTimeImmutable('2027-01-12 08:00:00', $utc);
        $clock->setNow($baseNow);

        $facility = $this->createKioskEnabledFacility('Kita Logout Garantie', 'kita-logout-garantie');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c250');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Tanja Treu', '2027-01-12');

        $employee = $this->createUser(
            email: 'tanja.logout@example.test',
            displayName: 'Tanja Treu',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $leitungWithMfa = $this->createUser(
            email: 'leitung.mfa.kiosk@example.test',
            displayName: 'Leitung MFA',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $totpSecret = $this->enrollTotpForUser($leitungWithMfa);

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());
        $kioskLogoutUrl = sprintf('/kiosk/%s/logout', $facility->getIdString());
        $dashboardUrl = sprintf('/facilities/%s/dashboard', $facility->getIdString());

        // 1. Password login via /kiosk/{facilityId} skipping PIN setup -> header /logout -> /kiosk/{facilityId}
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('Nein, normal weiter (ohne PIN-Karte)')->form());
        self::assertResponseRedirects($dashboardUrl);
        $dashboardCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($dashboardCrawler->filter('form[action="/logout"]')->form());
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        // 2. Password login via /kiosk/{facilityId} WITH PIN setup -> immediate punch-only mode (403 on dashboard) -> kiosk logout -> password login (already enrolled) -> dashboard -> header /logout -> /kiosk/{facilityId}
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '2468',
            'pin_confirm' => '2468',
        ]));
        $punchAfterSetup = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $dashboardUrl);
        self::assertResponseStatusCodeSame(403);
        $this->client->submit($punchAfterSetup->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        // Password login with already-enrolled device -> dashboard -> header /logout -> /kiosk/{facilityId}
        $enrolledKioskCrawler = $this->client->followRedirect();
        $this->client->submit($enrolledKioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $dashboardCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($dashboardCrawler->filter('form[action="/logout"]')->form());
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        // 3. PIN login -> rendered /kiosk/{facilityId}/logout form -> /kiosk/{facilityId} + logged out
        $pinCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '2468',
        ]));
        self::assertResponseRedirects($punchUrl);
        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($punchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        // Unauthenticated hit to /kiosk/{facilityId}/punch or /kiosk/{facilityId}/logout -> /kiosk/{facilityId} (NEVER /login)
        $this->client->request('GET', $punchUrl);
        self::assertResponseRedirects($kioskUrl, 303);

        $this->client->request('POST', $kioskLogoutUrl, ['_token' => 'stale-or-anonymous-token']);
        self::assertResponseRedirects($kioskUrl, 303);

        // 4. PIN login -> direct POST /logout -> /kiosk/{facilityId} + logged out
        $pinCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '2468',
        ]));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        /** @var RequestStack $requestStack */
        $requestStack = static::getContainer()->get('request_stack');
        $activeRequest = $this->client->getRequest();
        $requestStack->push($activeRequest);
        try {
            /** @var CsrfTokenManagerInterface $csrfTokenManager */
            $csrfTokenManager = static::getContainer()->get(CsrfTokenManagerInterface::class);
            $logoutCsrf = $csrfTokenManager->getToken('logout')->getValue();
            $activeRequest->getSession()->save();
        } finally {
            $requestStack->pop();
        }

        $this->client->request('POST', '/logout', ['_csrf_token' => $logoutCsrf]);
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        // 5. PIN login -> /kiosk/{facilityId}/logout with expired CSRF -> /kiosk/{facilityId} (303, never 400 or /login)
        $pinCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '2468',
        ]));
        $this->client->followRedirect();

        $this->client->request('POST', $kioskLogoutUrl, ['_token' => 'expired-logout-csrf']);
        self::assertResponseRedirects($kioskUrl, 303);
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        // 6. PIN login -> >60s idle timeout -> POST /kiosk/{facilityId}/logout -> /kiosk/{facilityId} (never /login)
        /** @var MutableIdleTimeoutClock $idleClock */
        $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $idleClock->freeze($baseNow);
        $pinCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '2468',
        ]));
        $punchCrawler = $this->client->followRedirect();
        $idleClock->advanceSeconds(65);

        $this->client->submit($punchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->getSecurityTokenStorage()->getToken());
        $idleClock->reset();

        // 7. Password login via /kiosk/{facilityId} WITH MFA (TOTP) -> dashboard -> header /logout -> /kiosk/{facilityId}
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $leitungWithMfa->getEmail(),
            'password' => 'Password12345!',
        ]));
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');
        $mfaCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $totpCode = $totpService->computeCode($totpSecret);
        $this->client->submit($mfaCrawler->selectButton('Code bestaetigen')->form([
            'code' => $totpCode,
        ]));
        self::assertResponseRedirects($dashboardUrl);
        $mfaDashboardCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($mfaDashboardCrawler->filter('form[action="/logout"]')->form());
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->getSecurityTokenStorage()->getToken());

        // 7b. Kiosk-origin password login expiring via regular SessionIdleTimeoutSubscriber -> /kiosk/{facilityId}?reason=timeout
        $idleClock->freeze($baseNow);
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        self::assertResponseRedirects($dashboardUrl);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $idleClock->advanceSeconds(901);
        $this->client->request('GET', $dashboardUrl);
        self::assertSame($kioskUrl.'?reason=timeout', $this->client->getResponse()->headers->get('Location'));
        $idleClock->reset();

        // 8. Normal /login -> header /logout -> MUST redirect to /login (never stale kiosk origin)
        $loginCrawler = $this->client->request('GET', '/login');
        $this->client->submit($loginCrawler->selectButton('Anmelden')->form([
            '_username' => $employee->getEmail(),
            '_password' => 'Password12345!',
        ]));
        $this->client->followRedirect();
        $normalDashboard = $this->client->request('GET', $dashboardUrl);
        self::assertResponseIsSuccessful();

        $this->client->submit($normalDashboard->filter('form[action="/logout"]')->form());
        self::assertResponseRedirects('/login');
        self::assertNull($this->getSecurityTokenStorage()->getToken());
    }

    public function testKioskLogoutRedirectsAcrossKernelRebootsWithoutDisableReboot(): void
    {
        $facility = $this->createKioskEnabledFacility('Kita Kernel Reboot', 'kita-reboot');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c255');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Rolf Reboot', '2027-01-12');

        $employee = $this->createUser(
            email: 'rolf.reboot@example.test',
            displayName: 'Rolf Reboot',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());

        // 1. Password login + PIN enrollment -> punch-only kiosk logout -> password login (already enrolled) -> header /logout across fresh kernel reboots -> /kiosk/{facilityId}
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '5678',
            'pin_confirm' => '5678',
        ]));
        $punchAfterSetup = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->submit($punchAfterSetup->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($kioskUrl);

        $enrolledKioskCrawler = $this->client->followRedirect();
        $this->client->submit($enrolledKioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $dashboardCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($dashboardCrawler->filter('form[action="/logout"]')->form());
        self::assertResponseRedirects($kioskUrl);
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));

        // 2. PIN login -> /kiosk/{facilityId}/punch -> rendered logout form across fresh kernel reboots -> /kiosk/{facilityId}
        $pinCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '5678',
        ]));
        self::assertResponseRedirects($punchUrl);
        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($punchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($kioskUrl);
        self::assertSame($kioskUrl, $this->client->getResponse()->headers->get('Location'));
    }

    public function testKioskPinLoginAndFullPunchLifecycleSurviveConcurrentSwAndFaviconRequestsAcrossKernelReboots(): void
    {
        // Intentionally NO disableReboot() to match real multi-process HTTP requests with session migration!
        $facility = $this->createKioskEnabledFacility('Kita Punch Reboot Regression', 'kita-punch-reboot');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c260');
        $todayIso = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
        $this->seedPlannedShiftWorkspace($facility, $staffId, 'Sven Stempel', $todayIso);

        $employee = $this->createUser(
            email: 'sven.stempel@example.test',
            displayName: 'Sven Stempel',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());
        $swUrl = sprintf('/kiosk/%s/sw.js', $facility->getIdString());
        $manifestUrl = sprintf('/kiosk/%s/manifest.webmanifest', $facility->getIdString());

        // 1. Enroll PIN via kiosk password login & log back out to /kiosk/{facilityId}
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '7531',
            'pin_confirm' => '7531',
        ]));
        $punchAfterSetup = $this->client->followRedirect();
        $this->client->submit($punchAfterSetup->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($kioskUrl);

        // 2. Load /kiosk/{facilityId} and capture the pre-login session cookie
        $pinCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $preLoginSessionCookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($preLoginSessionCookie);

        // 3. First PIN login succeeds on the VERY FIRST attempt -> redirects to /kiosk/{facilityId}/punch
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '7531',
        ]));
        self::assertResponseRedirects($punchUrl);

        $postLoginSessionCookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($postLoginSessionCookie);
        self::assertNotSame($preLoginSessionCookie->getValue(), $postLoginSessionCookie->getValue());

        // 4. Simulate the exact live-browser race condition: concurrent sw.js & manifest.webmanifest
        // requests carrying the stale pre-migration session cookie MUST be stateless and NEVER send Set-Cookie: deleted!
        $this->client->getCookieJar()->set(new BrowserKitCookie('MOCKSESSID', $preLoginSessionCookie->getValue()));
        $this->client->request('GET', $swUrl);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->client->getResponse()->headers->getCookies());

        $this->client->request('GET', $manifestUrl);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->client->getResponse()->headers->getCookies());

        // Restore the migrated browser cookie (intact because sw.js did NOT clear it) and load /punch
        $this->client->getCookieJar()->set($postLoginSessionCookie);
        $punchCrawler = $this->client->request('GET', $punchUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $punchCrawler->filter('link[href^="/icons/"]'));
        self::assertCount(1, $punchCrawler->filter('link[rel="icon"][href="/brand-icons/kiosk-favicon-32x32.png"]'));
        self::assertCount(1, $punchCrawler->filter('link[rel="apple-touch-icon"][href="/brand-icons/kiosk-apple-touch-icon.png"]'));

        // Also simulate concurrent /favicon.ico hit right after /punch (must not destroy the session!)
        $this->client->request('GET', '/favicon.ico');
        self::assertSame($postLoginSessionCookie->getValue(), $this->client->getCookieJar()->get('MOCKSESSID')?->getValue());

        // 5. POST check_in MUST persist in time_records and stay on /kiosk/{facilityId}/punch showing "Eingecheckt"
        $checkInButton = $punchCrawler->selectButton('Einchecken');
        if ($checkInButton->attr('type') === 'button') {
            $checkInForm = $punchCrawler->selectButton('Einchecken bestaetigen')->form();
        } else {
            $checkInForm = $checkInButton->form();
        }
        $this->client->submit($checkInForm);
        self::assertResponseRedirects($punchUrl);
        $afterCheckInCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Anwesend (arbeitet)', $afterCheckInCrawler->filter('[data-punch-status-badge]')->text());

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $records = $em->getRepository(TimeRecordEntity::class)->findBy([
            'facilityId' => $facility->getIdString(),
            'staffId' => $staffId->toString(),
        ]);
        self::assertCount(1, $records);

        // 6. Pause start -> Pause end -> Check-out all persist cleanly across kernel reboots
        $this->client->submit($afterCheckInCrawler->selectButton('Pause starten')->form());
        self::assertResponseRedirects($punchUrl);
        $onBreakCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('In Pause', $onBreakCrawler->filter('[data-punch-status-badge]')->text());

        $this->client->submit($onBreakCrawler->selectButton('Pause beenden')->form());
        self::assertResponseRedirects($punchUrl);
        $backWorkingCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Anwesend (arbeitet)', $backWorkingCrawler->filter('[data-punch-status-badge]')->text());

        $checkOutButton = $backWorkingCrawler->selectButton('Auschecken');
        if ($checkOutButton->attr('type') === 'button') {
            $checkOutForm = $backWorkingCrawler->filter('[data-checkout-choice-form]')->form();
        } else {
            $checkOutForm = $checkOutButton->form();
        }
        $this->client->submit($checkOutForm);
        self::assertResponseRedirects($punchUrl);
        $checkedOutCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ausgestempelt', $checkedOutCrawler->filter('[data-punch-status-badge]')->text());

        // 7. "Fertig / Abmelden" logs out cleanly and returns to /kiosk/{facilityId}
        $this->client->submit($checkedOutCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($kioskUrl);
    }

    public function testKioskPagesLinkToNormalLoginAndStandardLoginRecoversGracefullyFromExpiredCsrf(): void
    {
        $this->client->disableReboot();

        $facility = $this->createKioskEnabledFacility('Kita Login Link & CSRF', 'kita-login-link');
        $employee = $this->createUser(
            email: 'lena.login.csrf@example.test',
            displayName: 'Lena Login',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        // 1. Both /kiosk and /kiosk/{facilityId} render the accessible link "Zur normalen Anmeldung" -> /login
        $entryCrawler = $this->client->request('GET', '/kiosk');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $entryCrawler->filter('a[href="/login"]'));
        self::assertStringContainsString('Zur normalen Anmeldung', $entryCrawler->filter('a[href="/login"]')->text());

        $kioskCrawler = $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $kioskCrawler->filter('a[href="/login"]'));
        self::assertStringContainsString('Zur normalen Anmeldung', $kioskCrawler->filter('a[href="/login"]')->text());

        // 2. /login renders data-auth-auto-refresh-seconds="1200"
        $loginCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSame('1200', $loginCrawler->filter('[data-auth-auto-refresh-seconds]')->attr('data-auth-auto-refresh-seconds'));

        // 3. Repeated POST /login with invalid/expired _csrf_token recovers gracefully without brute-force throttling
        $expectedNotice = 'Die Anmeldeseite war laenger geoeffnet und wurde automatisch aktualisiert. Bitte melden Sie sich erneut an.';
        $refreshedLoginCrawler = $loginCrawler;

        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            $this->client->request('POST', '/login', [
                '_csrf_token' => 'expired-login-csrf-token-'.$attempt,
                '_username' => $employee->getEmail(),
                '_password' => 'Password12345!',
            ]);
            self::assertResponseRedirects('/login');
            self::assertNull($this->getSecurityTokenStorage()->getToken());

            $refreshedLoginCrawler = $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('[data-login-csrf-refreshed]', $expectedNotice);
            self::assertStringNotContainsString('Invalid CSRF token', $refreshedLoginCrawler->text());
            self::assertStringNotContainsString('Ungueltige Anmeldedaten', $refreshedLoginCrawler->text());
            self::assertStringNotContainsString('Zu viele fehlgeschlagene Anmeldeversuche', $refreshedLoginCrawler->text());
        }

        // 4. Immediately logging in with the freshly rendered CSRF token succeeds cleanly
        $this->client->submit($refreshedLoginCrawler->selectButton('Anmelden')->form([
            '_username' => $employee->getEmail(),
            '_password' => 'Password12345!',
        ]));
        self::assertResponseRedirects('/');
    }

    private function createKioskEnabledFacility(string $name, ?string $kioskCode): FacilityEntity
    {
        $facility = $this->createFacility(
            name: $name,
            type: FacilityType::Kita,
            planningYear: 2027,
        );

        /** @var UpdateFacilitySettingsHandler $updateHandler */
        $updateHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);

        return $updateHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            punchDeviationPromptThresholdMinutes: 5,
            breakGracePeriodMinutes: 10,
            kioskCode: $kioskCode,
            updateKioskCode: $kioskCode !== null,
        ));
    }

    private function seedPlannedShiftWorkspace(
        FacilityEntity $facility,
        StaffId $staffId,
        string $displayName,
        string $dateIso,
    ): void {
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $date = new \DateTimeImmutable($dateIso, new \DateTimeZone('UTC'));
        $isoWeek = IsoWeek::fromDate($date);
        $dayOfWeek = (int) $date->format('N');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: $displayName,
                    personnelNumber: 'PN-201',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 30.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                $dayOfWeek => new DayEntryRecord(
                                    dayOfWeek: $dayOfWeek,
                                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                                ),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC'))),
            ],
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save($snapshot);
    }

    private function getSecurityTokenStorage(): TokenStorageInterface
    {
        $tokenStorage = static::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);

        return $tokenStorage;
    }
}
