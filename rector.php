<?php

// SPDX-License-Identifier: UNLICENSED

/**
 * Konfigurationsdatei für Rector PHP (v2.4+).
 *
 * Automatisiert die Code-Modernisierung und Refactoring-Prozesse, um den
 * PHP 8.3 Standard (Produktion) sowie höchste Typsicherheit zu gewährleisten.
 *
 * Path: rector.php
 */

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\PostRector\Rector\NameImportingPostRector;
use Rector\PostRector\Rector\UnusedImportRemovingPostRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\DeclareStrictTypesRector;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    // 1. Pfade definieren
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/public',
        __DIR__ . '/config',
    ])

    // Expliziter Autoloader-Pfad für maximale Stabilität
    ->withAutoloadPaths([
        __DIR__ . '/vendor/autoload.php',
    ])

    // WICHTIG: Zwingt Rector auf PHP 8.3, auch wenn es in deiner PHP 8.6 Umgebung läuft!
    // Schützt die Produktivumgebung vor Fatal Errors durch zu neue Syntax.
    ->withPhpVersion(PhpVersion::PHP_83)

    // 2. Regel-Sets für High-End Qualität
    ->withPhpSets() // Liest automatisch PHP 8.3 aus deiner composer.json
    ->withComposerBased(
        phpunit: true, // Erkennt automatisch PHPUnit 12.5 inkl. Code-Quality & Attribute-Migration
    )
    ->withPreparedSets(
        deadCode: true, // Entfernt unnötigen Ballast
        codeQuality: true, // Schreibt sauberen Code (inkl. instanceof & earlyReturn)
        codingStyle: true, // Modernisiert Code-Stil & Schreibweisen
        typeDeclarations: true, // Maximale Typsicherheit (hilft PHPStan Level max)
        privatization: true, // Macht alles privat, was nicht öffentlich sein muss
    )

    // 3. Einzelregeln (Explizit für strikte Konstruktoren)
    ->withRules([
        DeclareStrictTypesRector::class,
    ])

    // 4. Code-Stil & Import Management
    ->withImportNames(
        importShortClasses: false, // Verhindert Namenskollisionen
        removeUnusedImports: false // Wird unten über Skip zusätzlich abgesichert
    )

    // 5. Performance & Cache
    ->withParallel()
    ->withCache('.cache/rector')

    // 6. Sicherheits-Skips (Deine "Battle-Scars" Schutzregeln)
    ->withSkip([
        // Korrekter Pfad für PHPUnit Regeln (verhindert Konflikte mit $this vs static)
        // PreferPHPUnitThisCallRector::class,
        //     use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;

        // Verhindert das Löschen der Konstruktor-Parameter (Named Arguments Fix)
        RemoveUnusedPromotedPropertyRector::class,

        // Verhindert das "Narrowing" (Löschen) von Properties in Tests
        // 'Rector\Php80\Rector\Class_\NarrowUnusedSetUpDefinedPropertyRector',

        // Verhindert das Löschen von eigentlich benötigten Imports
        UnusedImportRemovingPostRector::class,

        // SHADOWING-MOCKING SCHUTZ:
        // Verhindert, dass Rector 'use function' einfügt und das Mocking hebelt
        NameImportingPostRector::class => [
            // Beispiel: __DIR__ . '/src/Security/MyService.php',
        ],
    ]);
