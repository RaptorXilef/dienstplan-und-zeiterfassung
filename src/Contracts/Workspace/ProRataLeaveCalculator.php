<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class ProRataLeaveCalculator
{
    public function calculate(
        float $fullAnnualLeaveDays,
        int $planningYear,
        ?string $entryDate = null,
        ?string $exitDate = null,
    ): ProRataLeaveResult {
        if (!is_finite($fullAnnualLeaveDays) || $fullAnnualLeaveDays < 0.0) {
            throw new \InvalidArgumentException('Voller Jahresurlaub muss eine nicht-negative Zahl sein.');
        }

        $normalizedEntry = $entryDate !== null && trim($entryDate) !== '' ? trim($entryDate) : null;
        $normalizedExit = $exitDate !== null && trim($exitDate) !== '' ? trim($exitDate) : null;

        if ($normalizedEntry !== null) {
            self::assertIsoDate($normalizedEntry, 'Eintrittsdatum');
        }
        if ($normalizedExit !== null) {
            self::assertIsoDate($normalizedExit, 'Austrittsdatum');
        }
        if ($normalizedEntry !== null && $normalizedExit !== null && $normalizedEntry > $normalizedExit) {
            throw new \InvalidArgumentException('Eintrittsdatum darf nicht nach dem Austrittsdatum liegen.');
        }

        $yearStart = sprintf('%04d-01-01', $planningYear);
        $yearEnd = sprintf('%04d-12-31', $planningYear);

        $effectiveStart = ($normalizedEntry !== null && $normalizedEntry > $yearStart) ? $normalizedEntry : $yearStart;
        $effectiveEnd = ($normalizedExit !== null && $normalizedExit < $yearEnd) ? $normalizedExit : $yearEnd;

        $employedMonths = 0;
        if ($effectiveStart <= $effectiveEnd) {
            for ($month = 1; $month <= 12; ++$month) {
                $monthStart = sprintf('%04d-%02d-01', $planningYear, $month);
                $monthDate = new \DateTimeImmutable($monthStart);
                $monthEnd = $monthDate->format('Y-m-t');

                if ($effectiveStart <= $monthStart && $effectiveEnd >= $monthEnd) {
                    ++$employedMonths;
                }
            }
        }

        $suggestedDays = round($fullAnnualLeaveDays * ($employedMonths / 12.0), 2);

        $legalHint = 'Zwoelftelung nach vollen Beschaeftigungsmonaten (TVoeD Sec. 26 / BUrlG Sec. 5). '
            .'Bitte gesetzliche/tarifliche Besonderheiten pruefen: 6-monatige Wartezeit, '
            .'Aufrundung ab 0,5 Tagen beim gesetzlichen Mindesturlaub sowie moeglicher Vollanspruch bei Austritt in der zweiten Jahreshaelfte.';

        return new ProRataLeaveResult(
            fullAnnualLeaveDays: round($fullAnnualLeaveDays, 2),
            planningYear: $planningYear,
            employedMonths: $employedMonths,
            suggestedDays: $suggestedDays,
            legalHint: $legalHint,
        );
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
