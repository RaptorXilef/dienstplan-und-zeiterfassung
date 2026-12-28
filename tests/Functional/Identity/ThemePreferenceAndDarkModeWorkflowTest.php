<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\ThemePreference;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;
use Symfony\Component\HttpFoundation\Response;

final class ThemePreferenceAndDarkModeWorkflowTest extends DatabaseWebTestCase
{
    public function testUnauthenticatedLoginDefaultsToSystemAndHonorsValidatedCookieOnly(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSame('system', $crawler->filter('html')->attr('data-theme'));
        self::assertSame(0, $crawler->filter('script:not([src])')->count());

        // Cookie-only theme switcher is rendered on /login without server save URL
        $switcher = $crawler->filter('[data-theme-switcher]');
        self::assertCount(1, $switcher);
        self::assertNull($switcher->attr('data-theme-save-url'));
        self::assertSame('true', $crawler->filter('[data-theme-option="system"]')->attr('aria-pressed'));

        // Valid dp_theme=dark cookie renders data-theme="dark" server-side (Zero-FOUC)
        $this->client->getCookieJar()->set(new BrowserKitCookie(ThemePreference::COOKIE_NAME, 'dark'));
        $darkCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSame('dark', $darkCrawler->filter('html')->attr('data-theme'));
        self::assertSame('true', $darkCrawler->filter('[data-theme-option="dark"]')->attr('aria-pressed'));
        self::assertSame(0, $darkCrawler->filter('script:not([src])')->count());

        // Valid dp_theme=light cookie renders data-theme="light"
        $this->client->getCookieJar()->set(new BrowserKitCookie(ThemePreference::COOKIE_NAME, 'light'));
        $lightCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSame('light', $lightCrawler->filter('html')->attr('data-theme'));

        // Tampered cookie value safely falls back to system
        $this->client->getCookieJar()->set(new BrowserKitCookie(ThemePreference::COOKIE_NAME, '"><script>alert(1)</script>'));
        $tamperedCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSame('system', $tamperedCrawler->filter('html')->attr('data-theme'));
        self::assertSame(0, $tamperedCrawler->filter('script:not([src])')->count());
    }

    public function testAuthenticatedThemePersistenceViaJsonAndSecuritySettingsFormWithCsrfValidation(): void
    {
        $facility = $this->createFacility('Kita Theme Persistence');
        $user = $this->createUser(
            email: 'theme-user@example.test',
            displayName: 'Theme User',
            plainPassword: 'ThemePassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $this->submitLoginForm($user->getEmail(), 'ThemePassword123!');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $dashboardCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Default is system with 0 inline scripts and topbar switcher wired to save endpoint
        self::assertSame('system', $dashboardCrawler->filter('html')->attr('data-theme'));
        self::assertSame(0, $dashboardCrawler->filter('script:not([src])')->count());

        $topbarSwitcher = $dashboardCrawler->filter('#profile-menu-popover [data-theme-switcher]');
        self::assertCount(1, $topbarSwitcher);
        $saveUrl = (string) $topbarSwitcher->attr('data-theme-save-url');
        $csrfToken = (string) $topbarSwitcher->attr('data-theme-csrf-token');
        self::assertSame('/account/security/theme', $saveUrl);
        self::assertNotSame('', $csrfToken);

        // 1. Missing/invalid CSRF token rejected cleanly (403 JSON & 400 form)
        $this->client->request(
            'POST',
            $saveUrl,
            ['_token' => 'invalid-token', 'theme' => 'dark'],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', $saveUrl, ['_token' => 'invalid-token', 'theme' => 'dark']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        // 2. Invalid theme value rejected cleanly (400 JSON & 400 form)
        $this->client->request(
            'POST',
            $saveUrl,
            ['_token' => $csrfToken, 'theme' => 'neon-disco'],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->client->request('POST', $saveUrl, ['_token' => $csrfToken, 'theme' => 'invalid-value']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        // Verify DB still holds default system
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloaded = $userRepo->findById($user->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ThemePreference::System, $reloaded->getThemePreference());

        // 3. Valid JSON POST -> dark persists in DB and sets dp_theme cookie (SameSite=lax, non-HttpOnly)
        $this->client->request(
            'POST',
            $saveUrl,
            ['_token' => $csrfToken, 'theme' => 'dark'],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );
        self::assertResponseIsSuccessful();

        $jsonPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($jsonPayload);
        self::assertSame('dark', $jsonPayload['theme'] ?? null);
        self::assertSame('Dunkel', $jsonPayload['label'] ?? null);

        $responseCookies = $this->client->getResponse()->headers->getCookies();
        $themeCookie = null;
        foreach ($responseCookies as $cookie) {
            if ($cookie->getName() === ThemePreference::COOKIE_NAME) {
                $themeCookie = $cookie;
                break;
            }
        }
        self::assertNotNull($themeCookie);
        self::assertSame('dark', $themeCookie->getValue());
        self::assertSame('/', $themeCookie->getPath());
        self::assertSame('lax', strtolower((string) $themeCookie->getSameSite()));
        self::assertFalse($themeCookie->isHttpOnly());

        // Clear dp_theme cookie -> server still renders data-theme="dark" strictly from DB profile!
        $this->client->getCookieJar()->expire(ThemePreference::COOKIE_NAME);
        $securityCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSame('dark', $securityCrawler->filter('html')->attr('data-theme'));
        self::assertSame(0, $securityCrawler->filter('script:not([src])')->count());

        // 4. Verify harmonized .setting-row + (i) tip + options on /account/security
        self::assertCount(1, $securityCrawler->filter('#info-tip-security-theme-tip'));
        self::assertSelectorTextContains('#security-theme-title', 'Erscheinungsbild / Design-Modus');
        self::assertStringContainsString('Auswirkung:', $securityCrawler->filter('#security-tab-profile')->text());
        $selectOptionsText = $securityCrawler->filter('#security-theme-preference')->text();
        self::assertStringContainsString('System (geraeteabhaengig)', $selectOptionsText);
        self::assertStringContainsString('Hell', $selectOptionsText);
        self::assertStringContainsString('Dunkel', $selectOptionsText);

        // 5. Submit form on /account/security to switch to light
        $this->client->submit($securityCrawler->selectButton('Erscheinungsbild speichern')->form([
            'theme' => 'light',
        ]));
        self::assertResponseRedirects('/account/security');
        $afterLightCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('light', $afterLightCrawler->filter('html')->attr('data-theme'));
        self::assertSelectorTextContains('.flash-success', 'Hell');

        // 6. Switch back to system via JSON POST
        $this->client->request(
            'POST',
            $saveUrl,
            ['_token' => $csrfToken, 'theme' => 'system'],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );
        self::assertResponseIsSuccessful();

        $afterSystemCrawler = $this->client->request('GET', '/account/security');
        self::assertSame('system', $afterSystemCrawler->filter('html')->attr('data-theme'));
    }

    public function testKioskLoginAndPunchHonorValidatedCookieAndPreserveHardFirewall(): void
    {
        $facility = $this->createKioskEnabledFacility('Kita Kiosk Theme');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000017e010');

        $employee = $this->createUser(
            email: 'kiosk-theme@example.test',
            displayName: 'Kiosk Theme User',
            plainPassword: 'KioskPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        // Set user's personal DB preference to dark to verify Kiosk punch remains device-local (cookie/system)
        $employee->setThemePreference(ThemePreference::Dark);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($employee);

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());

        // Enroll PIN via Kiosk password login
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('system', $kioskCrawler->filter('html')->attr('data-theme'));
        self::assertCount(1, $kioskCrawler->filter('[data-theme-switcher]'));
        self::assertNull($kioskCrawler->filter('[data-theme-switcher]')->attr('data-theme-save-url'));

        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'KioskPassword123!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '5678',
            'pin_confirm' => '5678',
        ]));
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());

        // Log in with Kiosk PIN -> punch-only session
        $pinCrawler = $this->client->followRedirect();
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '5678',
        ]));
        self::assertResponseRedirects($punchUrl);

        // Without dp_theme cookie, Kiosk-PIN punch stays device-local (system, NOT user's dark DB pref)
        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('system', $punchCrawler->filter('html')->attr('data-theme'));
        self::assertSame(0, $punchCrawler->filter('script:not([src])')->count());

        // Kiosk Hard Firewall: 0 external <a href> links inside main punch view (only skip-link/footer legal links if any; check inside .kiosk-punch-shell)
        self::assertSame(0, $punchCrawler->filter('.kiosk-punch-shell a[href]')->count());
        self::assertCount(1, $punchCrawler->filter('.kiosk-punch-shell [data-theme-switcher]'));
        self::assertNull($punchCrawler->filter('.kiosk-punch-shell [data-theme-switcher]')->attr('data-theme-save-url'));

        // Valid dp_theme=dark cookie applies to Kiosk punch page
        $this->client->getCookieJar()->set(new BrowserKitCookie(ThemePreference::COOKIE_NAME, 'dark'));
        $darkPunchCrawler = $this->client->request('GET', $punchUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('dark', $darkPunchCrawler->filter('html')->attr('data-theme'));

        // Tampered cookie safely falls back to system
        $this->client->getCookieJar()->set(new BrowserKitCookie(ThemePreference::COOKIE_NAME, 'invalid-kiosk'));
        $fallbackPunchCrawler = $this->client->request('GET', $punchUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('system', $fallbackPunchCrawler->filter('html')->attr('data-theme'));

        // Kiosk Hard Firewall blocks POST /account/security/theme during Kiosk-PIN session
        $this->client->request('POST', '/account/security/theme', ['theme' => 'dark']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function createKioskEnabledFacility(string $name): FacilityEntity
    {
        $facility = $this->createFacility(
            name: $name,
            type: FacilityType::Kita,
            planningYear: 2027,
        );

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);

        return $settingsHandler->handle(new UpdateFacilitySettingsCommand(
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
            kioskCode: 'kita-theme-kiosk',
            updateKioskCode: true,
        ));
    }
}
