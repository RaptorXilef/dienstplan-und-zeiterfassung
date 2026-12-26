<?php

declare(strict_types=1);

namespace App\Tests\Unit\Contracts\Workspace;

use App\Contracts\Workspace\ShiftTimeTemplateMode;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use PHPUnit\Framework\TestCase;

final class ShiftTimeTemplateRecordTest extends TestCase
{
    public function testSupportsAllThreeModesAndSerializationRoundtrip(): void
    {
        $startOnly = new ShiftTimeTemplateRecord(
            id: 'tpl-early',
            label: 'Fruehdienst',
            mode: ShiftTimeTemplateMode::StartOnly,
            startTime: '06:30',
            sortOrder: 0,
        );
        new ShiftTimeTemplateRecord(
            id: 'tpl-late',
            label: 'Spaetdienst',
            mode: ShiftTimeTemplateMode::EndOnly,
            endTime: '17:30',
            sortOrder: 1,
        );
        $fixed = new ShiftTimeTemplateRecord(
            id: 'tpl-core',
            label: 'Kernzeit',
            mode: ShiftTimeTemplateMode::FixedRange,
            startTime: '08:00',
            endTime: '14:00',
            sortOrder: 2,
        );

        self::assertSame('Nur Startzeit', ShiftTimeTemplateMode::StartOnly->label());
        self::assertSame('Nur Endzeit', ShiftTimeTemplateMode::EndOnly->label());
        self::assertSame('Fester Zeitraum', ShiftTimeTemplateMode::FixedRange->label());

        $roundtripped = ShiftTimeTemplateRecord::fromArrayList([
            $fixed->toArray(),
            $startOnly->toArray(),
            [
                'id' => 'tpl-late',
                'label' => 'Spaetdienst',
                'mode' => 'end_only',
                'start_time' => null,
                'end_time' => '17:30',
                'sort_order' => 1,
            ],
        ]);

        self::assertCount(3, $roundtripped);
        self::assertSame('tpl-early', $roundtripped[0]->id);
        self::assertSame('06:30', $roundtripped[0]->startTime);
        self::assertNull($roundtripped[0]->endTime);
        self::assertSame('tpl-late', $roundtripped[1]->id);
        self::assertNull($roundtripped[1]->startTime);
        self::assertSame('17:30', $roundtripped[1]->endTime);
        self::assertSame('tpl-core', $roundtripped[2]->id);
        self::assertSame('08:00', $roundtripped[2]->startTime);
        self::assertSame('14:00', $roundtripped[2]->endTime);
    }

    public function testRejectsMissingStartTimeForStartOnly(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ShiftTimeTemplateRecord(
            id: 'bad-1',
            label: 'Frueh',
            mode: ShiftTimeTemplateMode::StartOnly,
            startTime: null,
        );
    }

    public function testRejectsEndTimeForStartOnly(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ShiftTimeTemplateRecord(
            id: 'bad-2',
            label: 'Frueh',
            mode: ShiftTimeTemplateMode::StartOnly,
            startTime: '07:00',
            endTime: '15:00',
        );
    }

    public function testRejectsStartTimeForEndOnly(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ShiftTimeTemplateRecord(
            id: 'bad-3',
            label: 'Spaet',
            mode: ShiftTimeTemplateMode::EndOnly,
            startTime: '09:00',
            endTime: '17:00',
        );
    }

    public function testRejectsEndBeforeOrEqualStartForFixedRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ShiftTimeTemplateRecord(
            id: 'bad-4',
            label: 'Ungueltig',
            mode: ShiftTimeTemplateMode::FixedRange,
            startTime: '14:00',
            endTime: '14:00',
        );
    }

    public function testRejectsInvalidTimeFormatAndOverlongLabel(): void
    {
        try {
            new ShiftTimeTemplateRecord(
                id: 'bad-time',
                label: 'Test',
                mode: ShiftTimeTemplateMode::StartOnly,
                startTime: '25:99',
            );
            self::fail('Expected InvalidArgumentException for invalid HH:MM.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $this->expectException(\InvalidArgumentException::class);
        new ShiftTimeTemplateRecord(
            id: 'bad-label',
            label: str_repeat('A', ShiftTimeTemplateRecord::MAX_LABEL_LENGTH + 1),
            mode: ShiftTimeTemplateMode::StartOnly,
            startTime: '07:00',
        );
    }

    public function testEnforcesMaxTemplatesCapAndUniqueIds(): void
    {
        $thirteen = [];
        for ($i = 1; $i <= ShiftTimeTemplateRecord::MAX_TEMPLATES_PER_SCOPE + 1; ++$i) {
            $thirteen[] = new ShiftTimeTemplateRecord(
                id: sprintf('tpl-%d', $i),
                label: sprintf('Vorlage %d', $i),
                mode: ShiftTimeTemplateMode::StartOnly,
                startTime: '07:00',
                sortOrder: $i,
            );
        }

        try {
            ShiftTimeTemplateRecord::normalizeList($thirteen);
            self::fail('Expected InvalidArgumentException when exceeding 12 templates.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $this->expectException(\InvalidArgumentException::class);
        ShiftTimeTemplateRecord::normalizeList([
            new ShiftTimeTemplateRecord('dup', 'A', ShiftTimeTemplateMode::StartOnly, '07:00'),
            new ShiftTimeTemplateRecord('dup', 'B', ShiftTimeTemplateMode::EndOnly, null, '17:00'),
        ]);
    }
}
