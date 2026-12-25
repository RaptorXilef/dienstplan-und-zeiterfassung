<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Support\Domain\SupportContextRouteSanitizer;
use App\Support\Domain\SupportTagNormalizer;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use PHPUnit\Framework\TestCase;

final class SupportDomainTest extends TestCase
{
    public function testUrgencyRankingIsStrictlyOrdered(): void
    {
        self::assertLessThan(SupportTicketUrgency::Normal->rank(), SupportTicketUrgency::Low->rank());
        self::assertLessThan(SupportTicketUrgency::High->rank(), SupportTicketUrgency::Normal->rank());
        self::assertLessThan(SupportTicketUrgency::Critical->rank(), SupportTicketUrgency::High->rank());
        self::assertSame('Kritisch (Sofort loesen)', SupportTicketUrgency::Critical->label());
        self::assertSame('Hat Zeit', SupportTicketUrgency::Low->label());
    }

    public function testContextRouteSanitizerStripsQueryStringsFragmentsAndRejectsExternalUrls(): void
    {
        self::assertSame('/schedule/week', SupportContextRouteSanitizer::sanitize('/schedule/week?token=secret&week=2026-W12#top'));
        self::assertSame('/facilities/019b/requests', SupportContextRouteSanitizer::sanitize('  /facilities/019b/requests#tab  '));
        self::assertNull(SupportContextRouteSanitizer::sanitize(''));
        self::assertNull(SupportContextRouteSanitizer::sanitize('   '));
        self::assertNull(SupportContextRouteSanitizer::sanitize(null));
        self::assertNull(SupportContextRouteSanitizer::sanitize('https://evil.example/phish'));
        self::assertNull(SupportContextRouteSanitizer::sanitize('//evil.example/path'));
        self::assertNull(SupportContextRouteSanitizer::sanitize('/path/../secret'));
        self::assertNull(SupportContextRouteSanitizer::sanitize("/schedule\r\nSet-Cookie: x=1"));
        self::assertNull(SupportContextRouteSanitizer::sanitize('/path with spaces'));
    }

    public function testTagNormalizerDeduplicatesAndTransliteratesUmlauts(): void
    {
        $parsed = SupportTagNormalizer::parseCommaSeparatedList('  Wochenplan , Übergabe , uebErgabe, Dark   Mode , , Stempeluhr  ');

        self::assertCount(4, $parsed);
        self::assertSame(['name' => 'Wochenplan', 'slug' => 'wochenplan'], $parsed[0]);
        self::assertSame(['name' => 'Übergabe', 'slug' => 'uebergabe'], $parsed[1]);
        self::assertSame(['name' => 'Dark Mode', 'slug' => 'dark-mode'], $parsed[2]);
        self::assertSame(['name' => 'Stempeluhr', 'slug' => 'stempeluhr'], $parsed[3]);
    }

    public function testStatusLabelsAndVariants(): void
    {
        self::assertSame('Offen', SupportTicketStatus::Open->label());
        self::assertSame('In Arbeit', SupportTicketStatus::InProgress->label());
        self::assertSame('Erledigt', SupportTicketStatus::Resolved->label());
    }
}
