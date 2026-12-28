<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\SystemOperations;

use App\Identity\Application\SystemOperations\ApplicationCacheClearerInterface;
use App\Identity\Application\SystemOperations\CacheClearResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\CacheClearer\Psr6CacheClearer;

final readonly class SymfonyCacheClearer implements ApplicationCacheClearerInterface
{
    public function __construct(
        #[Autowire(service: 'cache.global_clearer')]
        private Psr6CacheClearer $globalCacheClearer,
        #[Autowire(param: 'kernel.cache_dir')]
        private string $cacheDir,
    ) {
    }

    public function clear(): CacheClearResult
    {
        $this->globalCacheClearer->clear($this->cacheDir);

        $removedFiles = 0;
        $safeSubdirectories = ['twig', 'http_cache'];

        foreach ($safeSubdirectories as $subdirectory) {
            $path = $this->cacheDir.DIRECTORY_SEPARATOR.$subdirectory;
            if (is_dir($path)) {
                $removedFiles += $this->removeDirectoryContents($path);
            }
        }

        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return new CacheClearResult(
            clearedPools: ['cache.app', 'cache.system', 'psr6.global'],
            removedFilesCount: $removedFiles,
        );
    }

    private function removeDirectoryContents(string $directory): int
    {
        $removed = 0;
        $entries = @scandir($directory);
        if ($entries === false) {
            return 0;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = $directory.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($fullPath) && !is_link($fullPath)) {
                $removed += $this->removeDirectoryContents($fullPath);
                @rmdir($fullPath);
            } elseif (is_file($fullPath) || is_link($fullPath)) {
                if (@unlink($fullPath)) {
                    ++$removed;
                }
            }
        }

        return $removed;
    }
}
