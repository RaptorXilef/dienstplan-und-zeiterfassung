<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class RollingAccounts
{
    public float $vacationDays;
    public float $azvDays;
    public float $regenerationDays;

    public function __construct(
        float $vacationDays = 0.0,
        float $azvDays = 0.0,
        float $regenerationDays = 0.0,
    ) {
        $this->vacationDays = self::roundTwoDecimals($vacationDays);
        $this->azvDays = self::roundTwoDecimals($azvDays);
        $this->regenerationDays = self::roundTwoDecimals($regenerationDays);
    }

    public function deduct(
        float $vacationUsed,
        float $azvUsed,
        float $regenerationUsed,
    ): self {
        return new self(
            vacationDays: $this->vacationDays - $vacationUsed,
            azvDays: $this->azvDays - $azvUsed,
            regenerationDays: $this->regenerationDays - $regenerationUsed,
        );
    }

    private static function roundTwoDecimals(float $value): float
    {
        if (!is_finite($value)) {
            throw new \InvalidArgumentException('Rolling account value must be finite.');
        }

        $rounded = round($value, 2);

        return $rounded === 0.0 ? 0.0 : $rounded;
    }
}
