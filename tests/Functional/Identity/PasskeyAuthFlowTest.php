<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\SoftwareWebAuthnAuthenticator;
use Symfony\Component\HttpFoundation\Response;

final class PasskeyAuthFlowTest extends DatabaseWebTestCase
{
    public function testCsrfIsEnforcedOnAllPasskeyEndpoints(): void
    {
        $this->client->request('POST', '/login/passkey/options');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->client->request('POST', '/login/passkey/verify', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $superAdmin = $this->createUser(
            email: 'csrf-super@example.test',
            displayName: 'CSRF Super',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $this->loginUserWithMfa($superAdmin);

        $this->client->request('POST', '/account/security/passkeys/options');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->client->request('POST', '/account/security/passkeys/verify', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testSuperAdminPasskeyRegistrationPasswordlessLoginReplayAndInactiveRejection(): void
    {
        $this->createFacility('Kita Passkey');
        $superAdmin = $this->createUser(
            email: 'passkey-super@example.test',
            displayName: 'Passkey Superadmin',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );

        $authenticator = new SoftwareWebAuthnAuthenticator();

        // 1. SuperAdmin without MFA logs in -> forced to /account/security
        $this->submitLoginForm($superAdmin->getEmail(), 'SuperPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/security');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $manageCsrfToken = (string) $crawler->filter('[data-passkey-register-btn]')->attr('data-csrf-token');
        self::assertNotSame('', $manageCsrfToken);

        // 2. Request WebAuthn registration options
        $this->client->request('POST', '/account/security/passkeys/options', [], [], [
            'HTTP_X_CSRF_TOKEN' => $manageCsrfToken,
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $regOptions */
        $regOptions = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($regOptions['challenge']);
        self::assertSame('localhost', $regOptions['rp']['id']);

        $attestation = $authenticator->createAttestationCredential(
            challengeBase64Url: $regOptions['challenge'],
            rpId: 'localhost',
            origin: 'http://localhost',
            signCount: 1,
            userPresent: true,
            userVerified: true,
        );

        // 3. Complete Passkey registration -> unlocks mandatory MFA immediately
        $this->client->request(
            'POST',
            '/account/security/passkeys/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $manageCsrfToken,
            ],
            json_encode([
                'label' => 'Windows Hello Test',
                'credential' => $attestation,
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        // App access is now unlocked for SuperAdmin!
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kita Passkey');

        // 4. Self-lockout guard: deleting the sole Passkey when TOTP is disabled must return 403
        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        $passkeys = $passkeyRepo->findByUserId($superAdmin->getId());
        self::assertCount(1, $passkeys);
        $passkeyId = $passkeys[0]->getId();

        $crawler = $this->client->request('GET', '/account/security');
        $deleteAction = sprintf('/account/security/passkeys/%s/delete', $passkeyId);
        $deleteToken = (string) $crawler->filter(sprintf(
            'button[data-row-dialog-target="delete-passkey-dialog"][data-row-action="%s"]',
            $deleteAction,
        ))->attr('data-row-csrf');
        self::assertNotSame('', $deleteToken);
        $this->client->request('POST', $deleteAction, [
            '_token' => $deleteToken,
            'current_password' => 'SuperPassword123!',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 5. Log out and perform passwordless Passkey login -> authenticates directly with MFA satisfied!
        $crawler = $this->client->request('GET', '/facilities');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $loginCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $loginCsrfToken = (string) $loginCrawler->filter('[data-passkey-login-btn]')->attr('data-csrf-token');
        self::assertNotSame('', $loginCsrfToken);

        $this->client->request('POST', '/login/passkey/options', [], [], [
            'HTTP_X_CSRF_TOKEN' => $loginCsrfToken,
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $loginOptions */
        $loginOptions = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($loginOptions['challenge']);

        $assertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $loginOptions['challenge'],
            rpId: 'localhost',
            origin: 'http://localhost',
            userHandle: $superAdmin->getIdString(),
            signCount: 2,
            userPresent: true,
            userVerified: true,
        );

        $this->client->request(
            'POST',
            '/login/passkey/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $loginCsrfToken,
            ],
            json_encode(['credential' => $assertion], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // Directly authenticated AND MFA-verified -> /facilities works with zero extra /mfa/verify step!
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kita Passkey');

        // 6. Challenge single-use: replaying the exact same assertion payload fails
        $crawler = $this->client->request('GET', '/facilities');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $loginCrawler = $this->client->request('GET', '/login');
        $loginCsrfToken2 = (string) $loginCrawler->filter('[data-passkey-login-btn]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            '/login/passkey/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $loginCsrfToken2,
            ],
            json_encode(['credential' => $assertion], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        // 7. Second-factor Passkey MFA verification after password login
        $this->submitLoginForm($superAdmin->getEmail(), 'SuperPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        $mfaCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $mfaCsrfToken = (string) $mfaCrawler->filter('[data-passkey-mfa-btn]')->attr('data-csrf-token');

        $this->client->request('POST', '/mfa/passkey/options', [], [], [
            'HTTP_X_CSRF_TOKEN' => $mfaCsrfToken,
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $mfaOptions */
        $mfaOptions = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($mfaOptions['challenge']);

        $mfaAssertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $mfaOptions['challenge'],
            rpId: 'localhost',
            origin: 'http://localhost',
            userHandle: $superAdmin->getIdString(),
            signCount: 3,
            userPresent: true,
            userVerified: true,
        );

        $this->client->request(
            'POST',
            '/mfa/passkey/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $mfaCsrfToken,
            ],
            json_encode(['credential' => $mfaAssertion], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();

        // 8. Inactive user is rejected on Passkey login
        $crawler = $this->client->request('GET', '/facilities');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedSuper = $userRepo->findById($superAdmin->getId());
        self::assertNotNull($managedSuper);
        $managedSuper->deactivate();
        $userRepo->save($managedSuper);

        $loginCrawler = $this->client->request('GET', '/login');
        $loginCsrfToken3 = (string) $loginCrawler->filter('[data-passkey-login-btn]')->attr('data-csrf-token');

        $this->client->request('POST', '/login/passkey/options', [], [], [
            'HTTP_X_CSRF_TOKEN' => $loginCsrfToken3,
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $inactiveOptions */
        $inactiveOptions = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($inactiveOptions['challenge']);

        $inactiveAssertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $inactiveOptions['challenge'],
            rpId: 'localhost',
            origin: 'http://localhost',
            userHandle: $superAdmin->getIdString(),
            signCount: 4,
            userPresent: true,
            userVerified: true,
        );

        $this->client->request(
            'POST',
            '/login/passkey/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $loginCsrfToken3,
            ],
            json_encode(['credential' => $inactiveAssertion], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // User was NOT authenticated
        $this->client->request('GET', '/facilities');
        self::assertResponseRedirects('/login');
    }
}
