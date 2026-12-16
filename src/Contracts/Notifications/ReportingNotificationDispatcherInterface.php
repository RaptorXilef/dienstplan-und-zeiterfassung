<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

interface ReportingNotificationDispatcherInterface extends NotificationDispatcherInterface
{
    public function dispatchWithReport(NotificationDispatchItem ...$items): NotificationDispatchReport;
}
