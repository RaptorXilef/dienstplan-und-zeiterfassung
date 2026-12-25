<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

enum MailOutboxStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Sent = 'sent';
    case Failed = 'failed';
}
