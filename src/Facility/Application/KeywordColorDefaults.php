<?php

declare(strict_types=1);

namespace App\Facility\Application;

/**
 * @phpstan-type KeywordColorGroup array{key: string, label: string, color: string, keywords: list<string>}
 */
final readonly class KeywordColorDefaults
{
    /**
     * @return list<KeywordColorGroup>
     */
    public static function defaultGroups(): array
    {
        return [
            [
                'key' => 'vacation',
                'label' => 'Urlaub & Frei',
                'color' => '#dcfce7',
                'keywords' => ['U', 'BU', 'AZV', 'RT', 'FZA'],
            ],
            [
                'key' => 'sickness',
                'label' => 'Krankheit',
                'color' => '#fee2e2',
                'keywords' => ['K', 'KK', 'KA', 'KO'],
            ],
            [
                'key' => 'training',
                'label' => 'Fortbildung & Dienstgang',
                'color' => '#dbeafe',
                'keywords' => ['FB', 'DG', 'Team'],
            ],
            [
                'key' => 'office',
                'label' => 'Leitung & Buero',
                'color' => '#fef3c7',
                'keywords' => ['B', 'L', 'Vorbereitung'],
            ],
        ];
    }

    /**
     * @param list<array{key?: mixed, label?: mixed, color?: mixed, keywords?: mixed}> $rawGroups
     *
     * @return list<KeywordColorGroup>
     */
    public static function normalize(array $rawGroups): array
    {
        $normalized = [];

        foreach ($rawGroups as $index => $group) {
            $rawKey = isset($group['key']) && is_string($group['key']) ? trim($group['key']) : '';
            $key = $rawKey !== '' ? strtolower($rawKey) : sprintf('group_%d', $index + 1);

            $rawLabel = isset($group['label']) && is_string($group['label']) ? trim($group['label']) : '';
            if ($rawLabel === '') {
                continue;
            }

            $rawColor = isset($group['color']) && is_string($group['color']) ? trim($group['color']) : '#e2e8f0';
            $color = preg_match('/^#[0-9a-f]{6}$/i', $rawColor) === 1 ? strtolower($rawColor) : '#e2e8f0';

            $keywords = [];
            if (isset($group['keywords']) && is_array($group['keywords'])) {
                foreach ($group['keywords'] as $keyword) {
                    if (is_string($keyword)) {
                        $trimmed = trim($keyword);
                        if ($trimmed !== '') {
                            $keywords[] = $trimmed;
                        }
                    }
                }
            }

            $normalized[] = [
                'key' => $key,
                'label' => $rawLabel,
                'color' => $color,
                'keywords' => array_values(array_unique($keywords)),
            ];
        }

        return $normalized;
    }
}
