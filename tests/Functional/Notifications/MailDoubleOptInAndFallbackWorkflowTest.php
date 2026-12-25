<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notifications;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\CarrierId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\MutableClock;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class MailDoubleOptInAndFallbackWorkflowTest extends DatabaseWebTestCase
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

        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testSelfServiceEmailChangeDoubleOptInCancelResendRateLimitAndExpiry(): void
    {
        $carrier = $this->createCarrierWithShortCode('Traeger DOI', 'doi', 'de');
        $facility = $this->createFacility('Kita DOI', FacilityType::Kita, 2026, $carrier->getId());
        $this->seedActiveMailConfig(MailScopeType::Carrier, $carrier->getIdString(), 'carrier-doi@example.org');

        $user = $this->createUser(
            email: 'anna.alt@example.org',
            displayName: 'Anna Alt',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-10 08:00:00', new \DateTimeZone('UTC')));

        $this->loginUserWithMfa($user);

        // 1. Fictional / reserved target domain must be rejected
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'Password12345!',
            'new_email' => '1234@doi.de',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'echte, zustellbare E-Mail-Adresse');
        self::assertCount(0, CapturingMailSender::captured());

        // 2. Request change to a real new email
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'Password12345!',
            'new_email' => 'anna.neu@example.org',
        ]));
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('[data-pending-email-banner]', 'anna.neu@example.org');
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        $firstToken = $this->extractTokenFromCapturedMail(0);

        // Verify SHA-256 hash stored, NEVER raw token
        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloaded = $userRepo->findById($user->getId());
        self::assertNotNull($reloaded);
        self::assertSame('anna.alt@example.org', $reloaded->getEmail());
        self::assertSame('anna.neu@example.org', $reloaded->getPendingEmail());
        self::assertSame(hash('sha256', $firstToken), $reloaded->getPendingEmailTokenHash());

        // 3. Immediate resend within 60s cooldown is blocked
        $this->client->submit($crawler->selectButton('Bestaetigungslink erneut senden')->form());
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Bitte warten Sie noch');
        self::assertCount(1, CapturingMailSender::captured());

        // 4. Advance 61s -> resend succeeds and rotates token (first token invalidated!)
        $clock->setNow(new \DateTimeImmutable('2026-06-10 08:01:05', new \DateTimeZone('UTC')));
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink erneut senden')->form());
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'neuer Bestaetigungslink');
        $this->drainMailOutbox();
        self::assertCount(2, CapturingMailSender::captured());
        $secondToken = $this->extractTokenFromCapturedMail(1);
        self::assertNotSame($firstToken, $secondToken);

        // First token is now invalid
        $oldLinkCrawler = $this->client->request('GET', '/account/email-confirm/'.$firstToken);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ungueltig, abgelaufen oder wurde bereits verwendet', $oldLinkCrawler->text());

        // 5. Third request (after another 61s) succeeds; fourth within 15 min is rate-limited!
        $clock->setNow(new \DateTimeImmutable('2026-06-10 08:02:10', new \DateTimeZone('UTC')));
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink erneut senden')->form());
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        $this->drainMailOutbox();
        self::assertCount(3, CapturingMailSender::captured());
        $thirdToken = $this->extractTokenFromCapturedMail(2);

        $clock->setNow(new \DateTimeImmutable('2026-06-10 08:03:20', new \DateTimeZone('UTC')));
        $this->client->submit($crawler->selectButton('Bestaetigungslink erneut senden')->form());
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Zu viele E-Mail-Aenderungsanfragen');
        self::assertCount(3, CapturingMailSender::captured());

        // 6. Cancel pending change clears pending_email and invalidates third token
        $this->client->submit($crawler->selectButton('Aenderung abbrechen')->form());
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'abgebrochen');
        self::assertSame(0, $crawler->filter('[data-pending-email-banner]')->count());

        $cancelledLinkCrawler = $this->client->request('GET', '/account/email-confirm/'.$thirdToken);
        self::assertStringContainsString('ungueltig, abgelaufen oder wurde bereits verwendet', $cancelledLinkCrawler->text());

        // 7. Advance 20 minutes (rate-limit window reset), request again, then test expiry (> 24h)
        $clock->setNow(new \DateTimeImmutable('2026-06-10 08:30:00', new \DateTimeZone('UTC')));
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'Password12345!',
            'new_email' => 'anna.final@example.org',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        $this->drainMailOutbox();
        $fourthToken = $this->extractTokenFromCapturedMail(3);

        // Expire after 24h + 1s
        $clock->setNow(new \DateTimeImmutable('2026-06-11 08:30:01', new \DateTimeZone('UTC')));
        $expiredCrawler = $this->client->request('GET', '/account/email-confirm/'.$fourthToken);
        self::assertStringContainsString('ungueltig, abgelaufen oder wurde bereits verwendet', $expiredCrawler->text());

        // Rewind inside 24h window -> confirm -> single-use rejects replay!
        $clock->setNow(new \DateTimeImmutable('2026-06-10 09:00:00', new \DateTimeZone('UTC')));
        $validCrawler = $this->client->request('GET', '/account/email-confirm/'.$fourthToken);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('no-referrer', (string) $this->client->getResponse()->headers->get('Referrer-Policy'));

        $this->client->submit($validCrawler->selectButton('E-Mail-Adresse jetzt bestaetigen')->form());
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'anna.final@example.org');

        // Replay of the same token must fail cleanly
        $replayCrawler = $this->client->request('GET', '/account/email-confirm/'.$fourthToken);
        self::assertStringContainsString('ungueltig, abgelaufen oder wurde bereits verwendet', $replayCrawler->text());

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        self::assertNotEmpty($auditRepo->findLatest(10, SecurityAuditAction::EmailChangeRequested->value));
        self::assertNotEmpty($auditRepo->findLatest(10, SecurityAuditAction::EmailChangeCancelled->value));
        self::assertNotEmpty($auditRepo->findLatest(10, SecurityAuditAction::EmailChanged->value));
    }

    public function testFictionalToRealEmailUpgradeDeliversConfirmationAndUnlocksNotifications(): void
    {
        $carrier = $this->createCarrierWithShortCode('Kita Verbund', 'kv', 'de');
        $facility = $this->createFacility('Kita Upgrade', FacilityType::Kita, 2026, $carrier->getId());
        $this->seedActiveMailConfig(
            MailScopeType::Carrier,
            $carrier->getIdString(),
            'carrier-upgrade@example.org',
            new MailTriggerSettings(notifications: true, requestDecisions: true),
        );

        $user = $this->createUser(
            email: '1234@kv.de',
            displayName: 'Maria Fiktiv',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );
        $user->setFictionalEmail(true);
        $user->setMailPreferences(new UserMailPreferences(receiveNotificationEmails: true));
        $this->entityManager->flush();

        // Before upgrade: regular notification mail to fictional address is skipped (0 emails), In-App bell active!
        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $user->getId(),
            facilityId: $facility->getId(),
            type: NotificationType::ShiftSwapRequested,
            title: 'Test vor Upgrade',
            body: 'Bleibt nur in der Glocke.',
        ));
        self::assertCount(0, CapturingMailSender::captured());

        /** @var NotificationRepositoryInterface $notificationRepo */
        $notificationRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        self::assertSame(1, $notificationRepo->countUnreadForUser($user->getId()));

        // User requests upgrade from fictional 1234@kv.de -> real maria.echt@example.org
        $this->loginUserWithMfa($user);
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('fiktive Login-Adresse', $crawler->text());

        $this->client->submit($crawler->selectButton('Bestaetigungslink anfordern')->form([
            'current_password' => 'Password12345!',
            'new_email' => 'maria.echt@example.org',
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();

        // Verification mail MUST be delivered to the new real pending_email despite old is_fictional_email=true!
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        self::assertSame('maria.echt@example.org', CapturingMailSender::captured()[0]['message']->toEmail);
        $token = $this->extractTokenFromCapturedMail(0);

        // Confirm upgrade -> sets email = maria.echt@example.org AND is_fictional_email = false!
        $confirmCrawler = $this->client->request('GET', '/account/email-confirm/'.$token);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('echte E-Mail-Versand', $confirmCrawler->text());
        $this->client->submit($confirmCrawler->selectButton('E-Mail-Adresse jetzt bestaetigen')->form());
        self::assertResponseRedirects('/account/security');

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $upgradedUser = $userRepo->findById($user->getId());
        self::assertNotNull($upgradedUser);
        self::assertSame('maria.echt@example.org', $upgradedUser->getEmail());
        self::assertFalse($upgradedUser->isFictionalEmail());
        self::assertNull($upgradedUser->getPendingEmail());

        // After upgrade: regular notification emails ARE delivered to maria.echt@example.org!
        CapturingMailSender::clearCaptured();
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $upgradedUser->getId(),
            facilityId: $facility->getId(),
            type: NotificationType::ShiftSwapRequested,
            title: 'Test nach Upgrade',
            body: 'Kommt jetzt per E-Mail an.',
        ));
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        self::assertSame('maria.echt@example.org', CapturingMailSender::captured()[0]['message']->toEmail);
    }

    public function testAdminAndLeitungAccountCreationAndEditBypassDoubleOptInAndClearStalePending(): void
    {
        $facility = $this->createFacility('Kita Direktaktiv', FacilityType::Kita, 2026);
        $this->seedActiveMailConfig(MailScopeType::Facility, $facility->getIdString(), 'kita-direct@example.org');

        $admin = $this->createUser('admin-direct@example.org', 'Admin Direkt', 'Password12345!', UserRole::Admin);
        $this->loginUserWithMfa($admin);

        // 1. Admin creates a real-email user via /accounts -> immediately active, zero DOI mails, pending_email = null
        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Benutzerkonto anlegen')->form([
            'email' => 'direkt.neu@example.org',
            'display_name' => 'Direkt Neu',
            'password' => 'Password12345!',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
        ]));
        self::assertResponseRedirects();
        self::assertCount(0, CapturingMailSender::captured());

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $created = $userRepo->findByEmail('direkt.neu@example.org');
        self::assertNotNull($created);
        self::assertNull($created->getPendingEmail());

        // Simulate a stale pending email on that user, then have Admin directly change their email via /accounts/{id}/edit
        $created->requestEmailChange(
            'stale.pending@example.org',
            hash('sha256', str_repeat('a', 64)),
            new \DateTimeImmutable('+12 hours', new \DateTimeZone('UTC')),
        );
        $userRepo->save($created);

        $editCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $created->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->submit($editCrawler->selectButton('Aenderungen speichern')->form([
            'email' => 'admin.override@example.org',
            'display_name' => 'Direkt Neu',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
        ]));
        self::assertResponseRedirects();
        self::assertCount(0, CapturingMailSender::captured());

        $this->entityManager->clear();
        $reloaded = $userRepo->findById($created->getId());
        self::assertNotNull($reloaded);
        self::assertSame('admin.override@example.org', $reloaded->getEmail());
        self::assertNull($reloaded->getPendingEmail());
        self::assertNull($reloaded->getPendingEmailTokenHash());
    }

    public function testStrictFallbackDefaultOffPerCarrierAndStandaloneOptInAndGuaranteedOneOfThreeSender(): void
    {
        $carrier = $this->createCarrier('Traeger Strict Fallback');
        $facility = $this->createFacility('Kita Strict Fallback', FacilityType::Kita, 2026, $carrier->getId());
        $standaloneFacility = $this->createFacility('Kita Eigenstaendig', FacilityType::Kita, 2026, null);

        $superAdmin = $this->createUser('super-fb@example.org', 'Superadmin FB', 'Password12345!', UserRole::SuperAdmin);
        $admin = $this->createUser('admin-fb@example.org', 'Admin FB', 'Password12345!', UserRole::Admin);
        $carrierUser = $this->createUser('carrier-fb@example.org', 'Carrier FB', 'Password12345!', UserRole::Carrier, carrierId: $carrier->getId());

        // Seed active Global System Mail with default globalFallbackAllowed = false!
        $this->seedActiveMailConfig(
            MailScopeType::GlobalFallback,
            null,
            'system-global@example.org',
            new MailTriggerSettings(notifications: true, requestDecisions: true, passwordReset: true),
            globalFallbackAllowed: false,
        );

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $msg = new OutboundEmailMessage('empfaenger@example.org', 'Empfaenger', 'Betreff', 'Text', '<p>Text</p>');

        // 1. Default globalFallbackAllowed = false -> tenant gets 0 fallback mails!
        $res1 = $mailer->sendForScope($facility->getId(), $carrier->getId(), MailTriggerType::Notifications, $msg);
        self::assertFalse($res1->success);
        self::assertCount(0, CapturingMailSender::captured());

        // 2. System-level mail STILL sends via global system mail even while globalFallbackAllowed = false!
        $resSystem = $mailer->sendForScope(null, null, MailTriggerType::Notifications, $msg, isSystemLevelMail: true);
        self::assertTrue($resSystem->success);
        self::assertTrue($resSystem->queued);
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        self::assertSame('system-global@example.org', CapturingMailSender::captured()[0]['config']->fromEmail);
        CapturingMailSender::clearCaptured();

        // 3. ROLE_CARRIER cannot toggle carrier fallback (403 on POST)
        $this->loginUserWithMfa($carrierUser);
        $carrierMailPath = sprintf('/carriers/%s/mail-settings', $carrier->getIdString());
        $this->client->request('POST', $carrierMailPath.'/fallback-toggle', [
            '_token' => 'any',
            'allow_system_mail_fallback' => '1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 4. SuperAdmin turns global fallback ON -> carrier STILL blocked because carrier opt-in is OFF!
        $this->loginUserWithMfa($superAdmin);
        $crawlerGlobal = $this->client->request('GET', '/admin/mail-settings');
        $globalToggleForm = $crawlerGlobal->selectButton('Fallback-Richtlinie speichern')->form();
        $globalToggleField = $globalToggleForm->get('global_fallback_allowed');
        self::assertInstanceOf(ChoiceFormField::class, $globalToggleField);
        $globalToggleField->tick();
        $this->client->submit($globalToggleForm);
        self::assertResponseRedirects('/admin/mail-settings');

        $this->entityManager->clear();
        $resGlobalOnCarrierOff = $mailer->sendForScope($facility->getId(), $carrier->getId(), MailTriggerType::Notifications, $msg);
        self::assertFalse($resGlobalOnCarrierOff->success);
        self::assertCount(0, CapturingMailSender::captured());

        // 5. ROLE_ADMIN opts the carrier IN via /carriers/{id}/mail-settings/fallback-toggle -> NOW fallback sends 1 mail!
        $this->loginUserWithMfa($admin);
        $crawlerCarrier = $this->client->request('GET', $carrierMailPath);
        self::assertResponseIsSuccessful();
        $carrierToggleForm = $crawlerCarrier->selectButton('Fallback-Freigabe speichern')->form();
        $carrierToggleField = $carrierToggleForm->get('allow_system_mail_fallback');
        self::assertInstanceOf(ChoiceFormField::class, $carrierToggleField);
        $carrierToggleField->tick();
        $this->client->submit($carrierToggleForm);
        self::assertResponseRedirects($carrierMailPath);

        $this->entityManager->clear();
        $resFallbackSent = $mailer->sendForScope($facility->getId(), $carrier->getId(), MailTriggerType::Notifications, $msg);
        self::assertTrue($resFallbackSent->success);
        self::assertTrue($resFallbackSent->queued);
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        self::assertSame('system-global@example.org', CapturingMailSender::captured()[0]['config']->fromEmail);
        CapturingMailSender::clearCaptured();

        // 6. Standalone facility: OFF by default even when global ON -> 0 mails; Admin opts standalone facility IN -> 1 mail!
        $resStandaloneOff = $mailer->sendForScope($standaloneFacility->getId(), null, MailTriggerType::Notifications, $msg);
        self::assertFalse($resStandaloneOff->success);
        self::assertCount(0, CapturingMailSender::captured());

        $standaloneMailPath = sprintf('/facilities/%s/mail-settings', $standaloneFacility->getIdString());
        $crawlerStandalone = $this->client->request('GET', $standaloneMailPath);
        self::assertResponseIsSuccessful();
        $standaloneToggleForm = $crawlerStandalone->selectButton('Fallback-Freigabe speichern')->form();
        $standaloneToggleField = $standaloneToggleForm->get('allow_system_mail_fallback');
        self::assertInstanceOf(ChoiceFormField::class, $standaloneToggleField);
        $standaloneToggleField->tick();
        $this->client->submit($standaloneToggleForm);
        self::assertResponseRedirects($standaloneMailPath);

        $this->entityManager->clear();
        $resStandaloneOn = $mailer->sendForScope($standaloneFacility->getId(), null, MailTriggerType::Notifications, $msg);
        self::assertTrue($resStandaloneOn->success);
        self::assertTrue($resStandaloneOn->queued);
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        self::assertSame('system-global@example.org', CapturingMailSender::captured()[0]['config']->fromEmail);
        CapturingMailSender::clearCaptured();

        // 7. Guaranteed 1-of-3 sender: BOTH Facility AND Carrier active -> strictly 1 email sent using ONLY Facility sender!
        $this->seedActiveMailConfig(
            MailScopeType::Carrier,
            $carrier->getIdString(),
            'carrier-only@example.org',
            new MailTriggerSettings(notifications: true),
        );
        $this->seedActiveMailConfig(
            MailScopeType::Facility,
            $facility->getIdString(),
            'facility-only@example.org',
            new MailTriggerSettings(notifications: true),
        );

        $this->entityManager->clear();
        $resOneOfThree = $mailer->sendForScope($facility->getId(), $carrier->getId(), MailTriggerType::Notifications, $msg);
        self::assertTrue($resOneOfThree->success);
        self::assertTrue($resOneOfThree->queued);
        self::assertSame(MailScopeType::Facility, $resOneOfThree->resolvedScope);
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured(), 'Must send strictly 1 email (never 2 when both Facility and Carrier configs are active).');
        self::assertSame('facility-only@example.org', CapturingMailSender::captured()[0]['config']->fromEmail);
    }

    public function testFacilityMailSettingsRbacHidesUiAndBlocksLeitungUntilExplicitlyDelegated(): void
    {
        $carrier = $this->createCarrier('Traeger RBAC Mail');
        $facility = $this->createFacility('Kita RBAC Mail', FacilityType::Kita, 2026, $carrier->getId());

        $defaultLeitung = $this->createUser(
            'leitung-default-mail@example.org',
            'Leitung Default',
            'Password12345!',
            UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $delegatedLeitung = $this->createUser(
            'leitung-delegated-mail@example.org',
            'Leitung Delegated',
            'Password12345!',
            UserRole::Leitung,
            facilityId: $facility->getId(),
            delegatedPermissions: [Permission::FacilityManageMailSettings],
        );
        $carrierUser = $this->createUser(
            'carrier-rbac-mail@example.org',
            'Carrier RBAC',
            'Password12345!',
            UserRole::Carrier,
            carrierId: $carrier->getId(),
        );

        $facilitySettingsPath = sprintf('/facilities/%s/settings', $facility->getIdString());
        $facilityMailPath = sprintf('/facilities/%s/mail-settings', $facility->getIdString());

        // 1. Default ROLE_LEITUNG: 403 on facility mail settings, NO link in sidebar, NO shortcut link in settings
        $this->loginUserWithMfa($defaultLeitung);
        $this->client->request('GET', $facilityMailPath);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $settingsCrawler = $this->client->request('GET', $facilitySettingsPath);
        self::assertResponseIsSuccessful();
        $sidebarLinks = $settingsCrawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertNotContains('E-Mail-Ausgang', $sidebarLinks);
        self::assertSame(0, $settingsCrawler->filter(sprintf('a[href="%s"]', $facilityMailPath))->count());

        // 2. Delegated ROLE_LEITUNG: sees link in sidebar & settings shortcut bar, gets 200 OK
        $this->loginUserWithMfa($delegatedLeitung);
        $delegatedSettingsCrawler = $this->client->request('GET', $facilitySettingsPath);
        self::assertResponseIsSuccessful();
        $delegatedSidebarLinks = $delegatedSettingsCrawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertContains('E-Mail-Ausgang', $delegatedSidebarLinks);
        self::assertGreaterThanOrEqual(1, $delegatedSettingsCrawler->filter(sprintf('a[href="%s"]', $facilityMailPath))->count());

        $this->client->request('GET', $facilityMailPath);
        self::assertResponseIsSuccessful();

        // 3. Default ROLE_CARRIER: sees facility mail link in sidebar and gets 200 OK on own facility
        $this->loginUserWithMfa($carrierUser);
        $carrierDashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $carrierSidebarLinks = $carrierDashCrawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertContains('E-Mail-Ausgang', $carrierSidebarLinks);

        $this->client->request('GET', $facilityMailPath);
        self::assertResponseIsSuccessful();
    }

    private function createCarrierWithShortCode(string $name, string $shortCode, string $suffix): CarrierEntity
    {
        $carrier = new CarrierEntity(
            id: CarrierId::fromString(Uuid::v7()->toRfc4122()),
            name: $name,
            shortCode: $shortCode,
            loginDomainSuffix: $suffix,
        );
        $this->entityManager->persist($carrier);
        $this->entityManager->flush();

        return $carrier;
    }

    private function seedActiveMailConfig(
        MailScopeType $scopeType,
        ?string $scopeTargetId,
        string $fromEmail,
        ?MailTriggerSettings $triggers = null,
        bool $globalFallbackAllowed = false,
    ): void {
        /** @var MailConfigurationRepositoryInterface $mailRepo */
        $mailRepo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);

        $mailRepo->save(new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: $scopeType,
            scopeTargetId: $scopeTargetId,
            isActive: true,
            globalFallbackAllowed: $globalFallbackAllowed,
            driver: MailDriverType::Smtp,
            fromEmail: $fromEmail,
            fromName: 'Test Absender',
            replyToEmail: null,
            settings: new MailTransportSettings(smtpHost: 'smtp.example.org', smtpPort: 587),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: 'secret-pass')),
            triggers: $triggers ?? MailTriggerSettings::allDisabled(),
            updatedByDisplayName: 'Test Seeder',
            now: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ));
    }

    private function extractTokenFromCapturedMail(int $index): string
    {
        $messages = CapturingMailSender::captured();
        self::assertArrayHasKey($index, $messages);
        $body = $messages[$index]['message']->textBody;
        self::assertMatchesRegularExpression('#/account/email-confirm/([0-9a-f]{64})#', $body);
        self::assertSame(1, preg_match('#/account/email-confirm/([0-9a-f]{64})#', $body, $matches));

        return $matches[1];
    }
}
