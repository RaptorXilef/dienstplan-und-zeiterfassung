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
        public bool $alreadyPublishedNoChanges = false,
        public bool $wasRepublish = false,
        public int $changedEmployeeCount = 0,
    ) {
    }

    public function summaryMessage(): string
    {
        if ($this->alreadyPublishedNoChanges) {
            return sprintf(
                'Aktueller Stand fuer KW %d/%d ist bereits freigegeben (keine unveroeffentlichten Aenderungen).',
                $this->weekNumber,
                $this->year,
            );
        }

        if ($this->wasRepublish) {
            return sprintf(
                'Aenderungen fuer KW %d/%d freigegeben: %d Benachrichtigungen (Glocke), %d E-Mails zum Versand eingereiht.',
                $this->weekNumber,
                $this->year,
                $this->notificationsCreated,
                $this->emailsDelivered,
            );
        }

        return sprintf(
            'Dienstplan KW %d/%d freigegeben: %d Benachrichtigungen (Glocke), %d E-Mails zum Versand eingereiht.',
            $this->weekNumber,
            $this->year,
            $this->notificationsCreated,
            $this->emailsDelivered,
        );
    }
}
