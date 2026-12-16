<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishWeekSchedule;

final readonly class PublishWeekScheduleResult
{
    public function __construct(
        public int $weekNumber,
        public int $year,
        public int $notificationsCreated,
        public int $emailsDelivered,
        public int $recipientCount,
    ) {
    }

    public function summaryMessage(): string
    {
        return sprintf(
            'Dienstplan KW %d veroeffentlicht: %d Benachrichtigungen (Glocke), %d E-Mails zugestellt.',
            $this->weekNumber,
            $this->notificationsCreated,
            $this->emailsDelivered,
        );
    }
}
