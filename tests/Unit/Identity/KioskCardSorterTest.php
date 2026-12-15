<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Kiosk\KioskCardItem;
use App\Identity\Domain\Kiosk\KioskCardSorter;
use PHPUnit\Framework\TestCase;

final class KioskCardSorterTest extends TestCase
{
    public function testSortsAlphabeticallyByDefaultAndRecentWhenRequested(): void
    {
        $sorter = new KioskCardSorter();
        $utc = new \DateTimeZone('UTC');

        $berta = new KioskCardItem(
            userId: 'u-2',
            displayName: 'Berta Beispiel',
            initials: 'BB',
            hasAvatar: false,
            lastUsedAt: new \DateTimeImmutable('2026-06-15 09:00:00', $utc),
        );
        $anton = new KioskCardItem(
            userId: 'u-1',
            displayName: 'Anton Anker',
            initials: 'AA',
            hasAvatar: false,
            lastUsedAt: new \DateTimeImmutable('2026-06-15 07:30:00', $utc),
        );
        $clara = new KioskCardItem(
            userId: 'u-3',
            displayName: 'clara Test',
            initials: 'CT',
            hasAvatar: false,
            lastUsedAt: null,
        );

        $alpha = $sorter->sort([$clara, $berta, $anton], KioskCardSorter::SORT_ALPHABETICAL);
        self::assertSame(['u-1', 'u-2', 'u-3'], array_map(static fn (KioskCardItem $c): string => $c->userId, $alpha));

        $recent = $sorter->sort([$clara, $anton, $berta], KioskCardSorter::SORT_RECENT);
        self::assertSame(['u-2', 'u-1', 'u-3'], array_map(static fn (KioskCardItem $c): string => $c->userId, $recent));
    }

    public function testNormalizesRequestedAndDefaultSortMode(): void
    {
        $sorter = new KioskCardSorter();

        self::assertSame(KioskCardSorter::SORT_ALPHABETICAL, $sorter->normalizeSortMode(null, 'alphabetical'));
        self::assertSame(KioskCardSorter::SORT_RECENT, $sorter->normalizeSortMode(null, 'recent'));
        self::assertSame(KioskCardSorter::SORT_RECENT, $sorter->normalizeSortMode('recent', 'alphabetical'));
        self::assertSame(KioskCardSorter::SORT_ALPHABETICAL, $sorter->normalizeSortMode('invalid', 'alphabetical'));
    }
}
