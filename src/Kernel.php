<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function getCacheDir(): string
    {
        $baseCacheDir = parent::getCacheDir();
        if ($this->environment !== 'test') {
            return $baseCacheDir;
        }

        $testToken = $this->resolveSanitizedTestToken();
        if ($testToken === '') {
            return $baseCacheDir;
        }

        return $baseCacheDir.'_w'.$testToken;
    }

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

    private function resolveSanitizedTestToken(): string
    {
        $raw = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        if (!is_string($raw)) {
            return '';
        }

        $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', trim($raw));

        return is_string($sanitized) ? $sanitized : '';
    }
}
