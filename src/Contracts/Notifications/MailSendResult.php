<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

final readonly class MailSendResult
{
    public function __construct(
        public bool $success,
        public ?MailScopeType $resolvedScope,
        public ?string $errorMessage = null,
        public bool $queued = false,
        public ?string $outboxId = null,
        public bool $disabled = false,
    ) {
    }

    public static function ok(MailScopeType $resolvedScope): self
    {
        return new self(
            success: true,
            resolvedScope: $resolvedScope,
            errorMessage: null,
            queued: false,
            outboxId: null,
        );
    }

    public static function queued(
        MailScopeType $resolvedScope,
        string $outboxId,
    ): self {
        return new self(
            success: true,
            resolvedScope: $resolvedScope,
            errorMessage: null,
            queued: true,
            outboxId: $outboxId,
        );
    }

    public static function failed(
        ?MailScopeType $resolvedScope,
        string $errorMessage,
    ): self {
        return new self(
            success: false,
            resolvedScope: $resolvedScope,
            errorMessage: $errorMessage,
        );
    }

    public static function disabled(string $reason): self
    {
        return new self(
            success: false,
            resolvedScope: null,
            errorMessage: $reason,
            disabled: true,
        );
    }
}
