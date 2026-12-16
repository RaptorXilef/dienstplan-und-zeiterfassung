<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

final readonly class MailConfigurationValidationResult
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        public array $errors,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
