<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishMultipleWeeks;

use App\SharedKernel\Domain\IsoWeek;

final readonly class PublishMultipleWeeksResult
{
    /**
     * @param list<IsoWeek> $publishedWeeks
     * @param list<IsoWeek> $skippedWeeks
     */
    public function __construct(
        public array $publishedWeeks,
        public array $skippedWeeks,
        public int $notificationsCreated,
        public int $emailsDelivered,
        public int $recipientCount,
    ) {
    }

    public function publishedCount(): int
    {
        return count($this->publishedWeeks);
    }

    public function summaryMessage(): string
    {
        if ($this->publishedWeeks === []) {
            return 'Keine offenen Wochen zum Freigeben gefunden (alle ausgewaehlten Wochen sind leer oder bereits aktuell freigegeben).';
        }

        $weekLabels = array_map(
            static fn (IsoWeek $week): string => sprintf('KW %02d/%d', $week->week, $week->year),
            $this->publishedWeeks,
        );
        $formattedWeeks = implode(', ', $weekLabels);

        $message = sprintf(
            '%d Woche(n) freigegeben (%s): %d gebuendelte Benachrichtigung(en) (Glocke), %d gebuendelte E-Mail(s) zum Versand eingereiht.',
            count($this->publishedWeeks),
            $formattedWeeks,
            $this->notificationsCreated,
            $this->emailsDelivered,
        );

        if ($this->skippedWeeks !== []) {
            $message .= sprintf(' %d bereits aktuelle oder leere Woche(n) uebersprungen.', count($this->skippedWeeks));
        }

        return $message;
    }
}
