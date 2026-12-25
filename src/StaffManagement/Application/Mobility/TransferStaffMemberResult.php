<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffTransferRecord;

final readonly class TransferStaffMemberResult
{
    public function __construct(
        public StaffTransferRecord $transfer,
        public StaffMemberRecord $closedSourceStaff,
        public StaffMemberRecord $successorStaff,
        public bool $userRelinkedImmediately,
        public bool $userRelinkDeferred,
    ) {
    }
}
