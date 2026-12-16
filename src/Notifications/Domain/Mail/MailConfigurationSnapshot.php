<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;

final readonly class MailConfigurationSnapshot
{
    public function __construct(
        public MailScopeType $scopeType,
        public ?string $scopeTargetId,
        public bool $isActive,
        public bool $globalFallbackAllowed,
        public MailDriverType $driver,
        public string $fromEmail,
        public string $fromName,
        public ?string $replyToEmail,
        public MailTransportSettings $settings,
        public MailTriggerSettings $triggers,
    ) {
    }
}
