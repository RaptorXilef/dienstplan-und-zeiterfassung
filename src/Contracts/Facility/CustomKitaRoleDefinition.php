<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

final readonly class CustomKitaRoleDefinition
{
    public string $code;
    public string $name;

    public function __construct(
        string $code,
        string $name,
    ) {
        $normalizedCode = self::normalizeCode($code);
        if ($normalizedCode === '') {
            throw new \InvalidArgumentException('Code einer eigenen Kita-Zusatzfunktion darf nicht leer sein.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Name einer eigenen Kita-Zusatzfunktion muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $this->code = $normalizedCode;
        $this->name = $trimmedName;
    }

    public static function normalizeCode(string $raw): string
    {
        return CustomQualificationDefinition::normalizeCode($raw);
    }
}
