<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeePeriodSchedule;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class BuildEmployeePeriodScheduleQuery
{
    public const string PRESET_1W = '1w';
    public const string PRESET_4W = '4w';
    public const string PRESET_MONTH = 'month';
    public const string PRESET_QUARTER = 'quarter';

    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public ?string $fromDate,
        public ?string $toDate,
        public ?string $preset,
        public ?int $year,
        public ?string $referenceDate,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
