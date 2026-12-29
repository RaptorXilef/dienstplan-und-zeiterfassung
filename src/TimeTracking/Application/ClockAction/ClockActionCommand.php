<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\ClockAction;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\PunchAction;

final readonly class ClockActionCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public PunchAction $action,
        public AuthenticatedActorInterface $actor,
        public ?BillingTimeChoice $billingStartChoice = null,
        public ?BillingTimeChoice $billingEndChoice = null,
        public bool $spontaneousOvertimeWithoutBreak = false,
        public ?string $spontaneousOvertimeReason = null,
        public ?string $earlyStartReasonPreset = null,
        public ?string $earlyStartReason = null,
        public ?string $spontaneousOvertimeReasonPreset = null,
        public ?WorkLocation $workLocation = null,
        public bool $isKioskRequest = false,
        public ?string $targetRecordId = null,
    ) {
    }
}
