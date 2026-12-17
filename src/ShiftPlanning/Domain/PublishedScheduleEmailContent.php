<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\SchedulePublishEmailScope;

final readonly class PublishedScheduleEmailContent
{
    public function __construct(
        public string $textBody,
        public string $htmlBody,
        public SchedulePublishEmailScope $appliedScope,
    ) {
    }
}
