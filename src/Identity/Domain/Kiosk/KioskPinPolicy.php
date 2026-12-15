<?php

declare(strict_types=1);

namespace App\Identity\Domain\Kiosk;

final readonly class KioskPinPolicy
{
    public const int MIN_LENGTH = 4;
    public const int MAX_LENGTH = 12;

    public function validate(string $pin): void
    {
        if ($pin === '') {
            throw new \InvalidArgumentException('Bitte geben Sie eine Kiosk-PIN ein.');
        }

        if (!ctype_digit($pin)) {
            throw new \InvalidArgumentException('Die Kiosk-PIN darf ausschliesslich aus Ziffern (0-9) bestehen.');
        }

        $length = strlen($pin);
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Die Kiosk-PIN muss zwischen %d und %d Ziffern lang sein.', self::MIN_LENGTH, self::MAX_LENGTH));
        }
    }

    public function isValid(string $pin): bool
    {
        try {
            $this->validate($pin);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
