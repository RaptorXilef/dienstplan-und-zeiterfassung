<?php

declare(strict_types=1);

namespace App\Notifications\Application\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailSendResult;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\MailOutboxRepositoryInterface;
use App\Notifications\Domain\Mail\MailConfigurationValidationResult;
use App\Notifications\Domain\Mail\MailConfigurationValidator;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Mail\OutboundMailerService;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class MailConfigurationService
{
    public function __construct(
        private MailConfigurationRepositoryInterface $repository,
        private MailOutboxRepositoryInterface $outboxRepository,
        private MailConfigurationValidator $validator,
        private MailCredentialsCodec $credentialsCodec,
        private SecretEncryptorInterface $secretEncryptor,
        private OutboundMailerService $outboundMailer,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private SecurityAuditRecorderInterface $auditRecorder,
    ) {
    }

    public function saveConfiguration(SaveMailConfigurationCommand $command): MailConfigurationValidationResult
    {
        $scopeKey = MailScopeType::buildScopeKey($command->scopeType, $command->scopeTargetId);
        $existing = $this->repository->findByScopeKey($scopeKey);

        $existingSecrets = $existing !== null
            ? $this->credentialsCodec->decrypt($existing->getEncryptedSecretsJson())
            : MailSecretCredentials::empty();

        $mergedSecrets = $existingSecrets->mergeWithInput(
            newSmtpPassword: $command->newSmtpPassword,
            clearSmtpPassword: $command->clearSmtpPassword,
            newOauthClientSecret: $command->newOauthClientSecret,
            clearOauthClientSecret: $command->clearOauthClientSecret,
            newOauthRefreshToken: $command->newOauthRefreshToken,
            clearOauthRefreshToken: $command->clearOauthRefreshToken,
            newApiKey: $command->newApiKey,
            clearApiKey: $command->clearApiKey,
        );

        $validation = $this->validator->validate(
            driver: $command->driver,
            fromEmail: $command->fromEmail,
            fromName: $command->fromName,
            replyToEmail: $command->replyToEmail,
            settings: $command->settings,
            secrets: $mergedSecrets,
        );

        $isGlobalScope = $command->scopeType === MailScopeType::GlobalFallback;
        $trimmedNewCronSecret = $command->newCustomCronSecret !== null ? trim($command->newCustomCronSecret) : '';
        $hasExistingCronSecret = !$isGlobalScope && $existing !== null && $existing->hasCustomCronSecret();
        $willHaveCustomCronSecret = !$isGlobalScope && (
            $trimmedNewCronSecret !== ''
            || ($hasExistingCronSecret && !$command->clearCustomCronSecret)
        );
        $effectiveCustomCronEnabled = !$isGlobalScope && $command->customCronEnabled && $willHaveCustomCronSecret;

        $cronAndLimitErrors = $this->validator->validateRateLimitsAndCustomCron(
            scopeType: $command->scopeType,
            rateLimitPerRun: $command->rateLimitPerRun,
            rateLimitPerHour: $command->rateLimitPerHour,
            rateLimitPerDay: $command->rateLimitPerDay,
            customCronEnabled: !$isGlobalScope && $command->customCronEnabled,
            newCustomCronSecret: $trimmedNewCronSecret !== '' ? $trimmedNewCronSecret : null,
            hasEffectiveCustomCronSecret: $willHaveCustomCronSecret,
        );

        $allErrors = [...$validation->errors, ...$cronAndLimitErrors];
        if ($allErrors !== []) {
            return new MailConfigurationValidationResult($allErrors);
        }

        $encryptedSecretsJson = $this->credentialsCodec->encrypt($mergedSecrets);
        $now = $this->clock->now();

        $previousCustomCronEnabled = $existing?->isCustomCronEnabled() ?? false;
        $customCronSecretChanged = false;
        $customCronSecretEncrypted = $existing?->getCustomCronSecretEncrypted();

        if ($isGlobalScope) {
            $customCronSecretEncrypted = null;
        } elseif ($trimmedNewCronSecret !== '') {
            $customCronSecretEncrypted = $this->secretEncryptor->encrypt($trimmedNewCronSecret);
            $customCronSecretChanged = true;
        } elseif ($command->clearCustomCronSecret && $hasExistingCronSecret) {
            $customCronSecretEncrypted = null;
            $customCronSecretChanged = true;
        }

        if ($existing === null) {
            $entity = new MailConfigurationEntity(
                id: $this->idGenerator->generateUuidV7(),
                scopeType: $command->scopeType,
                scopeTargetId: $command->scopeTargetId,
                isActive: $command->isActive,
                globalFallbackAllowed: false,
                driver: $command->driver,
                fromEmail: $command->fromEmail,
                fromName: $command->fromName,
                replyToEmail: $command->replyToEmail,
                settings: $command->settings,
                encryptedSecretsJson: $encryptedSecretsJson,
                triggers: $command->triggers,
                updatedByDisplayName: $command->actor->getDisplayName(),
                now: $now,
                rateLimitPerRun: $command->rateLimitPerRun,
                rateLimitPerHour: $command->rateLimitPerHour,
                rateLimitPerDay: $command->rateLimitPerDay,
                customCronEnabled: $effectiveCustomCronEnabled,
                customCronSecretEncrypted: $customCronSecretEncrypted,
            );
        } else {
            $entity = $existing;
            $entity->updateConfiguration(
                isActive: $command->isActive,
                driver: $command->driver,
                fromEmail: $command->fromEmail,
                fromName: $command->fromName,
                replyToEmail: $command->replyToEmail,
                settings: $command->settings,
                encryptedSecretsJson: $encryptedSecretsJson,
                triggers: $command->triggers,
                updatedByDisplayName: $command->actor->getDisplayName(),
                now: $now,
                rateLimitPerRun: $command->rateLimitPerRun,
                rateLimitPerHour: $command->rateLimitPerHour,
                rateLimitPerDay: $command->rateLimitPerDay,
                customCronEnabled: $effectiveCustomCronEnabled,
                customCronSecretEncrypted: $customCronSecretEncrypted,
                updateCustomCronSecret: $customCronSecretChanged || $isGlobalScope,
            );
        }

        $this->repository->save($entity);

        $this->auditRecorder->recordAuditEvent(
            actor: $command->actor,
            action: 'mail.config_updated',
            targetType: 'mail_configuration',
            targetId: $scopeKey,
            metadata: [
                'scope_type' => $command->scopeType->value,
                'driver' => $command->driver->value,
                'is_active' => $command->isActive,
                'from_email' => trim($command->fromEmail),
                'triggers' => $command->triggers->toArray(),
                'rate_limit_per_run' => $entity->getRateLimitPerRun(),
                'rate_limit_per_hour' => $entity->getRateLimitPerHour(),
                'rate_limit_per_day' => $entity->getRateLimitPerDay(),
                'custom_cron_enabled' => $entity->isCustomCronEnabled(),
            ],
        );

        if (!$isGlobalScope && $previousCustomCronEnabled !== $entity->isCustomCronEnabled()) {
            $this->auditRecorder->recordAuditEvent(
                actor: $command->actor,
                action: 'mail.custom_cron_toggled',
                targetType: 'mail_configuration',
                targetId: $scopeKey,
                metadata: [
                    'scope_type' => $command->scopeType->value,
                    'custom_cron_enabled' => $entity->isCustomCronEnabled(),
                ],
            );
        }

        if ($customCronSecretChanged) {
            $this->auditRecorder->recordAuditEvent(
                actor: $command->actor,
                action: 'mail.custom_cron_secret_rotated',
                targetType: 'mail_configuration',
                targetId: $scopeKey,
                metadata: [
                    'scope_type' => $command->scopeType->value,
                    'action' => $customCronSecretEncrypted !== null ? 'set' : 'cleared',
                ],
            );
        }

        return new MailConfigurationValidationResult([]);
    }

    public function toggleGlobalFallback(
        AuthenticatedActorInterface $actor,
        bool $allowed,
    ): void {
        $now = $this->clock->now();
        $existing = $this->repository->findGlobalFallback();

        if ($existing === null) {
            $entity = new MailConfigurationEntity(
                id: $this->idGenerator->generateUuidV7(),
                scopeType: MailScopeType::GlobalFallback,
                scopeTargetId: null,
                isActive: false,
                globalFallbackAllowed: $allowed,
                driver: MailDriverType::Smtp,
                fromEmail: '',
                fromName: '',
                replyToEmail: null,
                settings: new MailTransportSettings(),
                encryptedSecretsJson: null,
                triggers: MailTriggerSettings::allDisabled(),
                updatedByDisplayName: $actor->getDisplayName(),
                now: $now,
            );
            $this->repository->save($entity);
        } else {
            $existing->updateGlobalFallbackAllowed($allowed, $actor->getDisplayName(), $now);
            $this->repository->save($existing);
        }

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'mail.global_fallback_toggled',
            targetType: 'mail_configuration',
            targetId: MailScopeType::buildScopeKey(MailScopeType::GlobalFallback),
            metadata: [
                'global_fallback_allowed' => $allowed,
            ],
        );
    }

    public function resetConfiguration(
        AuthenticatedActorInterface $actor,
        MailScopeType $scopeType,
        ?string $scopeTargetId,
    ): bool {
        $scopeKey = MailScopeType::buildScopeKey($scopeType, $scopeTargetId);
        $existing = $this->repository->findByScopeKey($scopeKey);

        if ($existing === null) {
            return false;
        }

        $this->outboxRepository->failPendingForConfig(
            $existing->getId(),
            'E-Mail-Konfiguration wurde zurueckgesetzt.',
        );

        if ($scopeType === MailScopeType::GlobalFallback && $existing->isGlobalFallbackAllowed()) {
            // Preserve the SuperAdmin's explicit "globalFallbackAllowed = true" policy while wiping credentials
            $existing->updateConfiguration(
                isActive: false,
                driver: MailDriverType::Smtp,
                fromEmail: '',
                fromName: '',
                replyToEmail: null,
                settings: new MailTransportSettings(),
                encryptedSecretsJson: null,
                triggers: MailTriggerSettings::allDisabled(),
                updatedByDisplayName: $actor->getDisplayName(),
                now: $this->clock->now(),
                rateLimitPerRun: MailConfigurationEntity::DEFAULT_RATE_LIMIT_PER_RUN,
                rateLimitPerHour: MailConfigurationEntity::DEFAULT_RATE_LIMIT_PER_HOUR,
                rateLimitPerDay: MailConfigurationEntity::DEFAULT_RATE_LIMIT_PER_DAY,
                customCronEnabled: false,
                customCronSecretEncrypted: null,
                updateCustomCronSecret: true,
            );
            $this->repository->save($existing);
        } else {
            $this->repository->delete($existing);
        }

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'mail.config_deleted',
            targetType: 'mail_configuration',
            targetId: $scopeKey,
            metadata: [
                'scope_type' => $scopeType->value,
            ],
        );

        return true;
    }

    public function sendTestMail(
        AuthenticatedActorInterface $actor,
        MailScopeType $scopeType,
        ?string $scopeTargetId,
        string $recipientEmail,
        string $scopeDisplayLabel,
    ): MailSendResult {
        $trimmedRecipient = trim($recipientEmail);
        if ($trimmedRecipient === '' || filter_var($trimmedRecipient, FILTER_VALIDATE_EMAIL) === false) {
            return MailSendResult::failed(null, $scopeType, 'Bitte geben Sie eine gueltige Test-Empfaenger-Adresse an.');
        }

        $scopeKey = MailScopeType::buildScopeKey($scopeType, $scopeTargetId);
        $entity = $this->repository->findByScopeKey($scopeKey);

        if ($entity === null || trim($entity->getFromEmail()) === '') {
            return MailSendResult::failed(null, $scopeType, 'Bitte speichern Sie zuerst eine vollstaendige E-Mail-Konfiguration, bevor Sie eine Test-Mail senden.');
        }

        $now = $this->clock->now();
        $message = new OutboundEmailMessage(
            toEmail: $trimmedRecipient,
            toName: $actor->getDisplayName(),
            subject: sprintf('[Test] E-Mail-Verbindungstest (%s) - Dienstplan & Zeiterfassung', $scopeDisplayLabel),
            textBody: sprintf(
                "Hallo %s,\n\ndies ist eine automatisch erzeugte Test-E-Mail aus Dienstplan & Zeiterfassung.\n\nEbene: %s\nTreiber: %s\nZeitpunkt (UTC): %s\n\nDie ausgehende E-Mail-Konfiguration funktioniert.",
                $actor->getDisplayName(),
                $scopeDisplayLabel,
                $entity->getDriver()->label(),
                $now->format('Y-m-d H:i:s'),
            ),
            htmlBody: sprintf(
                '<p>Hallo %s,</p><p>dies ist eine automatisch erzeugte Test-E-Mail aus <strong>Dienstplan &amp; Zeiterfassung</strong>.</p><ul><li><strong>Ebene:</strong> %s</li><li><strong>Treiber:</strong> %s</li><li><strong>Zeitpunkt (UTC):</strong> %s</li></ul><p>Die ausgehende E-Mail-Konfiguration funktioniert.</p>',
                htmlspecialchars($actor->getDisplayName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($scopeDisplayLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($entity->getDriver()->label(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($now->format('Y-m-d H:i:s'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ),
        );

        $result = $this->outboundMailer->sendWithEntity($entity, $message);

        $entity->recordTestResult(
            succeeded: $result->success,
            sanitizedError: $result->errorMessage,
            now: $now,
        );
        $this->repository->save($entity);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'mail.config_test_sent',
            targetType: 'mail_configuration',
            targetId: $scopeKey,
            metadata: [
                'scope_type' => $scopeType->value,
                'driver' => $entity->getDriver()->value,
                'recipient_email' => $trimmedRecipient,
                'succeeded' => $result->success,
                'error' => $result->errorMessage,
            ],
        );

        return $result;
    }

    /**
     * @return array{smtpPassword: bool, oauthClientSecret: bool, oauthRefreshToken: bool, apiKey: bool}
     */
    public function getStoredSecretPresence(?MailConfigurationEntity $entity): array
    {
        if ($entity === null || $entity->getEncryptedSecretsJson() === null) {
            return MailSecretCredentials::empty()->presenceFlags();
        }

        try {
            return $this->credentialsCodec->decrypt($entity->getEncryptedSecretsJson())->presenceFlags();
        } catch (\Throwable) {
            return MailSecretCredentials::empty()->presenceFlags();
        }
    }

    public function revealCustomCronSecret(
        AuthenticatedActorInterface $actor,
        MailConfigurationEntity $entity,
        string $stepUpMethod,
    ): string {
        $encrypted = $entity->getCustomCronSecretEncrypted();
        if ($entity->getScopeType() === MailScopeType::GlobalFallback || $encrypted === null || $encrypted === '') {
            throw new \RuntimeException('Fuer diese Ebene ist kein eigenes Cron-Geheimnis gespeichert.');
        }

        $plaintext = $this->secretEncryptor->decrypt($encrypted);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'mail.custom_cron_secret_revealed',
            targetType: 'mail_configuration',
            targetId: $entity->getScopeKey(),
            metadata: [
                'scope_type' => $entity->getScopeType()->value,
                'step_up_method' => $stepUpMethod,
            ],
        );

        return $plaintext;
    }

    /**
     * @return array{pending: int, sentLast24Hours: int, failed: int}
     */
    public function getOutboxStatusForConfig(?MailConfigurationEntity $entity): array
    {
        if ($entity === null) {
            return [
                'pending' => 0,
                'sentLast24Hours' => 0,
                'failed' => 0,
            ];
        }

        $since24Hours = $this->clock->now()->modify('-24 hours');

        return $this->outboxRepository->getStatusCountsForConfig($entity->getId(), $since24Hours);
    }
}
