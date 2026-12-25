<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

enum MailOutboxPriority: int
{
    case High = 100;
    case Normal = 50;
    case Low = 10;
}
