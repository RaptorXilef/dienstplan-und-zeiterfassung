<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class InactivePeriodRecord
{
    public ?string $note;

    public function __construct(
        public InactivePeriodType $type,
        public string $fromDate,
        public string $toDate,
        ?string $note = null,
    ) {
        self::assertIsoDate($fromDate, 'Ruhende Phase Startdatum');
        self::assertIsoDate($toDate, 'Ruhende Phase Enddatum');

        if ($fromDate > $toDate) {
            throw new \InvalidArgumentException(sprintf('Startdatum (%s) einer ruhenden Phase darf nicht nach dem Enddatum (%s) liegen.', $fromDate, $toDate));
        }

        $trimmedNote = $note !== null ? trim($note) : null;
        if ($trimmedNote === '') {
            $trimmedNote = null;
        }
        if ($trimmedNote !== null && mb_strlen($trimmedNote) > 160) {
            throw new \InvalidArgumentException('Notiz fuer ruhende Phase darf maximal 160 Zeichen lang sein.');
        }

        $this->note = $trimmedNote;
    }

    public function coversDate(string $isoDate): bool
    {
        return $isoDate >= $this->fromDate && $isoDate <= $this->toDate;
    }

    private static function assertIsoDate(string $date, string $label): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \InvalidArgumentException(sprintf('%s muss im Format JJJJ-MM-TT angegeben werden.', $label));
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException(sprintf('%s "%s" ist kein gueltiges Kalenderdatum.', $label, $date));
        }
    }
}
