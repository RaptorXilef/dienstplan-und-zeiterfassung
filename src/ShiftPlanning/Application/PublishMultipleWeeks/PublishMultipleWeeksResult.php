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
        public bool $isFileZipMode = false,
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

        if ($this->isFileZipMode) {
            return sprintf(
                '%d Woche(n) im Datei-/ZIP-Modus freigegeben (%s). Bitte laden Sie die aktualisierte .zip-Arbeitsdatei herunter.',
                count($this->publishedWeeks),
                $formattedWeeks,
            );
        }

        $message = sprintf(
            '%d Woche(n) freigegeben (%s): %d gebuendelte Benachrichtigung(en) (Glocke), %d gebuendelte E-Mail(s) zugestellt.',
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
