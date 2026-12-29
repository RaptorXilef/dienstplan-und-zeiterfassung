<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyCommand;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyHandler;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Security\MailSecretRotationParticipant;
use App\SharedKernel\Domain\ClockInterface;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

final class MailConfigurationWorkflowTest extends DatabaseWebTestCase
{
    public function testStrictRbacAcrossGlobalCarrierAndFacilityMailSettings(): void
    {
        $carrierA = $this->createCarrier('Traeger Alpha');
        $carrierB = $this->createCarrier('Traeger Beta');
        $facilityA = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, $carrierA->getId());
        $facilityB = $this->createFacility('Kita Beta', FacilityType::Kita, 2026, $carrierB->getId());

        $superAdmin = $this->createUser('superadmin-mail@example.test', 'Superadmin Mail', 'Password12345!', UserRole::SuperAdmin);
        $admin = $this->createUser('admin-mail@example.test', 'Admin Mail', 'Password12345!', UserRole::Admin);
        $carrierAUser = $this->createUser('carrier-a@example.test', 'Carrier A', 'Password12345!', UserRole::Carrier, carrierId: $carrierA->getId());
        $carrierAWriteUser = $this->createUser(
            'carrier-a-write@example.test',
            'Carrier A Write',
            'Password12345!',
            UserRole::Carrier,
            carrierId: $carrierA->getId(),
            delegatedPermissions: [Permission::FacilityManageSettings],
        );
        $leitungA = $this->createUser('leitung-a@example.test', 'Leitung A', 'Password12345!', UserRole::Leitung, facilityId: $facilityA->getId());
        $leitungAMailDelegated = $this->createUser(
            'leitung-a-mail@example.test',
            'Leitung A Mail',
            'Password12345!',
            UserRole::Leitung,
            facilityId: $facilityA->getId(),
            delegatedPermissions: [Permission::FacilityManageMailSettings],
        );
        $planerA = $this->createUser('planer-a@example.test', 'Planer A', 'Password12345!', UserRole::Planer, facilityId: $facilityA->getId());
        $mitarbeiterA = $this->createUser('ma-a@example.test', 'Mitarbeiter A', 'Password12345!', UserRole::Mitarbeiter, facilityId: $facilityA->getId());

        $globalPath = '/admin/mail-settings';
        $carrierAPath = sprintf('/carriers/%s/mail-settings', $carrierA->getIdString());
        $carrierBPath = sprintf('/carriers/%s/mail-settings', $carrierB->getIdString());
        $facilityAPath = sprintf('/facilities/%s/mail-settings', $facilityA->getIdString());
        $facilityBPath = sprintf('/facilities/%s/mail-settings', $facilityB->getIdString());

        // SuperAdmin can access all 3 tiers
        $this->loginUserWithMfa($superAdmin);
        $this->client->request('GET', $globalPath);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $carrierAPath);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $facilityAPath);
        self::assertResponseIsSuccessful();

        // Admin: 403 on Global, 200 on Carrier & Facility
        $this->loginUserWithMfa($admin);
        $this->client->request('GET', $globalPath);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $carrierAPath);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $facilityAPath);
        self::assertResponseIsSuccessful();

        // Default Carrier A (has FacilityManageMailSettings by default): 403 Global, 200 own Carrier, 403 other Carrier, 200 own Facility, 403 other Carrier's Facility
        $this->loginUserWithMfa($carrierAUser);
        $this->client->request('GET', $globalPath);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $carrierAPath);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $carrierBPath);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $facilityAPath);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $facilityBPath);
        self::assertResponseStatusCodeSame(403);

        // Write-authorized Carrier A (delegated FacilityManageSettings): 200 own Facility, 403 other Carrier's Facility
        $this->loginUserWithMfa($carrierAWriteUser);
        $this->client->request('GET', $facilityAPath);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $facilityBPath);
        self::assertResponseStatusCodeSame(403);

        // Default Leitung A: 403 Global, 403 Carrier, 403 own Facility (opt-in only!), 403 cross-tenant Facility
        $this->loginUserWithMfa($leitungA);
        $this->client->request('GET', $globalPath);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $carrierAPath);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $facilityAPath);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $facilityBPath);
        self::assertResponseStatusCodeSame(403);

        // Delegated Leitung A (FacilityManageMailSettings): 200 own Facility, 403 cross-tenant Facility
        $this->loginUserWithMfa($leitungAMailDelegated);
        $this->client->request('GET', $facilityAPath);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $facilityBPath);
        self::assertResponseStatusCodeSame(403);

        // Planer & Mitarbeiter: 403 everywhere
        foreach ([$planerA, $mitarbeiterA] as $restrictedUser) {
            $this->loginUserWithMfa($restrictedUser);
            $this->client->request('GET', $globalPath);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', $carrierAPath);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', $facilityAPath);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testEncryptedSecretPersistenceNonLeakageAndPreservationOnReSave(): void
    {
        $superAdmin = $this->createUser('superadmin-enc@example.test', 'Superadmin Enc', 'Password12345!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);

        $plainSmtpPassword = 'VerySecretSmtpPass!2026#XYZ';

        $crawler = $this->client->request('GET', '/admin/mail-settings');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::Smtp->value,
            'from_email' => 'system@example.org',
            'from_name' => 'Dienstplan System',
            'reply_to_email' => 'support@example.org',
            'smtp_host' => 'smtp.example.org',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_username' => 'system@example.org',
            'smtp_password' => $plainSmtpPassword,
            'trigger_notifications' => '1',
            'trigger_schedule_publish' => '1',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/mail-settings');

        // 1. Inspect raw database column directly: must be v2: encrypted and MUST NOT contain plaintext!
        $rawEncrypted = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT encrypted_secrets_json FROM mail_configurations WHERE scope_key = :key',
            ['key' => 'global'],
        );
        self::assertStringStartsWith('v2:', $rawEncrypted);
        self::assertStringNotContainsString($plainSmtpPassword, $rawEncrypted);

        // 2. Reload edit form: HTML MUST NOT contain plaintext password and must show stored badge
        $reloadCrawler = $this->client->request('GET', '/admin/mail-settings');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($plainSmtpPassword, $html);
        self::assertStringContainsString('Gespeichert (leer lassen zum Beibehalten)', $html);

        // 3. Re-save with blank password field -> existing encrypted secret MUST be preserved!
        $resaveForm = $reloadCrawler->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::Smtp->value,
            'from_email' => 'system-updated@example.org',
            'from_name' => 'Dienstplan Updated',
            'smtp_host' => 'smtp.example.org',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_username' => 'system@example.org',
            'smtp_password' => '',
            'trigger_notifications' => '1',
        ]);
        $this->client->submit($resaveForm);
        self::assertResponseRedirects('/admin/mail-settings');

        $this->entityManager->clear();
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        $entity = $repo->findGlobalFallback();
        self::assertNotNull($entity);
        self::assertSame('system-updated@example.org', $entity->getFromEmail());

        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        $decrypted = $codec->decrypt($entity->getEncryptedSecretsJson());
        self::assertSame($plainSmtpPassword, $decrypted->smtpPassword);
    }

    public function testThreeTierHierarchyResolutionAndSuperAdminFallbackDisable(): void
    {
        $carrier = $this->createCarrier('Traeger Hierarchie');
        $facility = $this->createFacility('Kita Hierarchie', FacilityType::Kita, 2026, $carrier->getId());

        $superAdmin = $this->createUser('superadmin-hier@example.test', 'Superadmin Hier', 'Password12345!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);

        // 1. Configure active Global System Mail (Brevo) -> default global_fallback_allowed is OFF (false)!
        $crawler = $this->client->request('GET', '/admin/mail-settings');
        $this->client->submit($crawler->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::BrevoApi->value,
            'from_email' => 'global@example.org',
            'from_name' => 'Global System',
            'api_key' => 'xkeysib-global-111',
            'trigger_notifications' => '1',
        ]));
        self::assertResponseRedirects('/admin/mail-settings');

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $statusDefaultOff = $mailer->resolveEffectiveStatus($facility->getId(), $carrier->getId());
        self::assertFalse($statusDefaultOff->enabled);
        self::assertFalse($statusDefaultOff->globalFallbackAllowed);
        self::assertFalse($statusDefaultOff->tenantFallbackAllowed);
        self::assertNull($statusDefaultOff->effectiveScope);

        // 1b. Enable global fallback ONLY (carrier opt-in still OFF) -> still disabled for tenant!
        $crawlerGlobalEnable = $this->client->request('GET', '/admin/mail-settings');
        $enableGlobalForm = $crawlerGlobalEnable->selectButton('Fallback-Richtlinie speichern')->form();
        $enableGlobalField = $enableGlobalForm->get('global_fallback_allowed');
        self::assertInstanceOf(ChoiceFormField::class, $enableGlobalField);
        $enableGlobalField->tick();
        $this->client->submit($enableGlobalForm);
        self::assertResponseRedirects('/admin/mail-settings');

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $statusGlobalOnTenantOff = $mailer->resolveEffectiveStatus($facility->getId(), $carrier->getId());
        self::assertFalse($statusGlobalOnTenantOff->enabled);
        self::assertTrue($statusGlobalOnTenantOff->globalFallbackAllowed);
        self::assertFalse($statusGlobalOnTenantOff->tenantFallbackAllowed);

        // 1c. Enable per-carrier system-mail fallback opt-in -> NOW resolves to GlobalFallback!
        $carrierPath = sprintf('/carriers/%s/mail-settings', $carrier->getIdString());
        $crawlerCarrierOptIn = $this->client->request('GET', $carrierPath);
        $carrierOptInForm = $crawlerCarrierOptIn->selectButton('Fallback-Freigabe speichern')->form();
        $carrierOptInField = $carrierOptInForm->get('allow_system_mail_fallback');
        self::assertInstanceOf(ChoiceFormField::class, $carrierOptInField);
        $carrierOptInField->tick();
        $this->client->submit($carrierOptInForm);
        self::assertResponseRedirects($carrierPath);

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $status1 = $mailer->resolveEffectiveStatus($facility->getId(), $carrier->getId());
        self::assertTrue($status1->enabled);
        self::assertTrue($status1->globalFallbackAllowed);
        self::assertTrue($status1->tenantFallbackAllowed);
        self::assertSame(MailScopeType::GlobalFallback, $status1->effectiveScope);
        self::assertSame(MailDriverType::BrevoApi, $status1->driver);
        self::assertTrue($mailer->isTriggerEnabledForScope($facility->getId(), $carrier->getId(), MailTriggerType::Notifications));
        self::assertFalse($mailer->isTriggerEnabledForScope($facility->getId(), $carrier->getId(), MailTriggerType::PasswordReset));

        // 2. SuperAdmin disables Global Fallback -> Facility MUST resolve to disabled even with carrier opt-in!
        $crawlerGlobal = $this->client->request('GET', '/admin/mail-settings');
        $toggleForm = $crawlerGlobal->selectButton('Fallback-Richtlinie speichern')->form();
        $toggleField = $toggleForm->get('global_fallback_allowed');
        self::assertInstanceOf(ChoiceFormField::class, $toggleField);
        $toggleField->untick();
        $this->client->submit($toggleForm);
        self::assertResponseRedirects('/admin/mail-settings');

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $status2 = $mailer->resolveEffectiveStatus($facility->getId(), $carrier->getId());
        self::assertFalse($status2->enabled);
        self::assertFalse($status2->globalFallbackAllowed);
        self::assertNull($status2->effectiveScope);

        // 3. Configure active Carrier mail (Microsoft Graph) -> Facility resolves to Carrier even while Global Fallback is disabled!
        $crawlerCarrier = $this->client->request('GET', $carrierPath);
        $this->client->submit($crawlerCarrier->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::MicrosoftGraph->value,
            'from_email' => 'carrier@example.org',
            'from_name' => 'Traeger Hierarchie',
            'oauth_tenant_id' => '11111111-2222-3333-4444-555555555555',
            'oauth_client_id' => 'carrier-app-client',
            'oauth_client_secret' => 'carrier-azure-secret-222',
            'trigger_request_decisions' => '1',
        ]));
        self::assertResponseRedirects($carrierPath);

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $status3 = $mailer->resolveEffectiveStatus($facility->getId(), $carrier->getId());
        self::assertTrue($status3->enabled);
        self::assertSame(MailScopeType::Carrier, $status3->effectiveScope);
        self::assertSame(MailDriverType::MicrosoftGraph, $status3->driver);
        self::assertTrue($mailer->isTriggerEnabledForScope($facility->getId(), $carrier->getId(), MailTriggerType::RequestDecisions));

        // 4. Configure active Facility mail (Resend) -> Facility overrides Carrier!
        $facilityPath = sprintf('/facilities/%s/mail-settings', $facility->getIdString());
        $crawlerFacility = $this->client->request('GET', $facilityPath);
        $this->client->submit($crawlerFacility->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::ResendApi->value,
            'from_email' => 'kita@example.org',
            'from_name' => 'Kita Hierarchie',
            'api_key' => 're_facility_secret_333',
            'trigger_schedule_publish' => '1',
        ]));
        self::assertResponseRedirects($facilityPath);

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $status4 = $mailer->resolveEffectiveStatus($facility->getId(), $carrier->getId());
        self::assertTrue($status4->enabled);
        self::assertSame(MailScopeType::Facility, $status4->effectiveScope);
        self::assertSame(MailDriverType::ResendApi, $status4->driver);
        self::assertTrue($mailer->isTriggerEnabledForScope($facility->getId(), $carrier->getId(), MailTriggerType::SchedulePublish));

        // 5. Reset Facility configuration -> falls back cleanly to Carrier!
        $crawlerFacilityReload = $this->client->request('GET', $facilityPath);
        $this->client->submit($crawlerFacilityReload->selectButton('Ja, jetzt zuruecksetzen')->form());
        self::assertResponseRedirects($facilityPath);

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $status5 = $mailer->resolveEffectiveStatus($facility->getId(), $carrier->getId());
        self::assertTrue($status5->enabled);
        self::assertSame(MailScopeType::Carrier, $status5->effectiveScope);
    }

    public function testKeyRotationReEncryptsStoredMailSecrets(): void
    {
        $superAdmin = $this->createUser('superadmin-rot@example.test', 'Superadmin Rot', 'Password12345!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/mail-settings');
        $this->client->submit($crawler->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::ResendApi->value,
            'from_email' => 'rot@example.org',
            'from_name' => 'Rotation Test',
            'api_key' => 're_before_rotation_secret_999',
        ]));
        self::assertResponseRedirects('/admin/mail-settings');

        // Re-encrypt the stored row with "old-key-alpha" so we can test rotation to "new-key-beta"
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        /** @var ClockInterface $clock */
        $clock = static::getContainer()->get(ClockInterface::class);
        $appSecret = static::getContainer()->getParameter('kernel.secret');
        self::assertIsString($appSecret);

        $oldCipher = new OpenSslSecretCipher($appSecret, 'old-key-alpha', null);
        $newCipher = new OpenSslSecretCipher($appSecret, 'new-key-beta', 'old-key-alpha');

        $entity = $repo->findGlobalFallback();
        self::assertNotNull($entity);

        $oldCodec = new MailCredentialsCodec($oldCipher);
        $oldCiphertext = $oldCodec->encrypt(new MailSecretCredentials(apiKey: 're_rotate_me_777'));
        self::assertNotNull($oldCiphertext);
        $entity->replaceEncryptedSecretsJson($oldCiphertext, $clock->now());
        $repo->save($entity);

        self::assertTrue($newCipher->needsReEncryption($oldCiphertext));

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        /** @var SecurityAuditLogger $auditLogger */
        $auditLogger = static::getContainer()->get(SecurityAuditLogger::class);
        $mailParticipant = new MailSecretRotationParticipant($repo, $clock);

        $rotateHandler = new RotateEncryptionKeyHandler(
            userRepository: $userRepo,
            secretCipher: $newCipher,
            entityManager: $this->entityManager,
            auditLogger: $auditLogger,
            rotationParticipants: [$mailParticipant],
        );

        $result = $rotateHandler->handle(new RotateEncryptionKeyCommand(
            actor: $superAdmin,
            oldKey: 'old-key-alpha',
            dryRun: false,
            source: 'test',
        ));

        // 1 user with TOTP secret (encrypted via APP_SECRET) + 1 mail configuration (encrypted via old-key-alpha)
        self::assertSame(2, $result->totalInspected);
        self::assertSame(2, $result->rotatedCount);
        self::assertSame(0, $result->alreadyCurrentCount);

        $this->entityManager->clear();
        $reloaded = $repo->findGlobalFallback();
        self::assertNotNull($reloaded);
        $rotatedCiphertext = $reloaded->getEncryptedSecretsJson();
        self::assertNotNull($rotatedCiphertext);
        self::assertNotSame($oldCiphertext, $rotatedCiphertext);

        // Must now decrypt with ONLY new-key-beta (no previous key fallback!)
        $strictNewCipher = new OpenSslSecretCipher($appSecret, 'new-key-beta', null);
        self::assertFalse($strictNewCipher->needsReEncryption($rotatedCiphertext));
        $newCodec = new MailCredentialsCodec($strictNewCipher);
        self::assertSame('re_rotate_me_777', $newCodec->decrypt($rotatedCiphertext)->apiKey);
    }

    public function testTestMailEndpointEnforcesCsrfRecordsStatusAndAuditWithoutLeakingSecrets(): void
    {
        $superAdmin = $this->createUser('superadmin-testmail@example.test', 'Superadmin TestMail', 'Password12345!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);

        $secretPassword = 'DoNotLeakThisSmtpPassword!9876';

        // SSRF guard (S1-04): loopback host & non-allowlisted SMTP port must be rejected at save time
        $crawler = $this->client->request('GET', '/admin/mail-settings');
        $this->client->submit($crawler->selectButton('E-Mail-Konfiguration speichern')->form([
            'driver' => MailDriverType::Smtp->value,
            'from_email' => 'test@example.org',
            'from_name' => 'Test Mailer',
            'smtp_host' => '127.0.0.1',
            'smtp_port' => '1',
            'smtp_encryption' => 'none',
            'smtp_username' => 'test@example.org',
            'smtp_password' => $secretPassword,
        ]));
        self::assertResponseRedirects('/admin/mail-settings');
        $rejectedCrawler = $this->client->followRedirect();
        self::assertStringContainsString('oeffentlichen SMTP-Hostnamen', $rejectedCrawler->text());
        self::assertStringContainsString('25, 465, 587 oder 2525', $rejectedCrawler->text());

        // Configure SMTP pointing to a non-existent public domain on allowed port 587 so test-mail fails fast via DNS guard without external network
        $this->client->submit($rejectedCrawler->selectButton('E-Mail-Konfiguration speichern')->form([
            'driver' => MailDriverType::Smtp->value,
            'from_email' => 'test@example.org',
            'from_name' => 'Test Mailer',
            'smtp_host' => 'smtp.nonexistent-phase29a.invalid',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_username' => 'test@example.org',
            'smtp_password' => $secretPassword,
        ]));
        self::assertResponseRedirects('/admin/mail-settings');

        // Invalid CSRF must be rejected with 403
        $this->client->request('POST', '/admin/mail-settings/test', [
            '_token' => 'invalid-csrf-token',
            'test_recipient_email' => 'recipient@example.org',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Valid CSRF test-mail attempt updates lastTestAt / lastTestSucceeded and records audit without leaking secrets
        $reloadCrawler = $this->client->request('GET', '/admin/mail-settings');
        $testForm = $reloadCrawler->selectButton('Test-Mail senden')->form([
            'test_recipient_email' => 'recipient@example.org',
        ]);
        $this->client->submit($testForm);
        self::assertResponseRedirects('/admin/mail-settings');

        $afterTestCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $pageContent = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($secretPassword, $pageContent);
        self::assertStringContainsString('Fehlgeschlagen', $afterTestCrawler->text());

        $this->entityManager->clear();
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        $entity = $repo->findGlobalFallback();
        self::assertNotNull($entity);
        self::assertNotNull($entity->getLastTestAt());
        self::assertFalse($entity->getLastTestSucceeded());
        self::assertNotNull($entity->getLastTestError());
        self::assertStringNotContainsString($secretPassword, $entity->getLastTestError());

        /** @var list<SecurityAuditLogEntity> $auditLogs */
        $auditLogs = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => 'mail.config_test_sent',
        ]);
        self::assertCount(1, $auditLogs);
        $serializedAudit = json_encode($auditLogs[0]->getMetadata(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($secretPassword, $serializedAudit);
    }

    public function testGlobalMailSettingsStatusCardAccuratelyReflectsActiveLockedAndDisabledStates(): void
    {
        $carrier = $this->createCarrier('Traeger Status Card');
        $facility = $this->createFacility('Kita Status Card', FacilityType::Kita, 2026, $carrier->getId());
        $superAdmin = $this->createUser('superadmin-status@example.test', 'Superadmin Status', 'Password12345!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);

        // 1. Initially disabled -> displays "E-Mail-Versand deaktiviert"
        $crawlerInitial = $this->client->request('GET', '/admin/mail-settings');
        self::assertResponseIsSuccessful();
        $initialCardText = $crawlerInitial->filter('.mail-status-card')->text();
        self::assertStringContainsString('Aktiver Versandstatus (3-Stufen-Hierarchie)', $initialCardText);
        self::assertStringContainsString('E-Mail-Versand deaktiviert', $initialCardText);
        self::assertStringNotContainsString('Globaler E-Mail-Ausgang aktiv', $initialCardText);

        // 2. Enable global mail (Brevo API) -> global config is active, while fallback defaults to OFF (locked)!
        $this->client->submit($crawlerInitial->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::BrevoApi->value,
            'from_email' => 'noreply@kita-verbund.org',
            'from_name' => 'Kita Verbund',
            'api_key' => 'xkeysib-status-test-key',
            'trigger_notifications' => '1',
        ]));
        self::assertResponseRedirects('/admin/mail-settings');

        $crawlerActiveLockedDefault = $this->client->request('GET', '/admin/mail-settings');
        self::assertResponseIsSuccessful();
        $activeLockedDefaultText = $crawlerActiveLockedDefault->filter('.mail-status-card')->text();
        self::assertStringContainsString('Globaler E-Mail-Ausgang aktiv', $activeLockedDefaultText);
        self::assertStringContainsString('Globaler Fallback durch Superadmin gesperrt', $activeLockedDefaultText);
        self::assertStringContainsString(MailDriverType::BrevoApi->label(), $activeLockedDefaultText);
        self::assertStringContainsString('noreply@kita-verbund.org', $activeLockedDefaultText);
        self::assertStringNotContainsString('E-Mail-Versand deaktiviert', $activeLockedDefaultText);

        // 2b. Explicitly allow global fallback + carrier fallback -> carrier inherits global fallback cleanly
        $allowGlobalForm = $crawlerActiveLockedDefault->selectButton('Fallback-Richtlinie speichern')->form();
        $allowGlobalField = $allowGlobalForm->get('global_fallback_allowed');
        self::assertInstanceOf(ChoiceFormField::class, $allowGlobalField);
        $allowGlobalField->tick();
        $this->client->submit($allowGlobalForm);
        self::assertResponseRedirects('/admin/mail-settings');

        $crawlerActive = $this->client->request('GET', '/admin/mail-settings');
        self::assertResponseIsSuccessful();
        $activeCardText = $crawlerActive->filter('.mail-status-card')->text();
        self::assertStringContainsString('Globaler E-Mail-Ausgang aktiv', $activeCardText);
        self::assertStringContainsString('Fallback fuer Traeger/Einrichtungen erlaubt', $activeCardText);

        $carrierMailPath = sprintf('/carriers/%s/mail-settings', $carrier->getIdString());
        $crawlerCarrierNotOptedIn = $this->client->request('GET', $carrierMailPath);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('E-Mail-Versand deaktiviert', $crawlerCarrierNotOptedIn->filter('.mail-status-card')->text());

        $carrierAllowForm = $crawlerCarrierNotOptedIn->selectButton('Fallback-Freigabe speichern')->form();
        $carrierAllowField = $carrierAllowForm->get('allow_system_mail_fallback');
        self::assertInstanceOf(ChoiceFormField::class, $carrierAllowField);
        $carrierAllowField->tick();
        $this->client->submit($carrierAllowForm);
        self::assertResponseRedirects($carrierMailPath);

        $crawlerCarrierInherited = $this->client->request('GET', $carrierMailPath);
        self::assertResponseIsSuccessful();
        $carrierInheritedText = $crawlerCarrierInherited->filter('.mail-status-card')->text();
        self::assertStringContainsString('Nutzt globalen Fallback', $carrierInheritedText);
        self::assertStringNotContainsString('E-Mail-Versand deaktiviert', $carrierInheritedText);

        // 3. Lock global fallback for carriers/facilities -> /admin/mail-settings STILL shows active global config + locked badge,
        //    while carrier/facility views accurately show "E-Mail-Versand deaktiviert" + locked badge!
        $toggleForm = $crawlerActive->selectButton('Fallback-Richtlinie speichern')->form();
        $toggleField = $toggleForm->get('global_fallback_allowed');
        self::assertInstanceOf(ChoiceFormField::class, $toggleField);
        $toggleField->untick();
        $this->client->submit($toggleForm);
        self::assertResponseRedirects('/admin/mail-settings');

        $crawlerActiveLocked = $this->client->request('GET', '/admin/mail-settings');
        self::assertResponseIsSuccessful();
        $activeLockedText = $crawlerActiveLocked->filter('.mail-status-card')->text();
        self::assertStringContainsString('Globaler E-Mail-Ausgang aktiv', $activeLockedText);
        self::assertStringContainsString('Globaler Fallback durch Superadmin gesperrt', $activeLockedText);
        self::assertStringContainsString(MailDriverType::BrevoApi->label(), $activeLockedText);
        self::assertStringContainsString('noreply@kita-verbund.org', $activeLockedText);
        self::assertStringNotContainsString('E-Mail-Versand deaktiviert', $activeLockedText);

        $crawlerFacilityLocked = $this->client->request('GET', sprintf('/facilities/%s/mail-settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $facilityLockedText = $crawlerFacilityLocked->filter('.mail-status-card')->text();
        self::assertStringContainsString('E-Mail-Versand deaktiviert', $facilityLockedText);
        self::assertStringContainsString('Globaler Fallback durch Superadmin gesperrt', $facilityLockedText);

        // 4. Disable global mail (untick is_active) -> /admin/mail-settings flips back to "E-Mail-Versand deaktiviert"
        $disableForm = $crawlerActiveLocked->selectButton('E-Mail-Konfiguration speichern')->form();
        $isActiveField = $disableForm->get('is_active');
        self::assertInstanceOf(ChoiceFormField::class, $isActiveField);
        $isActiveField->untick();
        $this->client->submit($disableForm);
        self::assertResponseRedirects('/admin/mail-settings');

        $crawlerDisabled = $this->client->request('GET', '/admin/mail-settings');
        self::assertResponseIsSuccessful();
        $disabledCardText = $crawlerDisabled->filter('.mail-status-card')->text();
        self::assertStringContainsString('E-Mail-Versand deaktiviert', $disabledCardText);
        self::assertStringNotContainsString('Globaler E-Mail-Ausgang aktiv', $disabledCardText);
    }
}
