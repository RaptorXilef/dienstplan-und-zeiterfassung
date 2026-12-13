<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'employee_week_entries')]
#[ORM\UniqueConstraint(name: 'uniq_emp_week_facility_year_week_staff', columns: ['facility_id', 'planning_year', 'week_number', 'staff_id'])]
#[ORM\Index(name: 'idx_emp_week_facility_year_week', columns: ['facility_id', 'planning_year', 'week_number'])]
#[ORM\Index(name: 'idx_emp_week_facility_year_staff', columns: ['facility_id', 'planning_year', 'staff_id'])]
class EmployeeWeekEntryEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'planning_year', type: Types::SMALLINT)]
    private int $planningYear;

    #[ORM\Column(name: 'week_number', type: Types::SMALLINT)]
    private int $weekNumber;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'weekly_work_days_override', type: Types::SMALLINT, nullable: true)]
    private ?int $weeklyWorkDaysOverride;

    #[ORM\Column(name: 'extra_row_visible', type: Types::BOOLEAN)]
    private bool $extraRowVisible;

    /**
     * @var array<int, array<string, mixed>>
     */
    #[ORM\Column(name: 'days_data', type: Types::JSON)]
    private array $daysData;

    /**
     * @param array<int, array<string, mixed>> $daysData
     */
    public function __construct(
        string $id,
        FacilityId $facilityId,
        int $planningYear,
        int $weekNumber,
        StaffId $staffId,
        ?int $weeklyWorkDaysOverride,
        bool $extraRowVisible,
        array $daysData,
    ) {
        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->planningYear = $planningYear;
        $this->weekNumber = $weekNumber;
        $this->staffId = $staffId->toString();
        $this->weeklyWorkDaysOverride = $weeklyWorkDaysOverride;
        $this->extraRowVisible = $extraRowVisible;
        $this->daysData = $daysData;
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

    public function getWeekNumber(): int
    {
        return $this->weekNumber;
    }

    public function getStaffId(): StaffId
    {
        return StaffId::fromString($this->staffId);
    }

    public function getStaffIdString(): string
    {
        return $this->staffId;
    }

    public function getWeeklyWorkDaysOverride(): ?int
    {
        return $this->weeklyWorkDaysOverride;
    }

    public function isExtraRowVisible(): bool
    {
        return $this->extraRowVisible;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDaysData(): array
    {
        return $this->daysData;
    }

    /**
     * @param array<int, array<string, mixed>> $daysData
     */
    public function update(
        ?int $weeklyWorkDaysOverride,
        bool $extraRowVisible,
        array $daysData,
    ): void {
        $this->weeklyWorkDaysOverride = $weeklyWorkDaysOverride;
        $this->extraRowVisible = $extraRowVisible;
        $this->daysData = $daysData;
    }
}
