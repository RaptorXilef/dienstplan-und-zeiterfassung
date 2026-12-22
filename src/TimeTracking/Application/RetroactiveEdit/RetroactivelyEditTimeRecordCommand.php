<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\RetroactiveEdit;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;

final readonly class RetroactivelyEditTimeRecordCommand
{
    /**
     * @param list<array{start: string, end: string, workLocation?: ?WorkLocation, endsNextDay?: bool}> $additionalBlocks
     */
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public string $workDateIso,
        public string $block1Start,
        public string $block1End,
        public ?string $block2Start,
        public ?string $block2End,
        public int $stampedBreakMinutes,
        public string $reason,
        public AuthenticatedActorInterface $actor,
        public ?WorkLocation $block1WorkLocation = null,
        public ?WorkLocation $block2WorkLocation = null,
        public array $additionalBlocks = [],
        public bool $block1EndsNextDay = false,
        public bool $block2EndsNextDay = false,
    ) {
    }
}
