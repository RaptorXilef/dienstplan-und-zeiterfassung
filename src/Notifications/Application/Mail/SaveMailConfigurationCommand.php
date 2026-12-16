<?php

declare(strict_types=1);

namespace App\Notifications\Application\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Notifications\Domain\Mail\MailTransportSettings;

final readonly class SaveMailConfigurationCommand
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public MailScopeType $scopeType,
        public ?string $scopeTargetId,
        public bool $isActive,
        public MailDriverType $driver,
        public string $fromEmail,
        public string $fromName,
        public ?string $replyToEmail,
        public MailTransportSettings $settings,
        public MailTriggerSettings $triggers,
        public ?string $newSmtpPassword = null,
        public bool $clearSmtpPassword = false,
        public ?string $newOauthClientSecret = null,
        public bool $clearOauthClientSecret = false,
        public ?string $newOauthRefreshToken = null,
        public bool $clearOauthRefreshToken = false,
        public ?string $newApiKey = null,
        public bool $clearApiKey = false,
    ) {
    }
}
