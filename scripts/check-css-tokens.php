<?php

declare(strict_types=1);

/**
 * Statischer CSS-Token-Guardrail fuer Web-Stylesheets unter assets/styles/*.css.
 *
 * Prueft (gemaess Variante-A-Designsystem):
 * - Regel A: Kein !important in irgendeiner Datei unter assets/styles/*.css.
 * - Regel B: Keine hartcodierten Hex-Farben ausserhalb von assets/styles/tokens.css
 *            (einzige dokumentierte Ausnahme: #ffffff, #000000, #94a3b8 innerhalb
 *            von @media print in assets/styles/print.css fuer kontrastreichen Druck).
 * - Regel C: Alle var(--...) Referenzen muessen in tokens.css oder in der
 *            dokumentierten Runtime-Allowlist definiert sein.
 * - Regel D: Keine neuen --* Custom-Property-Definitionen ausserhalb von tokens.css.
 *
 * Dompdf-Stylesheets (src/Reporting/Infrastructure/Pdf/pdf-document.css) bleiben
 * bewusst ausgeschlossen (reines CSS 2.1 ohne Custom Properties).
 */

$root = dirname(__DIR__);
$stylesDir = $root.'/assets/styles';
$tokensFile = $stylesDir.'/tokens.css';

if (!is_file($tokensFile)) {
    fwrite(STDERR, "[ERROR] assets/styles/tokens.css nicht gefunden.\n");
    exit(1);
}

/**
 * Entfernt CSS-Blockkommentare unter Beibehaltung aller Zeilenumbrueche,
 * damit Zeilennummern fuer Fehlermeldungen exakt bleiben.
 */
$stripComments = static function (string $css): string {
    return preg_replace_callback(
        '/\/\*.*?\*\//s',
        static fn (array $match): string => str_repeat("\n", substr_count($match[0], "\n")),
        $css,
    ) ?? $css;
};

// Dynamische Laufzeit-Custom-Properties (gesetzt via TypeScript / ScheduleCodeStylesheetBuilder)
$runtimeAllowlist = [
    '--code-fg',
    '--code-bg',
    '--note-tint',
];

// Kontrast-Ausnahme ausschliesslich fuer @media print in assets/styles/print.css
$printMediaHexAllowlist = [
    '#ffffff',
    '#000000',
    '#94a3b8',
];

$tokensRaw = file_get_contents($tokensFile);
if ($tokensRaw === false) {
    fwrite(STDERR, "[ERROR] Konnte assets/styles/tokens.css nicht lesen.\n");
    exit(1);
}

$tokensStripped = $stripComments($tokensRaw);
preg_match_all('/(?:^|[{;\s])(--[a-zA-Z0-9_-]+)\s*:/m', $tokensStripped, $tokenMatches);
$definedTokens = array_values(array_unique($tokenMatches[1]));

if ($definedTokens === []) {
    fwrite(STDERR, "[ERROR] Keine Custom Properties (--*) in assets/styles/tokens.css gefunden.\n");
    exit(1);
}

/** @var array<string, true> $allowedTokens */
$allowedTokens = [];
foreach ($definedTokens as $token) {
    $allowedTokens[$token] = true;
}
foreach ($runtimeAllowlist as $token) {
    $allowedTokens[$token] = true;
}

$cssFiles = glob($stylesDir.'/*.css');
if ($cssFiles === false || $cssFiles === []) {
    fwrite(STDERR, "[ERROR] Keine CSS-Dateien in assets/styles/ gefunden.\n");
    exit(1);
}
sort($cssFiles);

$errors = 0;

$reportError = static function (string $relPath, int $line, string $message) use (&$errors): void {
    ++$errors;
    echo sprintf("[ERROR] %s:%d - %s\n", $relPath, $line, $message);
};

foreach ($cssFiles as $filePath) {
    $relPath = str_replace('\\', '/', ltrim(str_replace($root, '', $filePath), '/\\'));
    $baseName = basename($filePath);
    $isTokensCss = $baseName === 'tokens.css';
    $isPrintCss = $baseName === 'print.css';

    $rawContent = file_get_contents($filePath);
    if ($rawContent === false) {
        $reportError($relPath, 1, 'Datei konnte nicht gelesen werden.');
        continue;
    }

    $stripped = $stripComments($rawContent);
    $lines = preg_split("/\r\n|\r|\n/", $stripped) ?: [];

    $braceDepth = 0;
    $printMediaDepth = null;
    $pendingPrintMedia = false;
    $inPropertyValue = false;

    foreach ($lines as $index => $line) {
        $lineNo = $index + 1;
        $lineInPrintMedia = $printMediaDepth !== null;

        if ($isPrintCss && $printMediaDepth === null && preg_match('/@media\b[^{]*\bprint\b/i', $line) === 1) {
            $pendingPrintMedia = true;
        }

        // Regel A: Kein !important in irgendeiner Web-CSS-Datei
        if (preg_match('/!\s*important\b/i', $line) === 1) {
            $reportError($relPath, $lineNo, 'Unzulaessige !important-Deklaration gefunden.');
        }

        // Regel C: Alle var(--...) Referenzen muessen bekannt sein
        if (preg_match_all('/var\(\s*(--[a-zA-Z0-9_-]+)/', $line, $varMatches) > 0) {
            foreach ($varMatches[1] as $varName) {
                if (!isset($allowedTokens[$varName])) {
                    $reportError(
                        $relPath,
                        $lineNo,
                        sprintf('Unbekannte CSS-Variable "%s" (nicht in tokens.css oder Runtime-Allowlist definiert).', $varName),
                    );
                }
            }
        }

        // Regel D: Keine neuen --* Definitionen ausserhalb von tokens.css
        if (!$isTokensCss && preg_match_all('/(?:^|[{;])\s*(--[a-zA-Z0-9_-]+)\s*:/', $line, $defMatches) > 0) {
            foreach ($defMatches[1] as $definedName) {
                $reportError(
                    $relPath,
                    $lineNo,
                    sprintf('Neue Custom Property "%s" ausserhalb von assets/styles/tokens.css definiert.', $definedName),
                );
            }
        }

        // Klammer-Tiefe aktualisieren (vor Hex-Pruefung, damit Einzeiler wie "@media print { body { color: #000000; } }" korrekt erfasst werden)
        $lineLength = strlen($line);
        for ($i = 0; $i < $lineLength; ++$i) {
            $ch = $line[$i];
            if ($ch === '{') {
                ++$braceDepth;
                if ($pendingPrintMedia) {
                    $printMediaDepth = $braceDepth;
                    $pendingPrintMedia = false;
                    $lineInPrintMedia = true;
                }
            } elseif ($ch === '}') {
                --$braceDepth;
                if ($printMediaDepth !== null && $braceDepth < $printMediaDepth) {
                    $printMediaDepth = null;
                }
            }
        }

        // Regel B: Keine hartcodierten Hex-Farben ausserhalb von tokens.css
        if (!$isTokensCss) {
            $valueSegments = [];

            if ($inPropertyValue) {
                $valueSegments[] = $line;
                if (str_contains($line, ';') || str_contains($line, '}')) {
                    $inPropertyValue = false;
                }
            } else {
                // Deklarationswerte erkennen (auch innerhalb von Einzeilern wie ".foo { color: #fff; }")
                $declSource = $line;
                $openBracePos = strrpos($line, '{');
                if ($openBracePos !== false) {
                    $declSource = substr($line, $openBracePos + 1);
                }

                $trimmedDecl = trim($declSource);
                if (
                    $trimmedDecl !== ''
                    && !str_starts_with($trimmedDecl, '@')
                    && preg_match('/^(?:--)?[a-zA-Z][a-zA-Z0-9-]*\s*:(.*)$/', $trimmedDecl, $declMatch) === 1
                ) {
                    $afterColon = $declMatch[1];
                    // Pseudo-Selektor-Zeilen (z. B. "a:hover,") ausschliessen
                    $looksLikeSelector = !str_contains($afterColon, ';')
                        && !str_contains($afterColon, '(')
                        && !str_contains($afterColon, '#')
                        && str_ends_with(rtrim($afterColon), ',');

                    if (!$looksLikeSelector) {
                        $valueSegments[] = $afterColon;
                        if (!str_contains($afterColon, ';') && !str_contains($afterColon, '}')) {
                            $inPropertyValue = true;
                        }
                    }
                }
            }

            foreach ($valueSegments as $segment) {
                if (preg_match_all('/(?<![a-zA-Z0-9_-])#(?:[0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{4}|[0-9a-fA-F]{3})(?![a-zA-Z0-9_-])/', $segment, $hexMatches) > 0) {
                    foreach ($hexMatches[0] as $hexColor) {
                        $normalizedHex = strtolower($hexColor);
                        if ($isPrintCss && $lineInPrintMedia && in_array($normalizedHex, $printMediaHexAllowlist, true)) {
                            continue;
                        }
                        $reportError(
                            $relPath,
                            $lineNo,
                            sprintf('Hartcodierte Hex-Farbe "%s" gefunden (bitte Variante-A-Token aus tokens.css verwenden).', $hexColor),
                        );
                    }
                }
            }
        }
    }
}

echo sprintf(
    "Gepruefte CSS-Dateien: %d | Tokens: %d (+%d Runtime) | Fehler: %d\n",
    count($cssFiles),
    count($definedTokens),
    count($runtimeAllowlist),
    $errors,
);

exit($errors > 0 ? 1 : 0);
