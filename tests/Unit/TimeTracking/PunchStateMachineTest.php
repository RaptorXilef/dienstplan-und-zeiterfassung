<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\TimeTracking\Domain\InvalidPunchTransitionException;
use App\TimeTracking\Domain\PunchAction;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\PunchStateMachine;
use PHPUnit\Framework\TestCase;

final class PunchStateMachineTest extends TestCase
{
    public function testFullDayFlowWithBreakTransitionsCleanly(): void
    {
        $machine = new PunchStateMachine();
        $tz = new \DateTimeZone('UTC');

        $state = PunchState::initial();
        self::assertSame(PunchSessionStatus::NotStarted, $state->status);

        $state = $machine->apply($state, PunchAction::CheckIn, new \DateTimeImmutable('2026-06-15 08:00:00', $tz));
        self::assertSame(PunchSessionStatus::Working, $state->status);
        self::assertCount(1, $state->segments);
        self::assertTrue($state->segments[0]->isOpen());

        $state = $machine->apply($state, PunchAction::StartBreak, new \DateTimeImmutable('2026-06-15 12:00:00', $tz));
        self::assertSame(PunchSessionStatus::OnBreak, $state->status);
        self::assertCount(1, $state->breaks);
        self::assertTrue($state->breaks[0]->isOpen());

        $state = $machine->apply($state, PunchAction::EndBreak, new \DateTimeImmutable('2026-06-15 12:30:00', $tz));
        self::assertSame(PunchSessionStatus::Working, $state->status);
        self::assertFalse($state->breaks[0]->isOpen());
        self::assertSame(30, $state->breaks[0]->durationMinutes());

        $state = $machine->apply($state, PunchAction::CheckOut, new \DateTimeImmutable('2026-06-15 16:30:00', $tz));
        self::assertSame(PunchSessionStatus::CheckedOut, $state->status);
        self::assertFalse($state->segments[0]->isOpen());
        self::assertSame(510, $state->segments[0]->durationMinutes());
    }

    public function testSplitShiftSecondBlockAllowedAfterCheckOut(): void
    {
        $machine = new PunchStateMachine();
        $tz = new \DateTimeZone('UTC');

        $state = PunchState::initial();
        $state = $machine->checkIn($state, new \DateTimeImmutable('2026-06-15 08:00:00', $tz));
        $state = $machine->checkOut($state, new \DateTimeImmutable('2026-06-15 12:00:00', $tz));
        $state = $machine->checkIn($state, new \DateTimeImmutable('2026-06-15 14:00:00', $tz));
        $state = $machine->checkOut($state, new \DateTimeImmutable('2026-06-15 17:00:00', $tz));

        self::assertSame(PunchSessionStatus::CheckedOut, $state->status);
        self::assertCount(2, $state->segments);
        self::assertSame(240, $state->segments[0]->durationMinutes());
        self::assertSame(180, $state->segments[1]->durationMinutes());
    }

    public function testCheckOutWhileOnBreakIsRejected(): void
    {
        $machine = new PunchStateMachine();
        $tz = new \DateTimeZone('UTC');

        $state = PunchState::initial();
        $state = $machine->checkIn($state, new \DateTimeImmutable('2026-06-15 08:00:00', $tz));
        $state = $machine->startBreak($state, new \DateTimeImmutable('2026-06-15 12:00:00', $tz));

        $this->expectException(InvalidPunchTransitionException::class);
        $machine->checkOut($state, new \DateTimeImmutable('2026-06-15 12:30:00', $tz));
    }

    public function testStartBreakWhileNotStartedIsRejected(): void
    {
        $machine = new PunchStateMachine();

        $this->expectException(InvalidPunchTransitionException::class);
        $machine->startBreak(PunchState::initial(), new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('UTC')));
    }

    public function testDoubleCheckInIsRejected(): void
    {
        $machine = new PunchStateMachine();
        $tz = new \DateTimeZone('UTC');

        $state = $machine->checkIn(PunchState::initial(), new \DateTimeImmutable('2026-06-15 08:00:00', $tz));

        $this->expectException(InvalidPunchTransitionException::class);
        $machine->checkIn($state, new \DateTimeImmutable('2026-06-15 08:15:00', $tz));
    }

    public function testDoubleStartBreakIsRejected(): void
    {
        $machine = new PunchStateMachine();
        $tz = new \DateTimeZone('UTC');

        $state = $machine->checkIn(PunchState::initial(), new \DateTimeImmutable('2026-06-15 08:00:00', $tz));
        $state = $machine->startBreak($state, new \DateTimeImmutable('2026-06-15 12:00:00', $tz));

        $this->expectException(InvalidPunchTransitionException::class);
        $machine->startBreak($state, new \DateTimeImmutable('2026-06-15 12:05:00', $tz));
    }

    public function testEndBreakWhileWorkingIsRejected(): void
    {
        $machine = new PunchStateMachine();
        $tz = new \DateTimeZone('UTC');

        $state = $machine->checkIn(PunchState::initial(), new \DateTimeImmutable('2026-06-15 08:00:00', $tz));

        $this->expectException(InvalidPunchTransitionException::class);
        $machine->endBreak($state, new \DateTimeImmutable('2026-06-15 12:00:00', $tz));
    }
}
