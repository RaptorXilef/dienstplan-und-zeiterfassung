<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

final readonly class CustomQualificationDefinition
{
    public string $code;
    public string $name;

    public function __construct(
        string $code,
        string $name,
        public bool $defaultCountsAsQualifiedSpecialist = false,
    ) {
        $normalizedCode = self::normalizeCode($code);
        if ($normalizedCode === '') {
            throw new \InvalidArgumentException('Code einer eigenen Qualifikation darf nicht leer sein.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Name einer eigenen Qualifikation muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $this->code = $normalizedCode;
        $this->name = $trimmedName;
    }

    public static function normalizeCode(string $raw): string
    {
        $lower = mb_strtolower(trim($raw));
        $transliterated = str_replace(
            ['ä', 'ö', 'ü', 'ß'],
            ['ae', 'oe', 'ue', 'ss'],
            $lower,
        );
        $slug = (string) preg_replace('/[^a-z0-9]+/', '_', $transliterated);
        $slug = trim($slug, '_');

        if (strlen($slug) > 64) {
            $slug = rtrim(substr($slug, 0, 64), '_');
        }

        return $slug;
    }
}
