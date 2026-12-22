<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

use App\SharedKernel\Domain\StaffId;

final readonly class ApprovedAbsenceBadge
{
    public const string CATEGORY_SICK = 'sick';
    public const string CATEGORY_VACATION = 'vacation';
    public const string CATEGORY_AZV = 'azv';
    public const string CATEGORY_RT = 'rt';
    public const string CATEGORY_BU = 'bu';
    public const string CATEGORY_CUSTOM = 'custom';
    public const string CATEGORY_OVERTIME_REDUCTION = 'overtime_reduction';

    public const string SOURCE_REQUEST = 'request';
    public const string SOURCE_SICK_WIZARD = 'sick_wizard';

    public function __construct(
        public string $date,
        public StaffId $staffId,
        public string $category,
        public string $label,
        public string $rangeFrom,
        public string $rangeTo,
        public bool $isHourly = false,
        public ?string $hourlyWindow = null,
        public string $source = self::SOURCE_REQUEST,
        public bool $isSensitive = false,
    ) {
    }

    /**
     * @return array{
     *     date: string,
     *     staffId: string,
     *     category: string,
     *     label: string,
     *     rangeFrom: string,
     *     rangeTo: string,
     *     isHourly: bool,
     *     hourlyWindow: ?string,
     *     source: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'staffId' => $this->staffId->toString(),
            'category' => $this->category,
            'label' => $this->label,
            'rangeFrom' => $this->rangeFrom,
            'rangeTo' => $this->rangeTo,
            'isHourly' => $this->isHourly,
            'hourlyWindow' => $this->hourlyWindow,
            'source' => $this->source,
        ];
    }
}
