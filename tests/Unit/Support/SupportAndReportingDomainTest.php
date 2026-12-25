<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Domain\TimesheetSignatureStatus;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketMessageAuthorSide;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use PHPUnit\Framework\TestCase;

final class SupportAndReportingDomainTest extends TestCase
{
    public function testSupportDomainEnumsExposeOrderedCasesLabelsRanksAndBadges(): void
    {
        self::assertSame(
            [SupportTicketCategory::Bug, SupportTicketCategory::Usability, SupportTicketCategory::Feature],
            SupportTicketCategory::orderedCases(),
        );
        foreach (SupportTicketCategory::cases() as $category) {
            self::assertNotSame('', $category->label());
        }

        self::assertSame(
            [SupportTicketUrgency::Low, SupportTicketUrgency::Normal, SupportTicketUrgency::High, SupportTicketUrgency::Critical],
            SupportTicketUrgency::orderedCases(),
        );
        $prevRank = 0;
        foreach (SupportTicketUrgency::orderedCases() as $urgency) {
            self::assertGreaterThan($prevRank, $urgency->rank());
            $prevRank = $urgency->rank();
            self::assertNotSame('', $urgency->label());
            self::assertNotSame('', $urgency->badgeVariant());
        }

        self::assertSame(
            [SupportTicketStatus::Open, SupportTicketStatus::InProgress, SupportTicketStatus::Resolved],
            SupportTicketStatus::orderedCases(),
        );
        foreach (SupportTicketStatus::cases() as $status) {
            self::assertNotSame('', $status->label());
            self::assertNotSame('', $status->badgeVariant());
        }

        self::assertSame('Melder', SupportTicketMessageAuthorSide::Reporter->label());
        self::assertSame('Support', SupportTicketMessageAuthorSide::Admin->label());
    }

    public function testReportingSignatureEnumsExposeGermanLabels(): void
    {
        self::assertSame('Bestaetigung mit Namenszug', TimesheetSignatureMode::TypedName->label());
        self::assertSame('Gezeichnete Unterschrift (Canvas)', TimesheetSignatureMode::DrawnCanvas->label());

        foreach (TimesheetSignatureStatus::cases() as $status) {
            self::assertNotSame('', $status->label());
            self::assertNotSame('', $status->shortLabel());
        }
    }
}
