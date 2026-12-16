<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

final readonly class MailSendResult
{
    public function __construct(
        public bool $success,
        public ?MailDriverType $driverUsed,
        public ?MailScopeType $resolvedScope,
        public ?string $errorMessage = null,
    ) {
    }

    public static function ok(MailDriverType $driverUsed, MailScopeType $resolvedScope): self
    {
        return new self(
            success: true,
            driverUsed: $driverUsed,
            resolvedScope: $resolvedScope,
            errorMessage: null,
        );
    }

    public static function failed(
        ?MailDriverType $driverUsed,
        ?MailScopeType $resolvedScope,
        string $errorMessage,
    ): self {
        return new self(
            success: false,
            driverUsed: $driverUsed,
            resolvedScope: $resolvedScope,
            errorMessage: $errorMessage,
        );
    }

    public static function disabled(string $reason): self
    {
        return new self(
            success: false,
            driverUsed: null,
            resolvedScope: null,
            errorMessage: $reason,
        );
    }
}
