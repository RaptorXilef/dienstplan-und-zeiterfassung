<?php

declare(strict_types=1);

namespace App\Identity\Domain\Kiosk;

final readonly class KioskCardSorter
{
    public const string SORT_ALPHABETICAL = 'alphabetical';
    public const string SORT_RECENT = 'recent';

    public function normalizeSortMode(?string $requestedSort, string $facilityDefaultSort): string
    {
        if ($requestedSort === self::SORT_ALPHABETICAL || $requestedSort === self::SORT_RECENT) {
            return $requestedSort;
        }

        if ($facilityDefaultSort === self::SORT_RECENT) {
            return self::SORT_RECENT;
        }

        return self::SORT_ALPHABETICAL;
    }

    /**
     * @param list<KioskCardItem> $cards
     *
     * @return list<KioskCardItem>
     */
    public function sort(array $cards, string $sortMode): array
    {
        $sorted = $cards;

        if ($sortMode === self::SORT_RECENT) {
            usort($sorted, static function (KioskCardItem $left, KioskCardItem $right): int {
                $leftTs = $left->lastUsedAt?->getTimestamp();
                $rightTs = $right->lastUsedAt?->getTimestamp();

                if ($leftTs !== $rightTs) {
                    if ($leftTs === null) {
                        return 1;
                    }
                    if ($rightTs === null) {
                        return -1;
                    }

                    return $rightTs <=> $leftTs;
                }

                return self::compareAlphabetical($left, $right);
            });

            return $sorted;
        }

        usort($sorted, static fn (KioskCardItem $left, KioskCardItem $right): int => self::compareAlphabetical($left, $right));

        return $sorted;
    }

    private static function compareAlphabetical(KioskCardItem $left, KioskCardItem $right): int
    {
        $nameCmp = mb_strtolower($left->displayName) <=> mb_strtolower($right->displayName);
        if ($nameCmp !== 0) {
            return $nameCmp;
        }

        return $left->userId <=> $right->userId;
    }
}
