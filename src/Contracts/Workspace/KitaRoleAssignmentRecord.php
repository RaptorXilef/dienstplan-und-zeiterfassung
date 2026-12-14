<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class KitaRoleAssignmentRecord
{
    public ?string $validUntil;

    public function __construct(
        public KitaAdditionalRole $role,
        ?string $validUntil = null,
    ) {
        $trimmed = $validUntil !== null ? trim($validUntil) : null;
        if ($trimmed === '') {
            $trimmed = null;
        }

        if ($trimmed !== null) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
                throw new \InvalidArgumentException('Ablaufdatum einer Kita-Zusatzfunktion muss im Format JJJJ-MM-TT angegeben werden.');
            }
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
            if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
                throw new \InvalidArgumentException(sprintf('Ablaufdatum "%s" ist kein gueltiges Kalenderdatum.', $trimmed));
            }
        }

        $this->validUntil = $trimmed;
    }

    public function isExpiredOn(\DateTimeImmutable $date): bool
    {
        if ($this->validUntil === null) {
            return false;
        }

        return $this->validUntil < $date->format('Y-m-d');
    }

    public function isExpiringSoonOn(\DateTimeImmutable $date, int $warningDays = 60): bool
    {
        if ($this->validUntil === null) {
            return false;
        }

        $todayIso = $date->format('Y-m-d');
        if ($this->validUntil < $todayIso) {
            return false;
        }

        $thresholdIso = $date->modify(sprintf('+%d days', max(0, $warningDays)))->format('Y-m-d');

        return $this->validUntil <= $thresholdIso;
    }
}
