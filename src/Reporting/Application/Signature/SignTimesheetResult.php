<?php

declare(strict_types=1);

namespace App\Reporting\Application\Signature;

use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;

final readonly class SignTimesheetResult
{
    public function __construct(
        public TimesheetSignatureEntity $signature,
        public bool $alreadySigned,
        public bool $wasResignAfterChange,
    ) {
    }
}
