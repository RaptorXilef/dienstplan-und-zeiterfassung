<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

final readonly class OutboundEmailMessage
{
    public function __construct(
        public string $toEmail,
        public ?string $toName,
        public string $subject,
        public string $textBody,
        public ?string $htmlBody = null,
        public ?string $replyTo = null,
    ) {
    }
}
