<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum WorkLocation: string
{
    case OnSite = 'on_site';
    case Remote = 'remote';

    public function label(): string
    {
        return match ($this) {
            self::OnSite => 'Vor Ort',
            self::Remote => 'Homeoffice / Telearbeit',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::OnSite => 'Vor Ort',
            self::Remote => 'HO',
        };
    }

    public function isRemote(): bool
    {
        return $this === self::Remote;
    }

    public static function fromStringOrDefault(?string $raw, self $default = self::OnSite): self
    {
        if ($raw === null) {
            return $default;
        }

        return self::tryFrom(trim($raw)) ?? $default;
    }
}
