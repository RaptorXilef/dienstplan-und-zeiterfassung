<?php

declare(strict_types=1);

namespace App\Reporting\Application\Signature;

use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Domain\TimesheetSignatureStatus;

final readonly class TimesheetSignatureSummaryView
{
    public function __construct(
        public TimesheetSignatureStatus $status,
        public bool $canSign,
        public bool $canViewSignatureDetails,
        public bool $isHiddenByOrgPolicy = false,
        public ?string $signerNameSnapshot = null,
        public ?string $signedAtFormatted = null,
        public ?string $signedTimezone = null,
        public ?string $shortHash = null,
        public ?string $fullHash = null,
        public ?TimesheetSignatureMode $signatureMode = null,
        public ?string $typedName = null,
        public bool $hasImage = false,
        public ?int $revision = null,
        public ?string $confirmationText = null,
        public ?string $signatureImageFilename = null,
        public ?string $signedAtUtcFormatted = null,
        public ?string $snapshotVersion = null,
        public ?string $signatureImageDataUri = null,
    ) {
    }
}
