<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\TotpAlgorithm;
use App\Identity\Domain\Security\TotpConfig;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\CapturingMailSender;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class AccountSelfServiceTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();

        /** @var CacheItemPoolInterface $cache */
        $cache = static::getContainer()->get('cache.app');
        $cache->clear();
    }

    protected function tearDown(): void
    {
        CapturingMailSender::resetAndDisable();
        parent::tearDown();
    }

    public function testUserCanChangeOwnPasswordWithStrictValidationAndAuditLog(): void
    {
        $facility = $this->createFacility('Kita SelfService');
        $user = $this->createUser(
            email: 'self-pw@example.test',
            displayName: 'Self Password User',
            plainPassword: 'OldPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $this->submitLoginForm($user->getEmail(), 'OldPassword123!');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // 1. Wrong current password rejected
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Passwort aendern')->form([
            'current_password' => 'WrongPassword123!',
            'new_password' => 'BrandNewSecurePass123!',
            'confirm_new_password' => 'BrandNewSecurePass123!',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'aktuelle Passwort ist nicht korrekt');

        // 2. Too-short new password (< 12 chars) rejected
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Passwort aendern')->form([
            'current_password' => 'OldPassword123!',
            'new_password' => 'Short123!',
            'confirm_new_password' => 'Short123!',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'mindestens 12 Zeichen');

        // 3. Confirmation mismatch rejected
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Passwort aendern')->form([
            'current_password' => 'OldPassword123!',
            'new_password' => 'BrandNewSecurePass123!',
            'confirm_new_password' => 'DifferentSecurePass123!',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'stimmt nicht mit dem neuen Passwort ueberein');

        // 4. Same-as-current password rejected
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Passwort aendern')->form([
            'current_password' => 'OldPassword123!',
            'new_password' => 'OldPassword123!',
            'confirm_new_password' => 'OldPassword123!',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'vom aktuellen Passwort unterscheiden');

        // 5. Valid password change succeeds, user stays logged in, audit log written
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Passwort aendern')->form([
            'current_password' => 'OldPassword123!',
            'new_password' => 'BrandNewSecurePass123!',
            'confirm_new_password' => 'BrandNewSecurePass123!',
        ]));
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', 'erfolgreich geaendert');

        // User stays logged in on protected pages
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::PasswordChanged->value);
        self::assertCount(1, $entries);
        self::assertSame($user->getIdString(), $entries[0]->getTargetId());

        // Log out -> old password fails, new password succeeds
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $this->submitLoginForm($user->getEmail(), 'OldPassword123!');
        self::assertResponseRedirects('/login');

        $this->submitLoginForm($user->getEmail(), 'BrandNewSecurePass123!');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testUserCanChangeOwnEmailWithValidationUniquenessAndCleanSessionRefresh(): void
    {
        $facility = $this->createFacility('Kita EmailChange');
        $user = $this->createUser(
            email: 'old-mail@example.test',
            displayName: 'Self Email User',
            plainPassword: 'EmailPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );
        $this->createUser(
            email: 'taken@example.org',
            displayName: 'Other User',
            plainPassword: 'OtherPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $this->submitLoginForm($user->getEmail(), 'EmailPassword123!');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $this->client->followRedirect();

        // 1. Wrong current password rejected
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'WrongPass123!',
            'new_email' => 'new-mail@example.org',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'aktuelle Passwort ist nicht korrekt');

        // 2. Duplicate email rejected
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'EmailPassword123!',
            'new_email' => 'TAKEN@example.org',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'bereits von einem anderen Benutzerkonto verwendet');

        // 3. Invalid email rejected
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'EmailPassword123!',
            'new_email' => 'not-a-valid-email',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'gueltige E-Mail-Adresse');

        // 4. Without active mail configuration -> fail closed cleanly without storing pending_email
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'EmailPassword123!',
            'new_email' => 'new-mail@example.org',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'kein aktiver E-Mail-Ausgang konfiguriert');
        self::assertCount(0, CapturingMailSender::captured());

        // 5. Seed active facility mail configuration -> request Double-Opt-In email change
        /** @var MailConfigurationRepositoryInterface $mailRepo */
        $mailRepo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        $mailRepo->save(new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->getIdString(),
            isActive: true,
            globalFallbackAllowed: false,
            driver: MailDriverType::Smtp,
            fromEmail: 'kita@example.org',
            fromName: 'Kita EmailChange',
            replyToEmail: null,
            settings: new MailTransportSettings(smtpHost: 'smtp.example.org', smtpPort: 587),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: 'secret-pass')),
            triggers: MailTriggerSettings::allDisabled(),
            updatedByDisplayName: 'Admin',
            now: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ));

        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'EmailPassword123!',
            'new_email' => '  New-Mail@Example.Org  ',
        ]));
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', 'new-mail@example.org');
        self::assertSelectorTextContains('[data-pending-email-banner]', 'new-mail@example.org');

        // Old email stays active until confirmation!
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        $captured = CapturingMailSender::captured()[0];
        self::assertSame('new-mail@example.org', $captured['message']->toEmail);
        self::assertMatchesRegularExpression('#/account/email-confirm/([0-9a-f]{64})#', $captured['message']->textBody);
        self::assertSame(1, preg_match('#/account/email-confirm/([0-9a-f]{64})#', $captured['message']->textBody, $matches));
        $confirmToken = $matches[1];

        // GET preview page MUST NOT mutate state
        $confirmCrawler = $this->client->request('GET', '/account/email-confirm/'.$confirmToken);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'new-mail@example.org');

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        self::assertSame('old-mail@example.test', $userRepo->findById($user->getId())?->getEmail());

        // POST confirmation commits the new email and refreshes current session cleanly
        $this->client->submit($confirmCrawler->selectButton('E-Mail-Adresse jetzt bestaetigen')->form());
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', 'new-mail@example.org');
        self::assertSelectorTextContains('body', 'new-mail@example.org');

        // Still authenticated cleanly on another route
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::EmailChanged->value);
        self::assertCount(1, $entries);
        self::assertSame('old-mail@example.test', $entries[0]->getMetadata()['old_email'] ?? null);
        self::assertSame('new-mail@example.org', $entries[0]->getMetadata()['new_email'] ?? null);
        self::assertTrue($entries[0]->getMetadata()['double_opt_in'] ?? false);

        // Log out -> old email fails, new email succeeds
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $this->submitLoginForm('old-mail@example.test', 'EmailPassword123!');
        self::assertResponseRedirects('/login');

        $this->submitLoginForm('new-mail@example.org', 'EmailPassword123!');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testSuperAdminConfiguresTotpPolicyEnrollsSha256EightDigitTotpAndLogsIn(): void
    {
        $this->createFacility('Kita TotpPolicy');
        $superAdmin = $this->createUser(
            email: 'super-policy@example.test',
            displayName: 'Superadmin Policy',
            plainPassword: 'SuperPolicyPassword1!',
            role: UserRole::SuperAdmin,
        );
        $admin = $this->createUser(
            email: 'admin-policy@example.test',
            displayName: 'Admin Policy',
            plainPassword: 'AdminPolicyPassword1!',
            role: UserRole::Admin,
        );

        // 1. ROLE_ADMIN gets 403 on /admin/security-settings (GET and POST)
        $this->loginUserWithMfa($admin);
        $this->client->request('GET', '/admin/security-settings');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', '/admin/security-settings', [
            'default_totp_algorithm' => 'sha256',
            'default_totp_digits' => '8',
            'default_totp_period' => '30',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Log out Admin before SuperAdmin login
        $adminCrawler = $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        $this->client->submit($adminCrawler->selectButton('Abmelden')->form());

        // 2. ROLE_SUPER_ADMIN logs in without MFA, enrolls SHA-256 / 8-digit TOTP directly via setup override
        $this->submitLoginForm($superAdmin->getEmail(), 'SuperPolicyPassword1!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/security');

        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $startForm = $crawler->selectButton('Authenticator-App einrichten')->form([
            'totp_algorithm' => TotpAlgorithm::Sha256->value,
            'totp_digits' => '8',
        ]);
        $this->client->submit($startForm);
        self::assertResponseRedirects('/account/security');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $setupParamsText = $crawler->filter('[data-totp-setup-params]')->text();
        self::assertStringContainsString('Standard: TOTP (RFC 6238)', $setupParamsText);
        self::assertStringContainsString('Algorithmus: SHA-256', $setupParamsText);
        self::assertStringContainsString('Codelänge: 8 Stellen', $setupParamsText);
        self::assertStringContainsString('Intervall: 30 Sekunden', $setupParamsText);

        $manualSecret = trim($crawler->filter('.mfa-secret-code')->text());

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $sha256EightDigitConfig = new TotpConfig(TotpAlgorithm::Sha256, 8, 30);
        $validEightDigitCode = $totpService->computeCode($manualSecret, config: $sha256EightDigitConfig);
        self::assertSame(8, strlen($validEightDigitCode));

        $this->client->submit($crawler->selectButton('Aktivieren & Codes erzeugen')->form([
            'code' => $validEightDigitCode,
        ]));
        self::assertResponseRedirects('/account/security');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $activeParamsText = $crawler->filter('[data-totp-active-params]')->text();
        self::assertStringContainsString('Standard: TOTP (RFC 6238)', $activeParamsText);
        self::assertStringContainsString('Algorithmus: SHA-256', $activeParamsText);
        self::assertStringContainsString('Codelänge: 8 Stellen', $activeParamsText);
        self::assertStringContainsString('Intervall: 30 Sekunden', $activeParamsText);

        // 3. SuperAdmin updates global policy under /admin/security-settings to SHA-512 / 8 Stellen / 30s and disables user override
        $crawler = $this->client->request('GET', '/admin/security-settings');
        self::assertResponseIsSuccessful();
        $settingsForm = $crawler->selectButton('Sicherheitsrichtlinie speichern')->form([
            'default_totp_algorithm' => TotpAlgorithm::Sha512->value,
            'default_totp_digits' => '8',
            'default_totp_period' => '30',
        ]);
        $overrideField = $settingsForm['allow_user_totp_override'];
        self::assertInstanceOf(ChoiceFormField::class, $overrideField);
        $overrideField->untick();
        $this->client->submit($settingsForm);
        self::assertResponseRedirects('/admin/security-settings');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', 'Globale Sicherheitsrichtlinie');
        self::assertSelectorTextContains('body', 'SHA-512');
        self::assertSelectorTextContains('body', 'Durch Systemrichtlinie festgelegt');

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $policyEntries = $auditRepo->findLatest(10, SecurityAuditAction::SystemSecuritySettingsUpdated->value);
        self::assertCount(1, $policyEntries);

        // 4. Existing SuperAdmin (enrolled as SHA-256 / 8 digits) logs out and logs back in successfully even after global default changed to SHA-512
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $this->submitLoginForm($superAdmin->getEmail(), 'SuperPolicyPassword1!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        // Advance lastTotpTimeSlice so current 30s window is accepted cleanly
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedSuper = $userRepo->findById($superAdmin->getId());
        self::assertNotNull($reloadedSuper);
        self::assertSame(TotpAlgorithm::Sha256, $reloadedSuper->getTotpAlgorithm());
        self::assertSame(8, $reloadedSuper->getTotpDigits());
        $reloadedSuper->recordTotpTimeSlice($totpService->currentTimeSlice(config: $sha256EightDigitConfig) - 1);
        $userRepo->save($reloadedSuper);

        $crawler = $this->client->request('GET', '/mfa/verify');
        self::assertResponseIsSuccessful();
        self::assertSame('12345678', $crawler->filter('#mfa-totp-code')->attr('placeholder'));
        self::assertSame('12', $crawler->filter('#mfa-totp-code')->attr('maxlength'));

        $this->client->submit($crawler->selectButton('Code bestaetigen')->form([
            'code' => $totpService->computeCode($manualSecret, config: $sha256EightDigitConfig),
        ]));
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/carriers');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }
}
