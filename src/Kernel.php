<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                // Enable Doctrine ORM's schema editor API globally until doctrine/doctrine-bundle
                // exposes a native YAML option in doctrine.yaml (prevents ORM 4.0 deprecation in SchemaTool).
                if ($container->hasDefinition('doctrine.orm.default_configuration')) {
                    $container->getDefinition('doctrine.orm.default_configuration')
                        ->addMethodCall('setUseSchemaEditorApi', [true]);
                }
            }
        });
    }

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
        foreach ([$_SERVER['TEST_TOKEN'] ?? null, $_ENV['TEST_TOKEN'] ?? null, getenv('TEST_TOKEN')] as $candidate) {
            if (!is_string($candidate) && !is_int($candidate)) {
                continue;
            }

            $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) $candidate));
            if (is_string($sanitized) && $sanitized !== '') {
                return $sanitized;
            }
        }

        return '';
    }
}
