<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        $configured = $_ENV['APP_TIMEZONE'] ?? $_SERVER['APP_TIMEZONE'] ?? 'Europe/Berlin';
        $timezone = is_string($configured) ? trim($configured) : '';
        if ($timezone === '' || !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $timezone = 'Europe/Berlin';
        }

        date_default_timezone_set($timezone);

        parent::boot();
    }
}
