<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\PasswordResetAvailabilityInterface;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;

final readonly class DoctrinePasswordResetAvailability implements PasswordResetAvailabilityInterface
{
    public function __construct(
        private MailConfigurationRepositoryInterface $mailConfigurationRepository,
    ) {
    }

    public function isAnyActiveConfigAllowingPasswordReset(): bool
    {
        try {
            $globalConfig = $this->mailConfigurationRepository->findGlobalFallback();
            $globalFallbackAllowed = $globalConfig?->isGlobalFallbackAllowed() ?? false;

            foreach ($this->mailConfigurationRepository->findAllActive() as $config) {
                if ($config->getScopeType() === MailScopeType::GlobalFallback && !$globalFallbackAllowed) {
                    continue;
                }

                if ($config->getTriggerSettings()->isEnabled(MailTriggerType::PasswordReset)) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable) {
            return false;
        }
    }
}
