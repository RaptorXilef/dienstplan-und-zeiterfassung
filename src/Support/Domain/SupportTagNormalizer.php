<?php

declare(strict_types=1);

namespace App\Support\Domain;

final readonly class SupportTagNormalizer
{
    public const int MAX_NAME_LENGTH = 50;
    public const int MAX_SLUG_LENGTH = 60;

    public static function normalizeName(string $raw): ?string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($raw));
        if (!is_string($collapsed) || $collapsed === '') {
            return null;
        }

        return mb_substr($collapsed, 0, self::MAX_NAME_LENGTH);
    }

    public static function slugify(string $name): ?string
    {
        $normalized = self::normalizeName($name);
        if ($normalized === null) {
            return null;
        }

        $lower = mb_strtolower($normalized, 'UTF-8');
        $transliterated = str_replace(
            ['ä', 'ö', 'ü', 'ß'],
            ['ae', 'oe', 'ue', 'ss'],
            $lower,
        );

        $slug = preg_replace('/[^a-z0-9]+/', '-', $transliterated);
        if (!is_string($slug)) {
            return null;
        }

        $slug = trim($slug, '-');
        if ($slug === '') {
            return null;
        }

        if (strlen($slug) > self::MAX_SLUG_LENGTH) {
            $slug = rtrim(substr($slug, 0, self::MAX_SLUG_LENGTH), '-');
        }

        return $slug === '' ? null : $slug;
    }

    /**
     * Parses a comma-separated tag string into deduplicated normalized [name, slug] pairs.
     *
     * @return list<array{name: string, slug: string}>
     */
    public static function parseCommaSeparatedList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        $parts = explode(',', $raw);
        $seen = [];
        $result = [];

        foreach ($parts as $part) {
            $name = self::normalizeName($part);
            if ($name === null) {
                continue;
            }

            $slug = self::slugify($name);
            if ($slug === null || isset($seen[$slug])) {
                continue;
            }

            $seen[$slug] = true;
            $result[] = [
                'name' => $name,
                'slug' => $slug,
            ];
        }

        return $result;
    }
}
