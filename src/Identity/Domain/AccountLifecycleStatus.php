<?php

declare(strict_types=1);

namespace App\Identity\Domain;

enum AccountLifecycleStatus: string
{
    case Active = 'active';
    case ScheduledExit = 'scheduled_exit';
    case Locked = 'locked';
    case Anonymized = 'anonymized';
}
