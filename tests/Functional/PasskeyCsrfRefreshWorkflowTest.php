<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Http\PasskeyLoginController;

final class PasskeyCsrfRefreshWorkflowTest extends DatabaseWebTestCase
{
    public function testStalePasskeyCsrfTokenReturnsStructured400AndRecoversViaCsrfRefreshEndpoint(): void
    {
        $facility = $this->createFacility(
            name: 'Kita Passkey CSRF',
            type: FacilityType::Kita,
            planningYear: 2027,
            storageMode: FacilityStorageMode::Database,
        );

        $user = $this->createUser(
            email: 'passkey.refresh@example.test',
            displayName: 'Paula Passkey',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        // 1. /login exposes data-csrf-refresh-url and data-login-csrf-input
        $loginCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        $passkeyButton = $loginCrawler->filter('[data-passkey-login-btn]');
        self::assertCount(1, $passkeyButton);
        self::assertSame('/login/csrf-refresh', $passkeyButton->attr('data-csrf-refresh-url'));
        self::assertCount(1, $loginCrawler->filter('[data-login-csrf-input]'));

        $stalePasskeyToken = (string) $passkeyButton->attr('data-csrf-token');
        self::assertNotSame('', $stalePasskeyToken);

        // Simulate session expiration or logout in another tab (cookies cleared / new session)
        $this->client->getCookieJar()->clear();

        // 2. POST /login/passkey/options with stale CSRF returns HTTP 400 JSON with code="csrf_expired"
        $this->client->request(
            'POST',
            '/login/passkey/options',
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $stalePasskeyToken,
                'CONTENT_TYPE' => 'application/json',
            ],
        );
        self::assertResponseStatusCodeSame(400);

        /** @var array{error?: string, code?: string} $optionsError */
        $optionsError = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(PasskeyLoginController::CSRF_EXPIRED_ERROR_CODE, $optionsError['code'] ?? null);
        self::assertNotEmpty($optionsError['error'] ?? '');

        // 3. POST /login/passkey/verify with stale CSRF also returns HTTP 400 JSON with code="csrf_expired"
        $this->client->request(
            'POST',
            '/login/passkey/verify',
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $stalePasskeyToken,
                'CONTENT_TYPE' => 'application/json',
            ],
            content: '{}',
        );
        self::assertResponseStatusCodeSame(400);

        /** @var array{error?: string, code?: string} $verifyError */
        $verifyError = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(PasskeyLoginController::CSRF_EXPIRED_ERROR_CODE, $verifyError['code'] ?? null);

        // 4. GET /login/csrf-refresh returns fresh tokens with Cache-Control: no-store, private
        $this->client->request(
            'GET',
            '/login/csrf-refresh',
            server: [
                'HTTP_ACCEPT' => 'application/json',
            ],
        );
        self::assertResponseIsSuccessful();
        $cacheControl = strtolower((string) $this->client->getResponse()->headers->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);

        /** @var array{loginToken?: string, passkeyToken?: string} $refreshed */
        $refreshed = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertNotEmpty($refreshed['loginToken'] ?? '');
        self::assertNotEmpty($refreshed['passkeyToken'] ?? '');

        // 5. Retrying POST /login/passkey/options with the refreshed passkeyToken succeeds (200 OK)
        $this->client->request(
            'POST',
            '/login/passkey/options',
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => (string) $refreshed['passkeyToken'],
                'CONTENT_TYPE' => 'application/json',
            ],
        );
        self::assertResponseIsSuccessful();

        /** @var array{challenge?: string} $options */
        $options = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertNotEmpty($options['challenge'] ?? '');

        // 6. The refreshed loginToken also works for password login on POST /login
        $this->client->request('POST', '/login', [
            '_csrf_token' => (string) $refreshed['loginToken'],
            '_username' => $user->getEmail(),
            '_password' => 'Password12345!',
        ]);
        self::assertResponseRedirects('/');
    }
}
