<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use App\Tests\Support\MutableClock;
use App\Tests\Support\MutableIdleTimeoutClock;

final class SecurityHardeningTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testAnonymousLoginResponseIncludesStrictSecurityAndCspHeaders(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        $headers = $this->client->getResponse()->headers;

        $csp = (string) $headers->get('Content-Security-Policy', '');
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringContainsString("style-src 'self'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
        self::assertStringNotContainsString('5173', $csp);

        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $headers->get('Referrer-Policy'));

        $permissionsPolicy = (string) $headers->get('Permissions-Policy', '');
        self::assertStringContainsString('camera=()', $permissionsPolicy);
        self::assertStringContainsString('microphone=()', $permissionsPolicy);
        self::assertStringContainsString('geolocation=()', $permissionsPolicy);
        self::assertStringContainsString('payment=()', $permissionsPolicy);
        self::assertStringNotContainsString('publickey-credentials', $permissionsPolicy);

        self::assertNull($headers->get('Strict-Transport-Security'));
    }

    public function testAuthenticatedResponseSetsNoStorePrivateCacheWhileZipDownloadRemainsIntact(): void
    {
        $facility = $this->createFacility('Kita Cache Test', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-cache@example.test',
            displayName: 'Leitung Cache',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            delegatedPermissions: [Permission::FacilityExportData],
        );

        $this->loginUserWithMfa($leitung);

        // Authenticated dashboard must carry Cache-Control: no-store, private + Pragma: no-cache
        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $dashboardHeaders = $this->client->getResponse()->headers;
        $cacheControl = strtolower((string) $dashboardHeaders->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertSame('no-cache', $dashboardHeaders->get('Pragma'));

        // Verify encrypted AES-256 ZIP export download carries strict no-store, private + nosniff + attachment headers
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/export', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[data-facility-export-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/export/download', $facility->getIdString()), [
            '_token' => $token,
            'export_mode' => FacilityExportMode::FullFacility->value,
            'year_scope' => 'all',
            'one_time_password' => 'CacheHeaderTestPass2026!',
            'one_time_password_confirm' => 'CacheHeaderTestPass2026!',
        ]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');

        $downloadHeaders = $this->client->getResponse()->headers;
        $disposition = strtolower((string) $downloadHeaders->get('Content-Disposition', ''));
        self::assertStringContainsString('attachment', $disposition);
        $downloadCacheControl = strtolower((string) $downloadHeaders->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $downloadCacheControl);
        self::assertStringContainsString('private', $downloadCacheControl);
        self::assertNotSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame('nosniff', $downloadHeaders->get('X-Content-Type-Options'));
    }

    public function testIdleSessionTimeoutInvalidatesExpiredHtmlAndJsonSessionsAndRefreshesOnActivity(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableIdleTimeoutClock $idleClock */
        $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $idleClock->freeze(new \DateTimeImmutable('2026-06-15 08:00:00', $utc));

        $facility = $this->createFacility('Kita Timeout Test', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-timeout@example.test',
            displayName: 'Leitung Timeout',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $dashboardPath = sprintf('/facilities/%s/dashboard', $facility->getIdString());

        try {
            // Real form login initializes idle_expires_at at 08:00:00 + 900s (08:15:00)
            $this->submitLoginForm($leitung->getEmail(), 'Password12345!');
            self::assertResponseRedirects();

            $this->client->request('GET', $dashboardPath);
            self::assertResponseIsSuccessful();

            // Advance 10 minutes (600s < 900s): session stays active and slides deadline to 08:25:00
            $idleClock->freeze(new \DateTimeImmutable('2026-06-15 08:10:00', $utc));
            $this->client->request('GET', $dashboardPath);
            self::assertResponseIsSuccessful();

            // Advance another 14 minutes (08:24:00 -> 24 min since login, 14 min since last activity): still active!
            $idleClock->freeze(new \DateTimeImmutable('2026-06-15 08:24:00', $utc));
            $this->client->request('GET', $dashboardPath);
            self::assertResponseIsSuccessful();

            // Advance 15m01s past 08:24:00 (901s >= 900s): HTML request redirects to /login?reason=timeout with warning notice
            $idleClock->freeze(new \DateTimeImmutable('2026-06-15 08:39:01', $utc));
            $this->client->request('GET', $dashboardPath);
            self::assertResponseRedirects('/login?reason=timeout');

            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains(
                '.flash-warning',
                'Ihre Sitzung ist aus Sicherheitsgruenden nach laengerer Inaktivitaet abgelaufen. Bitte melden Sie sich erneut an.',
            );

            // Session is genuinely invalidated: subsequent protected request still redirects to /login
            $this->client->request('GET', $dashboardPath);
            self::assertResponseRedirects('/login');

            // Re-login and verify JSON/XHR request after idle timeout receives 401 JSON
            $idleClock->freeze(new \DateTimeImmutable('2026-06-15 09:00:00', $utc));
            $this->submitLoginForm($leitung->getEmail(), 'Password12345!');
            self::assertResponseRedirects();

            $this->client->request('GET', $dashboardPath);
            self::assertResponseIsSuccessful();

            $idleClock->freeze(new \DateTimeImmutable('2026-06-15 09:15:01', $utc));
            $this->client->request(
                'GET',
                $dashboardPath,
                server: ['HTTP_ACCEPT' => 'application/json'],
            );
            self::assertResponseStatusCodeSame(401);

            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($payload['authenticated'] ?? null);
            self::assertTrue($payload['expired'] ?? null);
            self::assertSame('/login?reason=timeout', $payload['redirectUrl'] ?? null);
            self::assertSame(
                'Ihre Sitzung ist aus Sicherheitsgruenden nach laengerer Inaktivitaet abgelaufen. Bitte melden Sie sich erneut an.',
                $payload['error'] ?? null,
            );
            self::assertSame('/login?reason=timeout', $payload['redirect'] ?? null);
        } finally {
            $idleClock->reset();
        }
    }

    public function testStaticTemplateAuditFindsZeroInlineScriptsEventHandlersInlineStylesOrRawFilters(): void
    {
        $projectDir = static::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($projectDir);
        $templatesDir = $projectDir.'/templates';

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($templatesDir, \FilesystemIterator::SKIP_DOTS),
        );

        $scannedFiles = 0;
        $violations = [];

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }

            ++$scannedFiles;
            $relativePath = ltrim(str_replace(['\\', $projectDir], ['/', ''], $file->getPathname()), '/');
            $content = file_get_contents($file->getPathname());
            self::assertIsString($content);

            if (preg_match('/<script\b/i', $content) === 1) {
                $violations[] = sprintf('%s contains an inline <script> tag', $relativePath);
            }

            if (preg_match('/\bon(?:click|change|input|submit|focus|blur|keydown|keyup|keypress|load|error|mouseover|mousedown)\s*=/i', $content) === 1) {
                $violations[] = sprintf('%s contains an inline event handler attribute', $relativePath);
            }

            if (preg_match('/\bstyle\s*=/i', $content) === 1) {
                $violations[] = sprintf('%s contains an inline style="..." attribute', $relativePath);
            }

            if (preg_match('/\|\s*raw\b/i', $content) === 1) {
                $violations[] = sprintf('%s uses the |raw Twig filter', $relativePath);
            }
        }

        self::assertGreaterThan(0, $scannedFiles, 'Expected at least one Twig template to be scanned.');
        self::assertSame([], $violations, "CSP template audit violations:\n".implode("\n", $violations));
    }
}
