<?php

declare(strict_types=1);

namespace App\Reporting\Application\WeeklySchedulePdf;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class BuildWeeklySchedulePdfQuery
{
    public const string MODE_NORMAL = 'normal';
    public const string MODE_SIMPLE = 'simple';

    public const string SOURCE_DRAFT = 'draft';
    public const string SOURCE_PUBLISHED = 'published';

    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public int $weekNumber,
        public AuthenticatedActorInterface $actor,
        public string $mode = self::MODE_NORMAL,
        public string $source = self::SOURCE_DRAFT,
        public ?AreaId $selectedAreaId = null,
        public ?int $requestedDetailLevel = null,
        public bool $showWeekend = false,
        public bool $useShortNames = false,
        public bool $personalOnly = false,
        public ?StaffId $targetStaffId = null,
    ) {
    }
}
