<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$strict = in_array('--strict', array_slice($argv, 1), true);
$skipDirs = ['vendor', 'node_modules', 'var', '.git', 'build', '.cache'];

$dirIterator = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
$filter = new RecursiveCallbackFilterIterator(
    $dirIterator,
    static function (SplFileInfo $current) use ($skipDirs): bool {
        if ($current->isDir() && in_array($current->getFilename(), $skipDirs, true)) {
            return false;
        }

        return true;
    },
);

$files = [];
foreach (new RecursiveIteratorIterator($filter) as $file) {
    /** @var SplFileInfo $file */
    if ($file->isFile() && $file->getFilename() === '.htaccess') {
        $files[] = $file->getPathname();
    }
}
sort($files);

if ($files === []) {
    echo "Keine .htaccess-Dateien gefunden.\n";
    exit(0);
}

$errors = 0;
$warnings = 0;

$report = static function (string $level, string $relPath, int $line, string $msg) use (&$errors, &$warnings): void {
    if ($level === 'ERROR') {
        ++$errors;
    } else {
        ++$warnings;
    }
    echo sprintf("[%s] %s:%d - %s\n", $level, $relPath, $line, $msg);
};

$checkRegex = static function (string $rawPattern): ?string {
    $pattern = $rawPattern;
    if (strlen($pattern) >= 2 && (($pattern[0] === '"' && str_ends_with($pattern, '"')) || ($pattern[0] === "'" && str_ends_with($pattern, "'")))) {
        $pattern = substr($pattern, 1, -1);
    }
    // ASCII 0x01 als Delimiter kollidiert nicht mit /, # oder ~
    $res = @preg_match("\x01{$pattern}\x01", '');
    if ($res === false) {
        return preg_last_error_msg();
    }

    return null;
};

foreach ($files as $filePath) {
    $relPath = ltrim(str_replace($root, '', $filePath), '/\\');
    $content = (string) file_get_contents($filePath);

    if (str_starts_with($content, "\xEF\xBB\xBF")) {
        $report('ERROR', $relPath, 1, 'UTF-8 BOM gefunden (verursacht HTTP 500 in Apache).');
        $content = substr($content, 3);
    }
    if (str_contains($content, "\r\n")) {
        $report('WARN', $relPath, 1, 'CRLF-Zeilenenden gefunden; LF empfohlen.');
    }

    $rawLines = preg_split("/\r\n|\r|\n/", $content) ?: [];
    /** @var list<array{line: int, text: string}> $logicalLines */
    $logicalLines = [];
    $buffer = '';
    $bufferStartLine = 0;

    foreach ($rawLines as $idx => $rawLine) {
        $lineNo = $idx + 1;
        if ($buffer === '') {
            $bufferStartLine = $lineNo;
        }
        if (str_ends_with($rawLine, '\\') && !str_ends_with($rawLine, '\\\\')) {
            $buffer .= substr($rawLine, 0, -1);
            continue;
        }
        $buffer .= $rawLine;
        $logicalLines[] = ['line' => $bufferStartLine, 'text' => $buffer];
        $buffer = '';
    }
    if ($buffer !== '') {
        $logicalLines[] = ['line' => $bufferStartLine, 'text' => $buffer];
    }

    /** @var list<array{tag: string, line: int, modPhp: bool}> $stack */
    $stack = [];

    foreach ($logicalLines as $entry) {
        $lineNo = $entry['line'];
        $trimmed = trim($entry['text']);

        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        // Schliessendes Block-Tag: </IfModule>
        if (preg_match('/^<\/([A-Za-z][A-Za-z0-9]*)\s*>$/', $trimmed, $m)) {
            $closeTag = strtolower($m[1]);
            if ($stack === []) {
                $report('ERROR', $relPath, $lineNo, "Unerwartetes schliessendes Tag </{$m[1]}>.");
                continue;
            }
            $open = array_pop($stack);
            if ($open['tag'] !== $closeTag) {
                $report('ERROR', $relPath, $lineNo, "Tag-Konflikt: </{$m[1]}> schliesst <{$open['tag']}> aus Zeile {$open['line']}.");
            }
            continue;
        }

        // Oeffnendes Block-Tag: <IfModule mod_rewrite.c>
        if (preg_match('/^<([A-Za-z][A-Za-z0-9]*)(?:\s+([^>]*))?>$/', $trimmed, $m)) {
            $tag = strtolower($m[1]);
            $tagArgs = trim($m[2] ?? '');
            $isModPhp = $tag === 'ifmodule' && preg_match('/mod_php|php_module|sapi_apache2/i', $tagArgs) === 1;
            $stack[] = ['tag' => $tag, 'line' => $lineNo, 'modPhp' => $isModPhp];

            if (in_array($tag, ['filesmatch', 'directorymatch', 'locationmatch'], true) && $tagArgs !== '') {
                $pattern = ltrim($tagArgs, '!');
                $regexErr = $checkRegex(trim($pattern));
                if ($regexErr !== null) {
                    $report('ERROR', $relPath, $lineNo, "Ungueltiges Regex in <{$m[1]}>: {$regexErr}");
                }
            }
            continue;
        }

        // Unabgeschlossenes Tag wie "<IfModule mod_rewrite.c"
        if (str_starts_with($trimmed, '<')) {
            $report('ERROR', $relPath, $lineNo, 'Fehlerhaftes oder nicht geschlossenes Apache-Tag.');
            continue;
        }

        // Offene doppelte Anfuehrungszeichen pruefen
        $withoutQuoted = preg_replace('/"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"/', '', $trimmed) ?? $trimmed;
        if (str_contains($withoutQuoted, '"')) {
            $report('ERROR', $relPath, $lineNo, 'Nicht geschlossenes Anfuehrungszeichen (").');
            continue;
        }

        preg_match_all('/"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\']*\'|\S+/', $trimmed, $tokenMatches);
        $tokens = $tokenMatches[0];
        if ($tokens === []) {
            continue;
        }

        $directive = strtolower($tokens[0]);

        if (in_array($directive, ['php_value', 'php_flag', 'php_admin_value', 'php_admin_flag'], true)) {
            $inModPhp = false;
            foreach ($stack as $frame) {
                if ($frame['modPhp']) {
                    $inModPhp = true;
                    break;
                }
            }
            if (!$inModPhp) {
                $report('WARN', $relPath, $lineNo, "{$tokens[0]} ausserhalb von <IfModule mod_php...> verursacht HTTP 500 unter PHP-FPM/CGI.");
            }
            continue;
        }

        if ($directive === 'rewriterule') {
            if (count($tokens) < 3 || count($tokens) > 4) {
                $report('ERROR', $relPath, $lineNo, 'RewriteRule erwartet 2 oder 3 Argumente (Pattern, Substitution, [Flags]).');
                continue;
            }
            if (isset($tokens[3]) && preg_match('/^\[[^\]]+\]$/', $tokens[3]) !== 1) {
                $report('ERROR', $relPath, $lineNo, "Ungueltige RewriteRule-Flags: {$tokens[3]}");
            }
            $pattern = ltrim($tokens[1], '!');
            $regexErr = $checkRegex($pattern);
            if ($regexErr !== null) {
                $report('ERROR', $relPath, $lineNo, "Ungueltiges RewriteRule-Regex '{$tokens[1]}': {$regexErr}");
            }
            continue;
        }

        if ($directive === 'rewritecond') {
            if (count($tokens) < 3 || count($tokens) > 4) {
                $report('ERROR', $relPath, $lineNo, 'RewriteCond erwartet 2 oder 3 Argumente (TestString, CondPattern, [Flags]).');
                continue;
            }
            if (isset($tokens[3]) && preg_match('/^\[[^\]]+\]$/', $tokens[3]) !== 1) {
                $report('ERROR', $relPath, $lineNo, "Ungueltige RewriteCond-Flags: {$tokens[3]}");
            }
            $cond = $tokens[2];
            $unquoted = (strlen($cond) >= 2 && $cond[0] === '"') ? substr($cond, 1, -1) : $cond;
            $withoutNeg = ltrim($unquoted, '!');
            $isOperator = preg_match('/^(-[a-zA-Z]|[=!<>]|expr\b)/', $withoutNeg) === 1;
            if (!$isOperator) {
                $regexErr = $checkRegex($withoutNeg);
                if ($regexErr !== null) {
                    $report('ERROR', $relPath, $lineNo, "Ungueltiges RewriteCond-Regex '{$tokens[2]}': {$regexErr}");
                }
            }
            continue;
        }

        if ($directive === 'redirectmatch') {
            $regexIdx = 1;
            if (isset($tokens[1]) && preg_match('/^(30[12378]|410|permanent|temp|seeother|gone|\d{3})$/i', $tokens[1]) === 1) {
                $regexIdx = 2;
            }
            if (!isset($tokens[$regexIdx])) {
                $report('ERROR', $relPath, $lineNo, 'RedirectMatch ohne Regex-Argument.');
                continue;
            }
            $regexErr = $checkRegex($tokens[$regexIdx]);
            if ($regexErr !== null) {
                $report('ERROR', $relPath, $lineNo, "Ungueltiges RedirectMatch-Regex '{$tokens[$regexIdx]}': {$regexErr}");
            }
        }
    }

    foreach ($stack as $unclosed) {
        $report('ERROR', $relPath, $unclosed['line'], "Nicht geschlossenes Tag <{$unclosed['tag']}>.");
    }
}

echo sprintf("Gepruefte Dateien: %d | Fehler: %d | Warnungen: %d\n", count($files), $errors, $warnings);
exit(($errors > 0 || ($strict && $warnings > 0)) ? 1 : 0);
