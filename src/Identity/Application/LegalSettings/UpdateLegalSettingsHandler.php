<?php

declare(strict_types=1);

namespace App\Identity\Application\LegalSettings;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\LegalSettingsRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\LegalSettingsEntity;
use App\SharedKernel\Domain\ClockInterface;

final readonly class UpdateLegalSettingsHandler
{
    public function __construct(
        private LegalSettingsRepositoryInterface $settingsRepository,
        private SecurityAuditLogger $auditLogger,
        private ClockInterface $clock,
    ) {
    }

    public function handle(UpdateLegalSettingsCommand $command): LegalSettingsEntity
    {
        $trimmedEmail = trim($command->contactEmail);
        if ($trimmedEmail !== '' && filter_var($trimmedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Bitte geben Sie eine gueltige Kontakt-E-Mail-Adresse ein.');
        }

        $settings = $this->settingsRepository->get();
        $settings->update(
            organizationName: $command->organizationName,
            streetAddress: $command->streetAddress,
            postalCodeCity: $command->postalCodeCity,
            country: $command->country,
            authorizedRepresentative: $command->authorizedRepresentative,
            contactEmail: $trimmedEmail,
            contactPhone: $command->contactPhone,
            registryInfo: $command->registryInfo,
            dataProtectionOfficerContact: $command->dataProtectionOfficerContact,
            hostingProviderName: $command->hostingProviderName,
            hostingProviderDetails: $command->hostingProviderDetails,
            retentionWorkTimeNote: $command->retentionWorkTimeNote,
            additionalImpressumNote: $command->additionalImpressumNote,
            additionalPrivacyNote: $command->additionalPrivacyNote,
            updatedAt: $this->clock->now(),
        );

        $this->settingsRepository->save($settings);

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::LegalSettingsUpdated,
            targetType: 'legal_settings',
            targetId: LegalSettingsEntity::SINGLETON_ID,
            metadata: [
                'operator_configured' => $settings->isOperatorConfigured(),
                'has_dpo_contact' => $settings->getDataProtectionOfficerContact() !== null,
                'hosting_provider_name' => $settings->getHostingProviderName(),
            ],
        );

        return $settings;
    }
}
