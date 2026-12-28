<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration())
    ->addPathToScan(__DIR__.'/migrations', isDev: false)
    ->addPathToExclude(__DIR__.'/scripts')
    // PHPStan custom usage provider relies on nikic/php-parser bundled inside phpstan/phpstan.
    ->ignoreErrorsOnPath(__DIR__.'/tests/PHPStan', [ErrorType::SHADOW_DEPENDENCY])
    // Optional EXIF orientation support; guarded by function_exists('exif_read_data') in AvatarImageProcessor.
    ->ignoreErrorsOnExtension('ext-exif', [ErrorType::SHADOW_DEPENDENCY])
    // Optional OPcache invalidation after /deploy cache clear; guarded by function_exists('opcache_reset') in SymfonyCacheClearer.
    ->ignoreErrorsOnExtension('ext-zend-opcache', [ErrorType::SHADOW_DEPENDENCY])
    // Required at runtime by dompdf/dompdf; only direct PHP symbol reference in tests is DOMElement.
    ->ignoreErrorsOnExtension('ext-dom', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Required runtime extension for Symfony transliteration and shared hosting compatibility.
    ->ignoreErrorsOnExtension('ext-iconv', [ErrorType::UNUSED_DEPENDENCY])
    // Transitive polyfill required by doctrine/orm >= 3.7 for PHP 8.6 \SortDirection enum on PHP 8.3-8.5.
    ->ignoreErrorsOnPackage('symfony/polyfill-php86', [ErrorType::SHADOW_DEPENDENCY])
    // Runtime .env loader (bin/console, public/index.php); direct class import only in tests/bootstrap.php.
    ->ignoreErrorsOnPackage('symfony/dotenv', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Symfony DI runtime provider for HttpClientInterface; direct imports only in MailDriversUnitTest.
    ->ignoreErrorsOnPackage('symfony/http-client', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Runtime bundles, plugins, and configuration-driven packages without direct PHP symbol imports in src/.
    ->ignoreErrorsOnPackage('doctrine/doctrine-migrations-bundle', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('pentatrion/vite-bundle', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/apache-pack', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/flex', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/monolog-bundle', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/runtime', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/twig-bundle', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/validator', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/yaml', [ErrorType::UNUSED_DEPENDENCY])
;
