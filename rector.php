<?php

// SPDX-License-Identifier: UNLICENSED

/**
 * Konfigurationsdatei fuer Rector PHP (v2.9+).
 *
 * Automatisiert die Code-Modernisierung und Refactoring-Prozesse, um den
 * PHP 8.3 Standard (Produktion: Shared Webhosting / VServer), Symfony 7.4 LTS und Doctrine ORM 3.3+
 * sicher und ohne Risiko fuer Proxies, DI oder Deptrac-Schichtgrenzen zu pruefen.
 *
 * Path: rector.php
 */

declare(strict_types=1);

use Rector\CodeQuality\Rector\Class_\ConvertStaticToSelfRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\DeadCode\Rector\Property\RemoveDefaultValueFromAssignedPropertyRector;
use Rector\Doctrine\Orm37\Rector\MethodCall\DoctrineQueryBuilderSortDirectionRector;
use Rector\PostRector\Rector\NameImportingPostRector;
use Rector\PostRector\Rector\UnusedImportRemovingPostRector;
use Rector\Symfony\CodeQuality\Rector\Class_\EventSubscriberToAttributeRector;
use Rector\Symfony\Symfony73\Rector\Class_\GetFiltersAndFunctionsToAsTwigAttributeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    // 1. Pfade definieren (nur src/ und tests/, niemals Symfony Flex-Dateien in config/ oder public/)
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])

    // Expliziter Autoloader-Pfad fuer maximale Stabilitaet
    ->withAutoloadPaths([
        __DIR__ . '/vendor/autoload.php',
    ])

    // WICHTIG: Zwingt Rector auf PHP 8.3, auch wenn lokal PHP 8.5/8.6 laeuft!
    // Schuetzt die Produktivumgebung (PHP 8.3) vor Fatal Errors durch zu neue Syntax.
    ->withPhpVersion(PhpVersion::PHP_83)

    // 2. Regel-Sets fuer hohe Code-Qualitaet auf PHP 8.3, Symfony 7.4, Doctrine ORM 3.3+ und PHPUnit 12
    ->withPhpSets(php83: true)
    ->withComposerBased(
        phpunit: true,
        symfony: true,
        doctrine: true,
    )
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        privatization: true,
    )

    // 3. Code-Stil & Import Management
    ->withImportNames(
        importShortClasses: false, // Verhindert Namenskollisionen
        removeUnusedImports: false, // Wird unten ueber Skip zusaetzlich abgesichert (PHP-CS-Fixer uebernimmt Imports)
    )

    // 4. Performance & Cache (.cache/ steht in .gitignore)
    ->withParallel()
    ->withCache('.cache/rector')

    // 5. Sicherheits-Skips fuer Symfony 7.4, Doctrine ORM 3.3+, PHP 8.3 und Deptrac
    ->withSkip([
        // Symfony Flex-verwaltete Bootstrap-Datei in tests/ unberuehrt lassen
        __DIR__ . '/tests/bootstrap.php',

        // Verhindert das Loeschen von Konstruktor-Parametern (Named Arguments Schutz)
        RemoveUnusedPromotedPropertyRector::class,

        // Verhindert das Loeschen von benoetigten Imports (PHP-CS-Fixer bereinigt echte ungenutzte Imports)
        UnusedImportRemovingPostRector::class,

        // Schuetzt Doctrine ORM 3.3+ / PHP 8.3: kein Umschreiben von 'ASC'/'DESC' auf PHP-8.6-\SortDirection
        DoctrineQueryBuilderSortDirectionRector::class,

        // Schuetzt Doctrine ORM 3.3 Entities vor dem Entfernen expliziter "= null"-Defaults (Proxy-/Hydration-Sicherheit)
        RemoveDefaultValueFromAssignedPropertyRector::class,

        // Belaesst idiomatisches "$x !== null" statt ~200x "instanceof" mit neuen Cross-Layer-Imports (Deptrac-Schutz)
        ExplicitNullableObjectInstanceRector::class,

        // Belaesst Symfony Controller-Rueckgabetypen bei ": Response" statt starrem ": RedirectResponse"
        NarrowObjectReturnTypeRector::class,

        // Belaesst explizite EventSubscriberInterface::getSubscribedEvents()-Prioritaetstabellen
        EventSubscriberToAttributeRector::class,

        // Belaesst klassische Twig AbstractExtension-Klassen stabil
        GetFiltersAndFunctionsToAsTwigAttributeRector::class,

        // Belaesst Symfony WebTestCase/KernelTestCase-Standard "static::getContainer()" in Tests
        ConvertStaticToSelfRector::class,

        // Verhindert rein stilistisches Umsortieren benannter Argumente
        SortCallLikeNamedArgsRector::class,

        // SHADOWING-MOCKING SCHUTZ:
        // Verhindert, dass Rector 'use function' einfuegt und das Mocking aushebelt
        NameImportingPostRector::class => [
            // Beispiel: __DIR__ . '/src/Security/MyService.php',
        ],
    ]);
