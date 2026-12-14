<?php

declare(strict_types=1);

namespace App\Tests\Unit\Contracts;

use App\Contracts\Workspace\ProRataLeaveCalculator;
use PHPUnit\Framework\TestCase;

final class ProRataLeaveCalculatorTest extends TestCase
{
    private ProRataLeaveCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new ProRataLeaveCalculator();
    }

    public function testFullYearReturnsTwelveTwelfths(): void
    {
        $result = $this->calculator->calculate(30.0, 2027, null, null);

        self::assertSame(12, $result->employedMonths);
        self::assertSame(30.0, $result->suggestedDays);
        self::assertStringContainsString('BUrlG Sec. 5', $result->legalHint);
        self::assertStringContainsString('TVoeD Sec. 26', $result->legalHint);
    }

    public function testMayFirstEntryReturnsEightTwelfths(): void
    {
        $result = $this->calculator->calculate(30.0, 2027, '2027-05-01', null);

        self::assertSame(8, $result->employedMonths);
        self::assertSame(20.0, $result->suggestedDays);
    }

    public function testJuneThirtiethExitReturnsSixTwelfths(): void
    {
        $result = $this->calculator->calculate(30.0, 2027, null, '2027-06-30');

        self::assertSame(6, $result->employedMonths);
        self::assertSame(15.0, $result->suggestedDays);
    }

    public function testCombinedMidYearEntryAndExitReturnsExactFullMonths(): void
    {
        $result = $this->calculator->calculate(30.0, 2027, '2027-03-01', '2027-08-31');

        self::assertSame(6, $result->employedMonths);
        self::assertSame(15.0, $result->suggestedDays);

        // Mid-month entry (March 15) excludes March -> April..August = 5 full months
        $partialStart = $this->calculator->calculate(30.0, 2027, '2027-03-15', '2027-08-31');
        self::assertSame(5, $partialStart->employedMonths);
        self::assertSame(12.5, $partialStart->suggestedDays);
    }

    public function testNotEmployedInYearReturnsZero(): void
    {
        $result = $this->calculator->calculate(30.0, 2027, '2028-01-01', null);

        self::assertSame(0, $result->employedMonths);
        self::assertSame(0.0, $result->suggestedDays);
    }
}
