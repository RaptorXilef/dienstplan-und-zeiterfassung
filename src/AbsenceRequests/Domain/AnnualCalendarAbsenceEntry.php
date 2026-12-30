<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class AnnualCalendarAbsenceEntry
{
    public const string CATEGORY_URLAUB = 'urlaub';
    public const string CATEGORY_AZV = 'azv';
    public const string CATEGORY_RT = 'rt';
    public const string CATEGORY_OVERTIME_REDUCTION = 'overtime_reduction';
    public const string CATEGORY_BU = 'bu';
    public const string CATEGORY_CUSTOM = 'custom';
    public const string CATEGORY_SICK = 'sick';
    public const string CATEGORY_ABSENT_NEUTRAL = 'absent_neutral';

    public function __construct(
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaId,
        public ?string $areaName,
        public string $category,
        public string $typeLabel,
        public string $shortCode,
        public bool $isPending,
        public bool $isSick,
        public bool $isQuotaRelevant,
        public bool $recordedByManagement = false,
        public string $confirmationStatus = AbsenceEmployeeConfirmationStatus::NotRequired->value,
        public string $confirmationLabel = '',
        public ?string $hourlyWindow = null,
        public ?string $requestId = null,
    ) {
    }
}
