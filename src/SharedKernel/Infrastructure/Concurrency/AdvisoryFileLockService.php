<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Concurrency;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shared-hosting-safe non-blocking advisory lock backed by native PHP flock().
 */
final readonly class AdvisoryFileLockService
{
    public function __construct(
        #[Autowire(param: 'app.lock_storage_dir')]
        private string $lockDir,
    ) {
    }

    public function tryAcquire(string $lockName): ?AdvisoryLockHandle
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9._-]+/', '_', trim($lockName));
        if (!is_string($sanitized) || $sanitized === '') {
            $sanitized = 'default';
        }

        if (!is_dir($this->lockDir) && !@mkdir($this->lockDir, 0775, true) && !is_dir($this->lockDir)) {
            return null;
        }

        $lockPath = rtrim($this->lockDir, '/\\').DIRECTORY_SEPARATOR.$sanitized.'.lock';
        $handle = @fopen($lockPath, 'c+');
        if (!is_resource($handle)) {
            return null;
        }

        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            @fclose($handle);

            return null;
        }

        return new AdvisoryLockHandle($handle);
    }
}
