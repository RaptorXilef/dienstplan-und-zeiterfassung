<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\EffectiveMailConfigStatus;
use App\Contracts\Notifications\FictionalEmailAccountLookupInterface;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailSendResult;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\MailOutboxRepositoryInterface;
use App\Notifications\Domain\Mail\FictionalEmailGuard;
use App\Notifications\Domain\Mail\MailConfigurationResolver;
use App\Notifications\Domain\Mail\SecretSanitizer;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use Psr\Log\LoggerInterface;

final readonly class OutboundMailerService implements OutboundMailerPortInterface
{
    public function __construct(
        private MailConfigurationRepositoryInterface $repository,
        private MailOutboxRepositoryInterface $outboxRepository,
        private MailConfigurationResolver $resolver,
        private MailCredentialsCodec $credentialsCodec,
        private MailTransportFactory $transportFactory,
        private FictionalEmailGuard $fictionalEmailGuard,
        private SecretSanitizer $sanitizer,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ?FictionalEmailAccountLookupInterface $fictionalEmailAccountLookup = null,
    ) {
    }

    public function sendForScope(
        ?FacilityId $facilityId,
        ?CarrierId $carrierId,
        ?MailTriggerType $trigger,
        OutboundEmailMessage $message,
        bool $isSystemLevelMail = false,
        MailOutboxPriority $priority = MailOutboxPriority::Normal,
    ): MailSendResult {
        $effectiveCarrierId = $this->resolveCarrierId($facilityId, $carrierId);

        $carrierSummary = $effectiveCarrierId !== null
            ? $this->carrierDirectory->findById($effectiveCarrierId)
            : null;

        if ($this->isFictionalRecipient(
            email: $message->toEmail,
            carrierShortCode: $carrierSummary?->shortCode,
            carrierLoginDomainSuffix: $carrierSummary?->loginDomainSuffix,
        )) {
            return MailSendResult::disabled('Empfaengeradresse ist als fiktive Login-Adresse ohne E-Mail-Versand markiert oder nicht zustellbar und wurde uebersprungen.');
        }

        $resolvedEntity = $this->resolveActiveEntity(
            facilityId: $facilityId,
            carrierId: $effectiveCarrierId,
            isSystemLevelMail: $isSystemLevelMail,
        );
        if ($resolvedEntity === null) {
            return MailSendResult::disabled('Fuer diesen Bereich ist kein aktiver E-Mail-Ausgang konfiguriert.');
        }

        if ($trigger !== null && !$resolvedEntity->getTriggerSettings()->isEnabled($trigger)) {
            return MailSendResult::disabled(sprintf('Der E-Mail-Ausloeser "%s" ist in der aktiven Konfiguration deaktiviert.', $trigger->value));
        }

        $now = $this->clock->now();
        $outboxId = $this->idGenerator->generateUuidV7();

        $outboxEntry = new MailOutboxEntity(
            id: $outboxId,
            mailConfigId: $resolvedEntity->getId(),
            scopeType: $resolvedEntity->getScopeType(),
            scopeTargetId: $resolvedEntity->getScopeTargetId(),
            recipientEmail: $message->toEmail,
            recipientName: $message->toName,
            replyToEmail: $message->replyTo ?? $resolvedEntity->getReplyToEmail(),
            subject: $message->subject,
            bodyText: $message->textBody,
            bodyHtml: $message->htmlBody,
            priority: $priority,
            now: $now,
        );

        $this->outboxRepository->save($outboxEntry);

        return MailSendResult::queued(
            driverUsed: $resolvedEntity->getDriver(),
            resolvedScope: $resolvedEntity->getScopeType(),
            outboxId: $outboxId,
        );
    }

    public function isTriggerEnabledForScope(
        ?FacilityId $facilityId,
        ?CarrierId $carrierId,
        MailTriggerType $trigger,
        bool $isSystemLevelMail = false,
    ): bool {
        $status = $this->resolveEffectiveStatus($facilityId, $carrierId, $isSystemLevelMail);

        return $status->enabled && $status->triggers->isEnabled($trigger);
    }

    public function resolveEffectiveStatus(
        ?FacilityId $facilityId,
        ?CarrierId $carrierId,
        bool $isSystemLevelMail = false,
    ): EffectiveMailConfigStatus {
        $effectiveCarrierId = $this->resolveCarrierId($facilityId, $carrierId);
        $effectiveSystemLevel = $isSystemLevelMail || ($facilityId === null && $effectiveCarrierId === null);

        $facilityEntity = $facilityId !== null ? $this->repository->findByFacilityId($facilityId) : null;
        $carrierEntity = $effectiveCarrierId !== null ? $this->repository->findByCarrierId($effectiveCarrierId) : null;
        $globalEntity = $this->repository->findGlobalFallback();
        $globalFallbackAllowed = $globalEntity?->isGlobalFallbackAllowed() ?? false;

        $carrierSummary = $effectiveCarrierId !== null
            ? $this->carrierDirectory->findById($effectiveCarrierId)
            : null;
        $facilitySummary = ($effectiveCarrierId === null && $facilityId !== null)
            ? $this->facilityDirectory->findSummaryById($facilityId)
            : null;

        $tenantFallbackAllowed = $effectiveCarrierId !== null
            ? ($carrierSummary !== null && $carrierSummary->allowSystemMailFallback)
            : ($facilitySummary !== null && $facilitySummary->allowSystemMailFallback);

        return $this->resolver->resolveStatus(
            facilityConfig: $facilityEntity?->toSnapshot(),
            carrierConfig: $carrierEntity?->toSnapshot(),
            globalConfig: $globalEntity?->toSnapshot(),
            globalFallbackAllowed: $globalFallbackAllowed,
            carrierName: $carrierSummary?->name,
            tenantFallbackAllowed: $tenantFallbackAllowed,
            isSystemLevelMail: $effectiveSystemLevel,
        );
    }

    public function sendWithEntity(
        MailConfigurationEntity $entity,
        OutboundEmailMessage $message,
    ): MailSendResult {
        $carrierSummary = null;
        if ($entity->getScopeType() === MailScopeType::Carrier && $entity->getScopeTargetId() !== null) {
            $carrierSummary = $this->carrierDirectory->findById(CarrierId::fromString($entity->getScopeTargetId()));
        } elseif ($entity->getScopeType() === MailScopeType::Facility && $entity->getScopeTargetId() !== null) {
            $facilityCarrierId = $this->facilityDirectory->findSummaryById(FacilityId::fromString($entity->getScopeTargetId()))?->carrierId;
            if ($facilityCarrierId !== null) {
                $carrierSummary = $this->carrierDirectory->findById($facilityCarrierId);
            }
        }

        if ($this->isFictionalRecipient(
            email: $message->toEmail,
            carrierShortCode: $carrierSummary?->shortCode,
            carrierLoginDomainSuffix: $carrierSummary?->loginDomainSuffix,
        )) {
            return MailSendResult::disabled('Empfaengeradresse ist als fiktive Login-Adresse ohne E-Mail-Versand markiert oder nicht zustellbar und wurde uebersprungen.');
        }

        $secretsToScrub = [];

        try {
            $secrets = $this->credentialsCodec->decrypt($entity->getEncryptedSecretsJson());
            $secretsToScrub = $secrets->nonEmptySecretValues();
            $snapshot = $entity->toSnapshot();
            $sender = $this->transportFactory->getSender($snapshot->driver);
            $sender->send($snapshot, $secrets, $message);

            return MailSendResult::ok($snapshot->driver, $snapshot->scopeType);
        } catch (\Throwable $exception) {
            $safeError = $this->sanitizer->sanitizeErrorMessage($exception->getMessage(), $secretsToScrub);

            $this->logger->warning('Outbound email delivery failed.', [
                'scope_type' => $entity->getScopeType()->value,
                'driver' => $entity->getDriver()->value,
                'error' => $safeError,
            ]);

            return MailSendResult::failed($entity->getDriver(), $entity->getScopeType(), $safeError);
        }
    }

    private function isFictionalRecipient(
        string $email,
        ?string $carrierShortCode,
        ?string $carrierLoginDomainSuffix,
    ): bool {
        if ($this->fictionalEmailAccountLookup?->isEmailMarkedFictional($email) === true) {
            return true;
        }

        return $this->fictionalEmailGuard->isFictionalOrNonRoutable(
            email: $email,
            carrierShortCode: $carrierShortCode,
            carrierLoginDomainSuffix: $carrierLoginDomainSuffix,
        );
    }

    private function resolveCarrierId(?FacilityId $facilityId, ?CarrierId $carrierId): ?CarrierId
    {
        if ($carrierId !== null) {
            return $carrierId;
        }

        if ($facilityId === null) {
            return null;
        }

        return $this->facilityDirectory->findSummaryById($facilityId)?->carrierId;
    }

    private function resolveActiveEntity(
        ?FacilityId $facilityId,
        ?CarrierId $carrierId,
        bool $isSystemLevelMail = false,
    ): ?MailConfigurationEntity {
        $effectiveSystemLevel = $isSystemLevelMail || ($facilityId === null && $carrierId === null);

        $facilityEntity = $facilityId !== null ? $this->repository->findByFacilityId($facilityId) : null;
        $carrierEntity = $carrierId !== null ? $this->repository->findByCarrierId($carrierId) : null;
        $globalEntity = $this->repository->findGlobalFallback();
        $globalFallbackAllowed = $globalEntity?->isGlobalFallbackAllowed() ?? false;

        $tenantFallbackAllowed = false;
        if (!$effectiveSystemLevel) {
            if ($carrierId !== null) {
                $carrierSummary = $this->carrierDirectory->findById($carrierId);
                $tenantFallbackAllowed = $carrierSummary !== null && $carrierSummary->allowSystemMailFallback;
            } elseif ($facilityId !== null) {
                $facilitySummary = $this->facilityDirectory->findSummaryById($facilityId);
                $tenantFallbackAllowed = $facilitySummary !== null && $facilitySummary->allowSystemMailFallback;
            }
        }

        $resolvedSnapshot = $this->resolver->resolve(
            facilityConfig: $facilityEntity?->toSnapshot(),
            carrierConfig: $carrierEntity?->toSnapshot(),
            globalConfig: $globalEntity?->toSnapshot(),
            globalFallbackAllowed: $globalFallbackAllowed,
            tenantFallbackAllowed: $tenantFallbackAllowed,
            isSystemLevelMail: $effectiveSystemLevel,
        );

        if ($resolvedSnapshot === null) {
            return null;
        }

        return match ($resolvedSnapshot->scopeType) {
            MailScopeType::Facility => $facilityEntity,
            MailScopeType::Carrier => $carrierEntity,
            MailScopeType::GlobalFallback => $globalEntity,
        };
    }
}
