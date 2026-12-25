<?php

declare(strict_types=1);

namespace App\Support\Domain;

enum SupportTicketMessageAuthorSide: string
{
    case Reporter = 'reporter';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Reporter => 'Melder',
            self::Admin => 'Support',
        };
    }
}
