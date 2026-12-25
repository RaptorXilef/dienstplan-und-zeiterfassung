<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notifications;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailOutboxStatus;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use App\Notifications\Application\Mail\MailOutboxProcessor;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Console\ProcessMailOutboxCommand;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\Notifications\Infrastructure\Security\NotificationsFieldEncryptionRotationParticipant;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\MutableClock;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class MailOutboxAndCronWorkflowTest extends DatabaseWebTestCase
{
    private ?string $previousAppCronToken = null;
    private bool $hadAppCronToken = false;

    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();

        $this->hadAppCronToken = array_key_exists('APP_CRON_TOKEN', $_ENV);
        $this->previousAppCronToken = isset($_ENV['APP_CRON_TOKEN']) && is_string($_ENV['APP_CRON_TOKEN'])
            ? $_ENV['APP_CRON_TOKEN']
            : null;

        /** @var CacheItemPoolInterface $cache */
        $cache = static::getContainer()->get('cache.app');
        $cache->clear();
    }

    protected function tearDown(): void
    {
        CapturingMailSender::resetAndDisable();

        if ($this->hadAppCronToken && $this->previousAppCronToken !== null) {
            $_ENV['APP_CRON_TOKEN'] = $this->previousAppCronToken;
            $_SERVER['APP_CRON_TOKEN'] = $this->previousAppCronToken;
            putenv('APP_CRON_TOKEN='.$this->previousAppCronToken);
        } else {
            unset($_ENV['APP_CRON_TOKEN'], $_SERVER['APP_CRON_TOKEN']);
            putenv('APP_CRON_TOKEN');
        }

        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testPriorityOrderingRateLimitsAndSensitiveHighPriorityBodyScrubbing(): void
    {
        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-26 08:00:00', $utc));

        $carrier = $this->createCarrier('Traeger RateLimit');
        $facility = $this->createFacility('Kita RateLimit', FacilityType::Kita, 2026, $carrier->getId());

        // Configure per_run = 2, per_hour = 3, per_day = 4
        $config = $this->seedMailConfig(
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->getIdString(),
            fromEmail: 'kita-limits@example.org',
            rateLimitPerRun: 2,
            rateLimitPerHour: 3,
            rateLimitPerDay: 4,
        );

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);

        // Enqueue 4 low-priority bulk schedule emails FIRST
        for ($i = 1; $i <= 4; ++$i) {
            $clock->setNow(new \DateTimeImmutable(sprintf('2026-12-26 08:00:%02d', $i), $utc));
            $res = $mailer->sendForScope(
                $facility->getId(),
                $carrier->getId(),
                MailTriggerType::SchedulePublish,
                new OutboundEmailMessage(
                    toEmail: sprintf('bulk%d@example.org', $i),
                    toName: 'Bulk '.$i,
                    subject: 'Bulk Schedule #'.$i,
                    textBody: 'Low priority schedule body '.$i,
                    htmlBody: '<p>Low '.$i.'</p>',
                ),
                priority: MailOutboxPriority::Low,
            );
            self::assertTrue($res->success);
            self::assertTrue($res->queued);
            self::assertNotNull($res->outboxId);
        }

        // Enqueue 1 normal-priority notification AFTER low-priority rows
        $clock->setNow(new \DateTimeImmutable('2026-12-26 08:00:10', $utc));
        $normalRes = $mailer->sendForScope(
            $facility->getId(),
            $carrier->getId(),
            MailTriggerType::Notifications,
            new OutboundEmailMessage(
                toEmail: 'normal@example.org',
                toName: 'Normal User',
                subject: 'Normal Request',
                textBody: 'Normal body',
                htmlBody: '<p>Normal</p>',
            ),
            priority: MailOutboxPriority::Normal,
        );
        self::assertTrue($normalRes->queued);

        // Enqueue 1 high-priority DOI/Reset mail LAST
        $clock->setNow(new \DateTimeImmutable('2026-12-26 08:00:15', $utc));
        $highSecretUrl = 'https://example.org/reset-password/'.str_repeat('f', 64);
        $highRes = $mailer->sendForScope(
            $facility->getId(),
            $carrier->getId(),
            MailTriggerType::PasswordReset,
            new OutboundEmailMessage(
                toEmail: 'urgent@example.org',
                toName: 'Urgent User',
                subject: 'High Priority Reset',
                textBody: 'Reset link: '.$highSecretUrl,
                htmlBody: '<p>'.$highSecretUrl.'</p>',
                replyTo: 'security@example.org',
            ),
            priority: MailOutboxPriority::High,
        );
        self::assertTrue($highRes->queued);
        self::assertNotNull($highRes->outboxId);

        // Verify body_text / body_html are encrypted at rest while pending!
        /** @var array{body_text: string, body_html: string}|false $rawRowBeforeSend */
        $rawRowBeforeSend = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT body_text, body_html FROM mail_outbox WHERE id = :id',
            ['id' => $highRes->outboxId],
        );
        self::assertIsArray($rawRowBeforeSend);
        self::assertStringStartsWith('v2:', $rawRowBeforeSend['body_text']);
        self::assertStringNotContainsString(str_repeat('f', 64), $rawRowBeforeSend['body_text']);

        /** @var MailOutboxProcessor $processor */
        $processor = static::getContainer()->get(MailOutboxProcessor::class);

        // Run 1 (08:01): per_run = 2 -> MUST dispatch High FIRST, then Normal SECOND (4 low left pending)
        $clock->setNow(new \DateTimeImmutable('2026-12-26 08:01:00', $utc));
        $run1 = $processor->processGlobal(purge: false);
        self::assertSame(2, $run1->sent);
        self::assertSame(4, $run1->rateLimited);

        $captured1 = CapturingMailSender::capturedMessages();
        self::assertCount(2, $captured1);
        self::assertSame('urgent@example.org', $captured1[0]->toEmail);
        self::assertSame('security@example.org', $captured1[0]->replyTo);
        self::assertStringContainsString($highSecretUrl, $captured1[0]->textBody);
        self::assertSame('normal@example.org', $captured1[1]->toEmail);

        // Verify sensitive high-priority body was scrubbed to NULL right after sent!
        /** @var array{status: string, body_text: ?string, body_html: ?string}|false $rawRowAfterSend */
        $rawRowAfterSend = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT status, body_text, body_html FROM mail_outbox WHERE id = :id',
            ['id' => $highRes->outboxId],
        );
        self::assertIsArray($rawRowAfterSend);
        self::assertSame('sent', $rawRowAfterSend['status']);
        self::assertNull($rawRowAfterSend['body_text']);
        self::assertNull($rawRowAfterSend['body_html']);

        // Run 2 (08:02): per_hour = 3 (already 2 sent) -> ONLY 1 low-priority mail sent (bulk1), 3 remain pending!
        CapturingMailSender::clearCaptured();
        $clock->setNow(new \DateTimeImmutable('2026-12-26 08:02:00', $utc));
        $run2 = $processor->processGlobal(purge: false);
        self::assertSame(1, $run2->sent);
        self::assertSame(3, $run2->rateLimited);
        self::assertSame('bulk1@example.org', CapturingMailSender::capturedMessages()[0]->toEmail);

        // Run 3 (08:03): hourly limit reached (3/3) -> 0 sent, 3 rate-limited!
        CapturingMailSender::clearCaptured();
        $clock->setNow(new \DateTimeImmutable('2026-12-26 08:03:00', $utc));
        $run3 = $processor->processGlobal(purge: false);
        self::assertSame(0, $run3->sent);
        self::assertSame(3, $run3->rateLimited);

        // Run 4 (09:05 - >1h later): hourly window cleared, daily limit = 4 (3 sent today) -> ONLY 1 sent (bulk2), 2 remain!
        CapturingMailSender::clearCaptured();
        $clock->setNow(new \DateTimeImmutable('2026-12-26 09:05:00', $utc));
        $run4 = $processor->processGlobal(purge: false);
        self::assertSame(1, $run4->sent);
        self::assertSame(2, $run4->rateLimited);
        self::assertSame('bulk2@example.org', CapturingMailSender::capturedMessages()[0]->toEmail);

        // Run 5 (10:10 - daily limit 4/4 reached) -> 0 sent, 2 rate-limited!
        CapturingMailSender::clearCaptured();
        $clock->setNow(new \DateTimeImmutable('2026-12-26 10:10:00', $utc));
        $run5 = $processor->processGlobal(purge: false);
        self::assertSame(0, $run5->sent);
        self::assertSame(2, $run5->rateLimited);

        // Run 6 (next day 09:10 - >24h later): daily window cleared -> remaining 2 sent (bulk3, bulk4)!
        CapturingMailSender::clearCaptured();
        $clock->setNow(new \DateTimeImmutable('2026-12-27 09:10:00', $utc));
        $run6 = $processor->processGlobal(purge: false);
        self::assertSame(2, $run6->sent);
        self::assertSame(0, $run6->rateLimited);
        self::assertSame('bulk3@example.org', CapturingMailSender::capturedMessages()[0]->toEmail);
        self::assertSame('bulk4@example.org', CapturingMailSender::capturedMessages()[1]->toEmail);

        self::assertSame(MailScopeType::Facility, $config->getScopeType());
    }

    public function testRetryBackoffErrorSanitizationStaleLockRecoveryAnd30DayPurge(): void
    {
        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-26 10:00:00', $utc));

        $facility = $this->createFacility('Kita Retry', FacilityType::Kita, 2026);
        $config = $this->seedMailConfig(
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->getIdString(),
            fromEmail: 'retry@example.org',
            smtpPassword: 'SuperSecretSmtpPassword999!',
        );

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $queued = $mailer->sendForScope(
            $facility->getId(),
            null,
            MailTriggerType::Notifications,
            new OutboundEmailMessage('retry-target@example.org', 'Retry Target', 'Retry Subject', 'Body'),
        );
        self::assertNotNull($queued->outboxId);

        /** @var MailOutboxProcessor $processor */
        $processor = static::getContainer()->get(MailOutboxProcessor::class);

        // Simulate transient error leaking the SMTP password and a reset token URL
        CapturingMailSender::failWith('SMTP 421 temp fail password=SuperSecretSmtpPassword999! /reset-password/deadbeef123456');

        // Attempt 1 (10:00) -> retried (+2 min => 10:02), sanitized error
        $r1 = $processor->processGlobal(purge: false);
        self::assertSame(0, $r1->sent);
        self::assertSame(1, $r1->retried);
        self::assertSame(0, $r1->failed);

        $this->entityManager->clear();
        $row1 = $this->entityManager->find(MailOutboxEntity::class, $queued->outboxId);
        self::assertNotNull($row1);
        self::assertSame(MailOutboxStatus::Pending, $row1->getStatus());
        self::assertSame(1, $row1->getAttempts());
        self::assertSame('2026-12-26 10:02:00', $row1->getNextAttemptAt()->format('Y-m-d H:i:s'));
        self::assertNotNull($row1->getLastError());
        self::assertStringNotContainsString('SuperSecretSmtpPassword999!', $row1->getLastError());
        self::assertStringNotContainsString('deadbeef123456', $row1->getLastError());
        self::assertStringContainsString('[REDACTED]', $row1->getLastError());

        // Before 10:02 -> NOT due yet!
        $clock->setNow(new \DateTimeImmutable('2026-12-26 10:01:30', $utc));
        self::assertSame(0, $processor->processGlobal(purge: false)->claimed);

        // Attempt 2 (10:02 -> +10 min => 10:12), Attempt 3 (10:12 -> +30 min => 10:42), Attempt 4 (10:42 -> +2h => 12:42), Attempt 5 (12:42 -> FAILED!)
        $clock->setNow(new \DateTimeImmutable('2026-12-26 10:02:00', $utc));
        self::assertSame(1, $processor->processGlobal(purge: false)->retried);

        $clock->setNow(new \DateTimeImmutable('2026-12-26 10:12:00', $utc));
        self::assertSame(1, $processor->processGlobal(purge: false)->retried);

        $clock->setNow(new \DateTimeImmutable('2026-12-26 10:42:00', $utc));
        self::assertSame(1, $processor->processGlobal(purge: false)->retried);

        $clock->setNow(new \DateTimeImmutable('2026-12-26 12:42:00', $utc));
        $r5 = $processor->processGlobal(purge: false);
        self::assertSame(0, $r5->retried);
        self::assertSame(1, $r5->failed);

        $this->entityManager->clear();
        $rowFinal = $this->entityManager->find(MailOutboxEntity::class, $queued->outboxId);
        self::assertNotNull($rowFinal);
        self::assertSame(MailOutboxStatus::Failed, $rowFinal->getStatus());
        self::assertSame(5, $rowFinal->getAttempts());

        // Test stale lock recovery (> 5 min processing lock is reclaimed and delivered!)
        CapturingMailSender::failWith(null);
        $clock->setNow(new \DateTimeImmutable('2026-12-26 13:00:00', $utc));
        $staleRes = $mailer->sendForScope(
            $facility->getId(),
            null,
            MailTriggerType::Notifications,
            new OutboundEmailMessage('stale-lock@example.org', 'Stale', 'Stale Lock Subject', 'Body'),
        );
        self::assertNotNull($staleRes->outboxId);

        $this->entityManager->getConnection()->executeStatement(
            "UPDATE mail_outbox SET status = 'processing', locked_at = '2026-12-26 12:50:00' WHERE id = :id",
            ['id' => $staleRes->outboxId],
        );

        $reclaimRun = $processor->processGlobal(purge: false);
        self::assertSame(1, $reclaimRun->reclaimedLocks);
        self::assertSame(1, $reclaimRun->sent);

        // Test 30-day retention purge: advance +31 days -> both completed rows (failed + sent) purged!
        $clock->setNow(new \DateTimeImmutable('2027-01-27 13:00:00', $utc));
        $purgeRun = $processor->processGlobal(purge: true);
        self::assertSame(2, $purgeRun->purged);
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM mail_outbox'));
        self::assertSame(MailScopeType::Facility, $config->getScopeType());
    }

    public function testGlobalCronVsOptionalCustomCronIsolationCliAndHttpEndpoints(): void
    {
        $globalToken = 'global-mail-cron-secret-token-1234567890abcdef';
        $_ENV['APP_CRON_TOKEN'] = $globalToken;
        $_SERVER['APP_CRON_TOKEN'] = $globalToken;
        putenv('APP_CRON_TOKEN='.$globalToken);

        $carrier = $this->createCarrier('Traeger Cron Isolation');
        $facility = $this->createFacility('Kita Cron Isolation', FacilityType::Kita, 2026, $carrier->getId());

        // Both Carrier and Facility have active configs -> 1-of-3 guarantees ONLY Facility sends!
        $carrierConfig = $this->seedMailConfig(
            scopeType: MailScopeType::Carrier,
            scopeTargetId: $carrier->getIdString(),
            fromEmail: 'carrier-iso@example.org',
        );
        $facilityConfig = $this->seedMailConfig(
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->getIdString(),
            fromEmail: 'facility-iso@example.org',
        );

        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);

        // 1. Default custom_cron_enabled = false:
        //    - Enqueue 1 mail for facility (resolves strictly to Facility config, never Carrier -> 1 outbox row!)
        $enqueue1 = $mailer->sendForScope(
            $facility->getId(),
            $carrier->getId(),
            MailTriggerType::Notifications,
            new OutboundEmailMessage('first@example.org', 'First', 'Subject 1', 'Body 1'),
        );
        self::assertTrue($enqueue1->queued);
        self::assertSame(MailScopeType::Facility, $enqueue1->resolvedScope);
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM mail_outbox'));

        //    - Custom cron endpoint MUST return 403 while custom_cron_enabled = false!
        $this->client->request('POST', '/cron/mail-outbox/'.$facilityConfig->getId());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('no-referrer', (string) $this->client->getResponse()->headers->get('Referrer-Policy'));

        //    - Global cron rejects missing token (401) and ignores query-string ?token= (401)
        $this->client->request('POST', '/cron/mail-outbox?token='.$globalToken);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        //    - Global cron with valid X-Mail-Cron-Token dispatches the facility's outbox cleanly!
        $this->client->request('POST', '/cron/mail-outbox', [], [], [
            'HTTP_X_MAIL_CRON_TOKEN' => $globalToken,
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('no-referrer', (string) $this->client->getResponse()->headers->get('Referrer-Policy'));

        /** @var array<string, mixed> $globalJson */
        $globalJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ok', $globalJson['status']);
        self::assertSame(1, $globalJson['sent']);
        self::assertArrayNotHasKey('recipient_email', $globalJson);
        self::assertStringNotContainsString('first@example.org', (string) $this->client->getResponse()->getContent());

        self::assertCount(1, CapturingMailSender::captured());
        self::assertSame('facility-iso@example.org', CapturingMailSender::captured()[0]['config']->fromEmail);
        CapturingMailSender::clearCaptured();

        // 2. Enable custom_cron_enabled = true + set encrypted secret on Facility config
        $customSecret = 'facility-custom-cron-secret-9876543210abcdef1234';
        /** @var SecretEncryptorInterface $encryptor */
        $encryptor = static::getContainer()->get(SecretEncryptorInterface::class);
        /** @var MailConfigurationRepositoryInterface $configRepo */
        $configRepo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);

        $managedFacilityConfig = $configRepo->findById($facilityConfig->getId());
        self::assertNotNull($managedFacilityConfig);
        $managedFacilityConfig->updateConfiguration(
            isActive: true,
            driver: $managedFacilityConfig->getDriver(),
            fromEmail: $managedFacilityConfig->getFromEmail(),
            fromName: $managedFacilityConfig->getFromName(),
            replyToEmail: $managedFacilityConfig->getReplyToEmail(),
            settings: $managedFacilityConfig->getTransportSettings(),
            encryptedSecretsJson: $managedFacilityConfig->getEncryptedSecretsJson(),
            triggers: $managedFacilityConfig->getTriggerSettings(),
            updatedByDisplayName: 'Test Admin',
            now: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            customCronEnabled: true,
            customCronSecretEncrypted: $encryptor->encrypt($customSecret),
            updateCustomCronSecret: true,
        );
        $configRepo->save($managedFacilityConfig);

        // Enqueue 1 mail for Facility (custom cron ON) and 1 mail for Carrier (custom cron OFF)
        $mailer->sendForScope(
            $facility->getId(),
            $carrier->getId(),
            MailTriggerType::Notifications,
            new OutboundEmailMessage('facility-custom@example.org', 'Fac', 'Fac Subject', 'Body'),
        );
        $mailer->sendForScope(
            null,
            $carrier->getId(),
            MailTriggerType::Notifications,
            new OutboundEmailMessage('carrier-global@example.org', 'Car', 'Car Subject', 'Body'),
        );

        // Global CLI command MUST dispatch Carrier mail and STRICTLY SKIP Facility mail!
        /** @var ProcessMailOutboxCommand $cliCommand */
        $cliCommand = static::getContainer()->get(ProcessMailOutboxCommand::class);
        $tester = new CommandTester($cliCommand);
        self::assertSame(0, $tester->execute(['--no-purge' => true]));

        $afterGlobalCli = CapturingMailSender::capturedMessages();
        self::assertCount(1, $afterGlobalCli);
        self::assertSame('carrier-global@example.org', $afterGlobalCli[0]->toEmail);
        CapturingMailSender::clearCaptured();

        // Custom cron endpoint rejects missing token, wrong token, query token, and global token (401)
        $customUrl = '/cron/mail-outbox/'.$facilityConfig->getId();
        $this->client->request('POST', $customUrl);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $this->client->request('POST', $customUrl.'?token='.$customSecret);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $this->client->request('POST', $customUrl, [], [], [
            'HTTP_X_MAIL_CRON_TOKEN' => $globalToken,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        // Custom cron endpoint with valid X-Mail-Cron-Token dispatches ONLY Facility mail and updates custom_cron_last_run_at!
        $this->client->request('POST', $customUrl, [], [], [
            'HTTP_X_MAIL_CRON_TOKEN' => $customSecret,
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('no-referrer', (string) $this->client->getResponse()->headers->get('Referrer-Policy'));

        /** @var array<string, mixed> $customJson */
        $customJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ok', $customJson['status']);
        self::assertSame($facilityConfig->getId(), $customJson['configId']);
        self::assertSame(1, $customJson['sent']);
        self::assertStringNotContainsString('facility-custom@example.org', (string) $this->client->getResponse()->getContent());

        $afterCustomCron = CapturingMailSender::capturedMessages();
        self::assertCount(1, $afterCustomCron);
        self::assertSame('facility-custom@example.org', $afterCustomCron[0]->toEmail);

        $this->entityManager->clear();
        $reloadedFacilityConfig = $configRepo->findById($facilityConfig->getId());
        self::assertNotNull($reloadedFacilityConfig?->getCustomCronLastRunAt());
        self::assertSame(MailScopeType::Carrier, $carrierConfig->getScopeType());
    }

    public function testStepUpSecretRevealRbacAndEncryptionKeyRotation(): void
    {
        $carrier = $this->createCarrier('Traeger StepUp Cron');
        $facility = $this->createFacility('Kita StepUp Cron', FacilityType::Kita, 2026, $carrier->getId());

        $admin = $this->createUser(
            email: 'admin-cron-reveal@example.org',
            displayName: 'Admin Cron',
            plainPassword: 'AdminCronPassword123!',
            role: UserRole::Admin,
        );
        $adminTotpSecret = $this->enrollTotpForUser($admin);

        $defaultLeitung = $this->createUser(
            email: 'leitung-blocked-cron@example.org',
            displayName: 'Leitung Blocked',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $delegatedLeitung = $this->createUser(
            email: 'leitung-delegated-cron@example.org',
            displayName: 'Leitung Delegated',
            plainPassword: 'DelegatedPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            delegatedPermissions: [Permission::FacilityManageMailSettings],
        );

        $facilityMailPath = sprintf('/facilities/%s/mail-settings', $facility->getIdString());
        $revealPath = $facilityMailPath.'/cron/reveal';
        $plainCronSecret = 'custom-facility-cron-secret-value-2026-abcdef99';

        // 1. Admin configures facility mail with rate limits + custom_cron_enabled = true + secret
        $this->loginUserWithMfa($admin);
        $crawler = $this->client->request('GET', $facilityMailPath);
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('E-Mail-Konfiguration speichern')->form([
            'is_active' => '1',
            'driver' => MailDriverType::ResendApi->value,
            'from_email' => 'stepup@example.org',
            'from_name' => 'Kita StepUp',
            'api_key' => 're_stepup_api_key_12345',
            'rate_limit_per_run' => '15',
            'rate_limit_per_hour' => '45',
            'rate_limit_per_day' => '180',
            'custom_cron_secret' => $plainCronSecret,
        ]);
        $customCronCheckbox = $form->get('custom_cron_enabled');
        self::assertInstanceOf(ChoiceFormField::class, $customCronCheckbox);
        $customCronCheckbox->tick();
        $this->client->submit($form);
        self::assertResponseRedirects($facilityMailPath);

        // 2. Normal GET HTML MUST NEVER expose plaintext cron secret or 'cron-job.org'
        $reloadCrawler = $this->client->request('GET', $facilityMailPath);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($plainCronSecret, $html);
        self::assertStringNotContainsString('cron-job.org', $html);
        self::assertStringContainsString('URL &amp; Geheimnis anzeigen', $html);

        $revealCsrf = (string) $reloadCrawler->filter('[data-mail-cron-reveal-form]')->attr('data-csrf-token');
        self::assertNotSame('', $revealCsrf);

        // 3. Wrong password rejected (403, no-store)
        $this->client->request(
            'POST',
            $revealPath,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $revealCsrf],
            json_encode(['current_password' => 'WrongPassword!', 'totp_code' => '000000'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        // 4. Right password but missing TOTP for MFA-enrolled Admin -> rejected (403)
        $this->client->request(
            'POST',
            $revealPath,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $revealCsrf],
            json_encode(['current_password' => 'AdminCronPassword123!', 'totp_code' => ''], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 5. Valid password + valid TOTP reveals Cron-URL, decrypted secret, and cron-job.org 60s preset!
        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $validCode = $totpService->computeCode($adminTotpSecret);

        $this->client->request(
            'POST',
            $revealPath,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $revealCsrf],
            json_encode(['current_password' => 'AdminCronPassword123!', 'totp_code' => $validCode], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('no-referrer', (string) $this->client->getResponse()->headers->get('Referrer-Policy'));

        /** @var array<string, mixed> $revealJson */
        $revealJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($revealJson['ok']);
        self::assertSame($plainCronSecret, $revealJson['secret']);
        self::assertSame('X-Mail-Cron-Token', $revealJson['headerName']);
        self::assertSame('POST', $revealJson['method']);
        self::assertSame(60, $revealJson['intervalSeconds']);
        self::assertSame(30, $revealJson['timeoutSeconds']);
        self::assertStringContainsString('/cron/mail-outbox/', (string) $revealJson['cronUrl']);
        self::assertIsArray($revealJson['providerPreset']);
        self::assertSame('cron-job.org', $revealJson['providerPreset']['name']);

        // Audit log records reveal WITHOUT leaking secret value!
        /** @var list<SecurityAuditLogEntity> $revealAudits */
        $revealAudits = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => 'mail.custom_cron_secret_revealed',
        ]);
        self::assertCount(1, $revealAudits);
        self::assertStringNotContainsString($plainCronSecret, json_encode($revealAudits[0]->getMetadata(), JSON_THROW_ON_ERROR));

        // 6. ROLE_LEITUNG without Permission::FacilityManageMailSettings gets 403 on settings & reveal endpoint!
        $this->loginUserWithMfa($defaultLeitung);
        $this->client->request('GET', $facilityMailPath);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', $revealPath, [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 7. Delegated ROLE_LEITUNG (no MFA enrolled) can reveal with valid current password!
        $this->loginUserWithMfa($delegatedLeitung);
        $delegatedCrawler = $this->client->request('GET', $facilityMailPath);
        self::assertResponseIsSuccessful();
        $delegatedCsrf = (string) $delegatedCrawler->filter('[data-mail-cron-reveal-form]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            $revealPath,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $delegatedCsrf],
            json_encode(['current_password' => 'DelegatedPassword123!'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $delegatedJson */
        $delegatedJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($plainCronSecret, $delegatedJson['secret']);

        // 8. Verify NotificationsFieldEncryptionRotationParticipant rotates custom_cron_secret_encrypted & mail_outbox bodies!
        /** @var OutboundMailerPortInterface $mailer */
        $mailer = static::getContainer()->get(OutboundMailerPortInterface::class);
        $mailer->sendForScope(
            $facility->getId(),
            $carrier->getId(),
            null,
            new OutboundEmailMessage('rotate@example.org', 'Rotate', 'Rotate Subject', 'Rotate Plaintext', '<p>Rotate HTML</p>'),
        );

        $appSecret = static::getContainer()->getParameter('kernel.secret');
        self::assertIsString($appSecret);
        $oldCipher = new OpenSslSecretCipher($appSecret, 'rot-old-key', null);
        $newCipher = new OpenSslSecretCipher($appSecret, 'rot-new-key', 'rot-old-key');

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE mail_configurations SET custom_cron_secret_encrypted = :val WHERE scope_target_id = :id',
            ['val' => $oldCipher->encrypt($plainCronSecret), 'id' => $facility->getIdString()],
        );
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE mail_outbox SET body_text = :bt, body_html = :bh',
            ['bt' => $oldCipher->encrypt('Rotate Plaintext'), 'bh' => $oldCipher->encrypt('<p>Rotate HTML</p>')],
        );

        /** @var NotificationsFieldEncryptionRotationParticipant $participant */
        $participant = static::getContainer()->get(NotificationsFieldEncryptionRotationParticipant::class);
        $rotationSummary = $participant->rotateSecrets($newCipher, dryRun: false);
        self::assertGreaterThanOrEqual(3, $rotationSummary->rotatedCount);

        $strictNewCipher = new OpenSslSecretCipher($appSecret, 'rot-new-key', null);
        $rotatedCronSecret = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT custom_cron_secret_encrypted FROM mail_configurations WHERE scope_target_id = :id',
            ['id' => $facility->getIdString()],
        );
        self::assertSame($plainCronSecret, $strictNewCipher->decrypt($rotatedCronSecret));
    }

    private function seedMailConfig(
        MailScopeType $scopeType,
        ?string $scopeTargetId,
        string $fromEmail,
        int $rateLimitPerRun = 20,
        int $rateLimitPerHour = 60,
        int $rateLimitPerDay = 300,
        string $smtpPassword = 'secret-pass',
    ): MailConfigurationEntity {
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);

        $entity = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: $scopeType,
            scopeTargetId: $scopeTargetId,
            isActive: true,
            globalFallbackAllowed: false,
            driver: MailDriverType::Smtp,
            fromEmail: $fromEmail,
            fromName: 'Test Mailer',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.example.org',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: $fromEmail,
            ),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: $smtpPassword)),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: true,
            ),
            updatedByDisplayName: 'Test Seeder',
            now: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
            rateLimitPerRun: $rateLimitPerRun,
            rateLimitPerHour: $rateLimitPerHour,
            rateLimitPerDay: $rateLimitPerDay,
        );
        $repo->save($entity);

        return $entity;
    }
}
