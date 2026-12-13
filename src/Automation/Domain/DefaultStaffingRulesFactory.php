<?php

declare(strict_types=1);

namespace App\Automation\Domain;

use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class DefaultStaffingRulesFactory
{
    /**
     * Builds the Kita/Hort default staffing ruleset, linking matching shift types when available.
     *
     * @param list<ShiftTypeRecord> $shiftTypes
     *
     * @return list<StaffingRuleRecord>
     */
    public static function createKitaHortPreset(array $shiftTypes, IdGeneratorInterface $idGenerator): array
    {
        $byCode = [];
        foreach ($shiftTypes as $shiftType) {
            $byCode[strtoupper($shiftType->code)] = $shiftType;
        }

        $fd = $byCode['FD'] ?? null;
        $kz = $byCode['KZ'] ?? null;
        $sd = $byCode['SD'] ?? null;

        return [
            new StaffingRuleRecord(
                id: $idGenerator->generateUuidV7(),
                name: 'Fruehdienst (Mindestbesetzung)',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $fd?->id,
                startHour: $fd->startHour ?? 6,
                startMinute: $fd->startMinute ?? 15,
                endHour: $fd->endHour ?? 7,
                endMinute: $fd->endMinute ?? 30,
                minStaff: 1,
                idealStaff: 2,
                maxStaff: null,
                minQualifiedAdults: 1,
                requireKeyHolder: true,
                isActive: true,
            ),
            new StaffingRuleRecord(
                id: $idGenerator->generateUuidV7(),
                name: 'Kernzeit (Gesamthaus)',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $kz?->id,
                startHour: $kz->startHour ?? 9,
                startMinute: $kz->startMinute ?? 30,
                endHour: $kz->endHour ?? 14,
                endMinute: $kz->endMinute ?? 30,
                minStaff: 2,
                idealStaff: 4,
                maxStaff: null,
                minQualifiedAdults: 1,
                requireKeyHolder: false,
                isActive: true,
            ),
            new StaffingRuleRecord(
                id: $idGenerator->generateUuidV7(),
                name: 'Spaetdienst (Genau 2 Personen)',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $sd?->id,
                startHour: $sd->startHour ?? 16,
                startMinute: $sd->startMinute ?? 30,
                endHour: $sd->endHour ?? 17,
                endMinute: $sd->endMinute ?? 30,
                minStaff: 2,
                idealStaff: null,
                maxStaff: 2,
                minQualifiedAdults: 1,
                requireKeyHolder: true,
                isActive: true,
            ),
        ];
    }
}
