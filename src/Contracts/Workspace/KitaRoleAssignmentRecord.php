<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\Contracts\Facility\CustomKitaRoleDefinition;

final readonly class KitaRoleAssignmentRecord
{
    public ?KitaAdditionalRole $role;
    public string $roleCode;
    public string $roleLabel;
    public ?string $validUntil;

    public function __construct(
        KitaAdditionalRole|string $role,
        ?string $validUntil = null,
        ?string $roleLabel = null,
    ) {
        if ($role instanceof KitaAdditionalRole) {
            $resolvedRole = $role;
            $resolvedCode = $role->value;
            $resolvedLabel = ($roleLabel !== null && trim($roleLabel) !== '') ? trim($roleLabel) : $role->label();
        } else {
            $resolvedCode = CustomKitaRoleDefinition::normalizeCode($role);
            if ($resolvedCode === '') {
                throw new \InvalidArgumentException('Code einer Kita-Zusatzfunktion darf nicht leer sein.');
            }
            $resolvedRole = KitaAdditionalRole::tryFrom($resolvedCode);
            if ($roleLabel !== null && trim($roleLabel) !== '') {
                $resolvedLabel = trim($roleLabel);
            } elseif ($resolvedRole !== null) {
                $resolvedLabel = $resolvedRole->label();
            } else {
                $resolvedLabel = $resolvedCode;
            }
        }

        if (mb_strlen($resolvedLabel) > 120) {
            throw new \InvalidArgumentException('Bezeichnung einer Kita-Zusatzfunktion darf maximal 120 Zeichen lang sein.');
        }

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

        $this->role = $resolvedRole;
        $this->roleCode = $resolvedCode;
        $this->roleLabel = $resolvedLabel;
        $this->validUntil = $trimmed;
    }

    public static function custom(string $roleCode, string $roleLabel, ?string $validUntil = null): self
    {
        return new self($roleCode, $validUntil, $roleLabel);
    }

    public function label(): string
    {
        return $this->roleLabel;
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
