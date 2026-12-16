<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\TimeTracking\Domain\RetroactiveEditInput;
use App\TimeTracking\Domain\RetroactiveEditValidationException;
use App\TimeTracking\Domain\RetroactiveEditValidator;
use App\TimeTracking\Domain\TimeInterval;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

final class RetroactiveEditValidatorTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testValidRetroactiveEditPasses(): void
    {
        $validator = new RetroactiveEditValidator();
        $tz = new \DateTimeZone('UTC');

        $previousSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                new \DateTimeImmutable('2026-06-15 16:00:00', $tz),
            ),
        ];

        $newSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                new \DateTimeImmutable('2026-06-15 16:30:00', $tz),
            ),
        ];

        $validator->validate(
            input: new RetroactiveEditInput(
                workDate: '2026-06-15',
                newSegments: $newSegments,
                newBreaks: [],
                newStampedBreakMinutes: 30,
                reason: 'Ausstempeln vergessen, laut Dienstbuch 16:30 Uhr',
            ),
            previousSegments: $previousSegments,
            previousBreaks: [],
            previousStampedBreakMinutes: 30,
        );
    }

    public function testTooShortReasonIsRejected(): void
    {
        $validator = new RetroactiveEditValidator();
        $tz = new \DateTimeZone('UTC');

        $this->expectException(RetroactiveEditValidationException::class);
        $validator->validate(new RetroactiveEditInput(
            workDate: '2026-06-15',
            newSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 16:30:00', $tz),
                ),
            ],
            newBreaks: [],
            newStampedBreakMinutes: 30,
            reason: 'kurz',
        ));
    }

    public function testEndEqualOrBeforeStartIsRejected(): void
    {
        $validator = new RetroactiveEditValidator();
        $tz = new \DateTimeZone('UTC');

        $this->expectException(RetroactiveEditValidationException::class);
        $validator->validate(new RetroactiveEditInput(
            workDate: '2026-06-15',
            newSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 10:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 10:00:00', $tz),
                ),
            ],
            newBreaks: [],
            newStampedBreakMinutes: 0,
            reason: 'Korrektur wegen Fehlstempelung',
        ));
    }

    public function testNoOpEditIsRejected(): void
    {
        $validator = new RetroactiveEditValidator();
        $tz = new \DateTimeZone('UTC');

        $segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                new \DateTimeImmutable('2026-06-15 16:30:00', $tz),
            ),
        ];

        $this->expectException(RetroactiveEditValidationException::class);
        $validator->validate(
            input: new RetroactiveEditInput(
                workDate: '2026-06-15',
                newSegments: $segments,
                newBreaks: [],
                newStampedBreakMinutes: 30,
                reason: 'Keine tatsaechliche Aenderung vorgenommen',
            ),
            previousSegments: $segments,
            previousBreaks: [],
            previousStampedBreakMinutes: 30,
        );
    }

    public function testBreakExceedingGrossDurationIsRejected(): void
    {
        $validator = new RetroactiveEditValidator();
        $tz = new \DateTimeZone('UTC');

        $this->expectException(RetroactiveEditValidationException::class);
        $validator->validate(new RetroactiveEditInput(
            workDate: '2026-06-15',
            newSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                    new \DateTimeImmutable('2026-06-15 10:00:00', $tz),
                ),
            ],
            newBreaks: [],
            newStampedBreakMinutes: 150,
            reason: 'Korrektur mit ungueltiger Pausenzeit',
        ));
    }
}
