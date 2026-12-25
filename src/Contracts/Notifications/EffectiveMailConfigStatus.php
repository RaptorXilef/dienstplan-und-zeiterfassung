<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

final readonly class EffectiveMailConfigStatus
{
    public function __construct(
        public bool $enabled,
        public ?MailScopeType $effectiveScope,
        public ?MailDriverType $driver,
        public ?string $fromEmail,
        public MailTriggerSettings $triggers,
        public bool $globalFallbackAllowed,
        public ?string $sourceLabel = null,
        public bool $tenantFallbackAllowed = false,
    ) {
    }
}
