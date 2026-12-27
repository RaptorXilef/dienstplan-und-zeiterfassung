<?php

declare(strict_types=1);

namespace App\Tests\Unit\Contracts\Workspace;

use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use PHPUnit\Framework\TestCase;

final class RuleTemplateRecordTest extends TestCase
{
    public function testRoundTripAndGermanSummary(): void
    {
        $template = new RuleTemplateRecord(
            id: 'tpl-late-60d',
            name: 'Max. 4 Spaetdienste / 60 Tage',
            priority: RulePriority::Must,
            description: 'Entlastung bei langer Anfahrt',
            blockedWeekdays: [3],
            excludedShiftTypeIds: ['st-fd'],
            earliestStartTime: '08:00',
            latestEndTime: '16:30',
            maxShiftTypeId: 'st-sd',
            maxShiftCount: 4,
            maxShiftPeriod: RollingRulePeriod::days(60),
            allowSecondaryAreas: false,
            sortOrder: 10,
        );

        $summary = $template->summarizeGerman([
            'st-fd' => 'Fruehdienst',
            'st-sd' => 'Spaetdienst',
        ]);

        self::assertStringContainsString('Kein Fruehdienst', $summary);
        self::assertStringContainsString('Hoechstens 4x Spaetdienst in 60 Tage', $summary);
        self::assertStringContainsString('Mittwoch frei (nicht einplanen)', $summary);
        self::assertStringContainsString('Arbeitszeit 08:00-16:30 Uhr', $summary);
        self::assertStringContainsString('Keine Ausleihe in Zweitbereiche', $summary);

        $rehydrated = RuleTemplateRecord::fromArray($template->toArray());
        self::assertSame($template->toArray(), $rehydrated->toArray());
    }

    public function testRejectsEmptyEffectsAndContradictionsAndCapExceeded(): void
    {
        try {
            new RuleTemplateRecord(
                id: 'tpl-empty',
                name: 'Leer',
                priority: RulePriority::Should,
            );
            self::fail('Expected exception for template without rule effects.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('mindestens eine Regelwirkung', $exception->getMessage());
        }

        try {
            new RuleTemplateRecord(
                id: 'tpl-conflict-day',
                name: 'Konflikt Tag',
                priority: RulePriority::Must,
                blockedWeekdays: [2],
                preferredWeekdays: [2],
            );
            self::fail('Expected exception for overlapping blocked and preferred weekdays.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('gleichzeitig blockiert und bevorzugt', $exception->getMessage());
        }

        try {
            new RuleTemplateRecord(
                id: 'tpl-conflict-shift',
                name: 'Konflikt Schicht',
                priority: RulePriority::Must,
                excludedShiftTypeIds: ['st-fd'],
                preferredShiftTypeIds: ['st-fd'],
            );
            self::fail('Expected exception for overlapping excluded and preferred shift types.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('gleichzeitig ausgeschlossen und bevorzugt', $exception->getMessage());
        }

        $tooMany = [];
        for ($i = 1; $i <= RuleTemplateRecord::MAX_TEMPLATES_PER_FACILITY + 1; ++$i) {
            $tooMany[] = new RuleTemplateRecord(
                id: sprintf('tpl-%02d', $i),
                name: sprintf('Vorlage %02d', $i),
                priority: RulePriority::Should,
                blockedWeekdays: [5],
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        RuleTemplateRecord::normalizeList($tooMany);
    }
}
