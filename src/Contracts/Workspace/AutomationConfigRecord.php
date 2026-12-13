<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class AutomationConfigRecord
{
    /** @var list<array{id: string, code: string, name: string, startHour: int, startMinute: int, endHour: int, endMinute: int, sortOrder: int}> */
    private const array DEFAULT_SHIFT_TYPES = [
        [
            'id' => '01950000-0000-7000-8000-000000000001',
            'code' => 'FD',
            'name' => 'Fruehdienst',
            'startHour' => 6,
            'startMinute' => 15,
            'endHour' => 7,
            'endMinute' => 30,
            'sortOrder' => 0,
        ],
        [
            'id' => '01950000-0000-7000-8000-000000000002',
            'code' => 'HAZ',
            'name' => 'Hauptarbeitszeit',
            'startHour' => 7,
            'startMinute' => 30,
            'endHour' => 16,
            'endMinute' => 0,
            'sortOrder' => 1,
        ],
        [
            'id' => '01950000-0000-7000-8000-000000000003',
            'code' => 'KZ',
            'name' => 'Kernzeit',
            'startHour' => 9,
            'startMinute' => 30,
            'endHour' => 14,
            'endMinute' => 30,
            'sortOrder' => 2,
        ],
        [
            'id' => '01950000-0000-7000-8000-000000000004',
            'code' => 'SS',
            'name' => 'Spaetschicht',
            'startHour' => 16,
            'startMinute' => 0,
            'endHour' => 16,
            'endMinute' => 30,
            'sortOrder' => 3,
        ],
        [
            'id' => '01950000-0000-7000-8000-000000000005',
            'code' => 'SD',
            'name' => 'Spaetdienst',
            'startHour' => 16,
            'startMinute' => 30,
            'endHour' => 17,
            'endMinute' => 30,
            'sortOrder' => 4,
        ],
    ];

    /**
     * @var list<ShiftTypeRecord>
     */
    public array $shiftTypes;

    /**
     * @var list<StaffingRuleRecord>
     */
    public array $staffingRules;

    /**
     * @var list<WeekTemplateRecord>
     */
    public array $weekTemplates;

    /**
     * @var list<RecurringPatternRecord>
     */
    public array $recurringPatterns;

    /**
     * @var list<RollingRotationRecord>
     */
    public array $rollingRotations;

    /**
     * @param list<ShiftTypeRecord>        $shiftTypes
     * @param list<StaffingRuleRecord>     $staffingRules
     * @param list<WeekTemplateRecord>     $weekTemplates
     * @param list<RecurringPatternRecord> $recurringPatterns
     * @param list<RollingRotationRecord>  $rollingRotations
     */
    public function __construct(
        array $shiftTypes = [],
        array $staffingRules = [],
        array $weekTemplates = [],
        array $recurringPatterns = [],
        array $rollingRotations = [],
    ) {
        $sortedShiftTypes = $shiftTypes;
        usort(
            $sortedShiftTypes,
            static fn (ShiftTypeRecord $left, ShiftTypeRecord $right): int => [$left->sortOrder, $left->name, $left->id] <=> [$right->sortOrder, $right->name, $right->id],
        );

        $this->shiftTypes = $sortedShiftTypes;
        $this->staffingRules = $staffingRules;
        $this->weekTemplates = $weekTemplates;
        $this->recurringPatterns = $recurringPatterns;
        $this->rollingRotations = $rollingRotations;
    }

    public static function empty(): self
    {
        return new self();
    }

    public static function withDefaultShiftTypes(?IdGeneratorInterface $idGenerator = null): self
    {
        $shiftTypes = [];
        foreach (self::DEFAULT_SHIFT_TYPES as $definition) {
            $shiftTypes[] = new ShiftTypeRecord(
                id: $idGenerator !== null ? $idGenerator->generateUuidV7() : $definition['id'],
                code: $definition['code'],
                name: $definition['name'],
                startHour: $definition['startHour'],
                startMinute: $definition['startMinute'],
                endHour: $definition['endHour'],
                endMinute: $definition['endMinute'],
                sortOrder: $definition['sortOrder'],
            );
        }

        return new self(shiftTypes: $shiftTypes);
    }

    /**
     * @return list<ShiftTypeRecord>
     */
    public static function defaultShiftTypes(?IdGeneratorInterface $idGenerator = null): array
    {
        return self::withDefaultShiftTypes($idGenerator)->shiftTypes;
    }

    /**
     * @param list<ShiftTypeRecord> $shiftTypes
     */
    public function withShiftTypes(array $shiftTypes): self
    {
        return new self(
            shiftTypes: $shiftTypes,
            staffingRules: $this->staffingRules,
            weekTemplates: $this->weekTemplates,
            recurringPatterns: $this->recurringPatterns,
            rollingRotations: $this->rollingRotations,
        );
    }

    /**
     * @param list<StaffingRuleRecord> $staffingRules
     */
    public function withStaffingRules(array $staffingRules): self
    {
        return new self(
            shiftTypes: $this->shiftTypes,
            staffingRules: $staffingRules,
            weekTemplates: $this->weekTemplates,
            recurringPatterns: $this->recurringPatterns,
            rollingRotations: $this->rollingRotations,
        );
    }

    /**
     * @param list<WeekTemplateRecord> $weekTemplates
     */
    public function withWeekTemplates(array $weekTemplates): self
    {
        return new self(
            shiftTypes: $this->shiftTypes,
            staffingRules: $this->staffingRules,
            weekTemplates: $weekTemplates,
            recurringPatterns: $this->recurringPatterns,
            rollingRotations: $this->rollingRotations,
        );
    }

    /**
     * @param list<RecurringPatternRecord> $recurringPatterns
     */
    public function withRecurringPatterns(array $recurringPatterns): self
    {
        return new self(
            shiftTypes: $this->shiftTypes,
            staffingRules: $this->staffingRules,
            weekTemplates: $this->weekTemplates,
            recurringPatterns: $recurringPatterns,
            rollingRotations: $this->rollingRotations,
        );
    }

    /**
     * @param list<RollingRotationRecord> $rollingRotations
     */
    public function withRollingRotations(array $rollingRotations): self
    {
        return new self(
            shiftTypes: $this->shiftTypes,
            staffingRules: $this->staffingRules,
            weekTemplates: $this->weekTemplates,
            recurringPatterns: $this->recurringPatterns,
            rollingRotations: $rollingRotations,
        );
    }

    public function findShiftTypeById(string $id): ?ShiftTypeRecord
    {
        foreach ($this->shiftTypes as $shiftType) {
            if ($shiftType->id === $id) {
                return $shiftType;
            }
        }

        return null;
    }

    public function findWeekTemplateById(string $id): ?WeekTemplateRecord
    {
        foreach ($this->weekTemplates as $template) {
            if ($template->id === $id) {
                return $template;
            }
        }

        return null;
    }

    public function findRollingRotationById(string $id): ?RollingRotationRecord
    {
        foreach ($this->rollingRotations as $rotation) {
            if ($rotation->id === $id) {
                return $rotation;
            }
        }

        return null;
    }
}
