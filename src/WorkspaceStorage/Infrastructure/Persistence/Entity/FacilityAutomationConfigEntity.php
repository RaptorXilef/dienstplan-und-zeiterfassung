<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\FacilityId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'facility_automation_configs')]
#[ORM\UniqueConstraint(name: 'uniq_automation_config_facility_year', columns: ['facility_id', 'planning_year'])]
#[ORM\Index(name: 'idx_automation_config_facility_year', columns: ['facility_id', 'planning_year'])]
class FacilityAutomationConfigEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'planning_year', type: Types::SMALLINT)]
    private int $planningYear;

    /**
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(name: 'shift_types_json', type: Types::JSON)]
    private array $shiftTypesJson = [];

    /**
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(name: 'staffing_rules_json', type: Types::JSON)]
    private array $staffingRulesJson = [];

    /**
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(name: 'week_templates_json', type: Types::JSON)]
    private array $weekTemplatesJson = [];

    /**
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(name: 'recurring_patterns_json', type: Types::JSON)]
    private array $recurringPatternsJson = [];

    /**
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(name: 'rolling_rotations_json', type: Types::JSON)]
    private array $rollingRotationsJson = [];

    /**
     * @var ?array<string, mixed>
     */
    #[ORM\Column(name: 'auto_scheduler_json', type: Types::JSON, nullable: true)]
    private ?array $autoSchedulerJson = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<array<string, mixed>> $shiftTypesJson
     * @param list<array<string, mixed>> $staffingRulesJson
     * @param list<array<string, mixed>> $weekTemplatesJson
     * @param list<array<string, mixed>> $recurringPatternsJson
     * @param list<array<string, mixed>> $rollingRotationsJson
     * @param ?array<string, mixed>      $autoSchedulerJson
     */
    public function __construct(
        string $id,
        FacilityId $facilityId,
        int $planningYear,
        array $shiftTypesJson = [],
        array $staffingRulesJson = [],
        array $weekTemplatesJson = [],
        array $recurringPatternsJson = [],
        array $rollingRotationsJson = [],
        ?array $autoSchedulerJson = null,
        ?\DateTimeImmutable $updatedAt = null,
    ) {
        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->planningYear = $planningYear;
        $this->shiftTypesJson = $shiftTypesJson;
        $this->staffingRulesJson = $staffingRulesJson;
        $this->weekTemplatesJson = $weekTemplatesJson;
        $this->recurringPatternsJson = $recurringPatternsJson;
        $this->rollingRotationsJson = $rollingRotationsJson;
        $this->autoSchedulerJson = $autoSchedulerJson;
        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getIdString(): string
    {
        return $this->id;
    }

    public function getFacilityIdString(): string
    {
        return $this->facilityId;
    }

    public function getPlanningYear(): int
    {
        return $this->planningYear;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSerializedArray(): array
    {
        return [
            'shift_types' => $this->shiftTypesJson,
            'staffing_rules' => $this->staffingRulesJson,
            'week_templates' => $this->weekTemplatesJson,
            'recurring_patterns' => $this->recurringPatternsJson,
            'rolling_rotations' => $this->rollingRotationsJson,
            'employee_profiles' => $this->autoSchedulerJson['employee_profiles'] ?? [],
            'fairness_policy' => $this->autoSchedulerJson['fairness_policy'] ?? null,
            'day_event_templates' => $this->autoSchedulerJson['day_event_templates'] ?? [],
        ];
    }

    /**
     * @param list<array<string, mixed>> $shiftTypesJson
     * @param list<array<string, mixed>> $staffingRulesJson
     * @param list<array<string, mixed>> $weekTemplatesJson
     * @param list<array<string, mixed>> $recurringPatternsJson
     * @param list<array<string, mixed>> $rollingRotationsJson
     * @param ?array<string, mixed>      $autoSchedulerJson
     */
    public function updatePayload(
        array $shiftTypesJson,
        array $staffingRulesJson,
        array $weekTemplatesJson,
        array $recurringPatternsJson,
        array $rollingRotationsJson,
        ?array $autoSchedulerJson = null,
        ?\DateTimeImmutable $updatedAt = null,
    ): void {
        $this->shiftTypesJson = $shiftTypesJson;
        $this->staffingRulesJson = $staffingRulesJson;
        $this->weekTemplatesJson = $weekTemplatesJson;
        $this->recurringPatternsJson = $recurringPatternsJson;
        $this->rollingRotationsJson = $rollingRotationsJson;
        $this->autoSchedulerJson = $autoSchedulerJson;
        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
