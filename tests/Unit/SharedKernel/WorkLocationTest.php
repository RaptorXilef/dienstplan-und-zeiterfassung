<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Domain\TimeInterval;
use PHPUnit\Framework\TestCase;

final class WorkLocationTest extends TestCase
{
    public function testEnumLabelsAndFallbackParsing(): void
    {
        self::assertSame('Vor Ort', WorkLocation::OnSite->label());
        self::assertSame('Vor Ort', WorkLocation::OnSite->shortLabel());
        self::assertFalse(WorkLocation::OnSite->isRemote());

        self::assertSame('Homeoffice / Telearbeit', WorkLocation::Remote->label());
        self::assertSame('HO', WorkLocation::Remote->shortLabel());
        self::assertTrue(WorkLocation::Remote->isRemote());

        self::assertSame(WorkLocation::OnSite, WorkLocation::fromStringOrDefault(null));
        self::assertSame(WorkLocation::OnSite, WorkLocation::fromStringOrDefault(''));
        self::assertSame(WorkLocation::OnSite, WorkLocation::fromStringOrDefault('unknown'));
        self::assertSame(WorkLocation::Remote, WorkLocation::fromStringOrDefault(' remote '));
    }

    public function testTimeIntervalBackwardsCompatibleDecodingAndLocationPreservation(): void
    {
        $legacy = TimeInterval::fromArray([
            'startAt' => '2026-06-15T08:00:00+00:00',
            'endAt' => '2026-06-15T12:00:00+00:00',
        ]);
        self::assertSame(WorkLocation::OnSite, $legacy->workLocation);

        $openRemote = new TimeInterval(
            startAt: new \DateTimeImmutable('2026-06-15T13:00:00+00:00'),
            endAt: null,
            workLocation: WorkLocation::Remote,
        );
        $closedRemote = $openRemote->close(new \DateTimeImmutable('2026-06-15T16:00:00+00:00'));
        self::assertSame(WorkLocation::Remote, $closedRemote->workLocation);

        $serialized = $closedRemote->toArray();
        self::assertArrayHasKey('work_location', $serialized);
        self::assertSame('remote', $serialized['work_location']);

        $decoded = TimeInterval::fromArray($serialized);
        self::assertSame(WorkLocation::Remote, $decoded->workLocation);
        self::assertTrue($closedRemote->equals($decoded));

        $onSiteSameTimes = $closedRemote->withWorkLocation(WorkLocation::OnSite);
        self::assertFalse($closedRemote->equals($onSiteSameTimes));
    }
}
