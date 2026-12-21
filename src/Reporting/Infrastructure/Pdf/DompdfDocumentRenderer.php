<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Pdf;

use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

final readonly class DompdfDocumentRenderer implements PdfDocumentRendererInterface
{
    private const string DEFAULT_FONT = 'DejaVu Sans';
    private const string DEFAULT_AUTHOR = 'Dienstplan & Zeiterfassung';
    private const int MAX_FILENAME_BASE_LENGTH = 100;

    public function __construct(
        private Environment $twig,
        private string $projectDir,
        private string $tempDir,
        private ?string $stylesheetPath = null,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function renderTemplate(
        string $template,
        array $context,
        string $documentTitle,
        PdfPaperOrientation $orientation = PdfPaperOrientation::Portrait,
    ): string {
        $bodyHtml = $this->twig->render($template, $context);

        return $this->renderHtmlFragment($bodyHtml, $documentTitle, $orientation);
    }

    public function renderHtmlFragment(
        string $bodyHtml,
        string $documentTitle,
        PdfPaperOrientation $orientation = PdfPaperOrientation::Portrait,
    ): string {
        $options = $this->createHardenedOptions();
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->assembleHtmlDocument($bodyHtml, $documentTitle, $orientation), 'UTF-8');
        $dompdf->setPaper('A4', $orientation->value);
        $dompdf->render();

        $dompdf->addInfo('Title', $documentTitle);
        $dompdf->addInfo('Author', self::DEFAULT_AUTHOR);
        $dompdf->addInfo('Creator', self::DEFAULT_AUTHOR);

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont(self::DEFAULT_FONT, 'normal');
        if (is_string($font) && $font !== '') {
            $footerY = $canvas->get_height() - 22.0;
            $footerColor = [0.39, 0.45, 0.55];
            $canvas->page_text(28.0, $footerY, self::DEFAULT_AUTHOR, $font, 7.0, $footerColor);
            $canvas->page_text($canvas->get_width() - 92.0, $footerY, 'Seite {PAGE_NUM} von {PAGE_COUNT}', $font, 7.0, $footerColor);
        }

        $pdfBinary = $dompdf->output();
        if ($pdfBinary === '') {
            throw new \RuntimeException('Die PDF-Erzeugung hat ein leeres Dokument geliefert.');
        }

        return $pdfBinary;
    }

    public function createHardenedOptions(): Options
    {
        $this->ensureTempDirExists();

        $chrootDirectories = [$this->projectDir];
        $normalizedProject = str_replace('\\', '/', rtrim($this->projectDir, '\\/'));
        $normalizedTemp = str_replace('\\', '/', rtrim($this->tempDir, '\\/'));
        if ($normalizedTemp !== '' && !str_starts_with($normalizedTemp.'/', $normalizedProject.'/')) {
            $chrootDirectories[] = $this->tempDir;
        }

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsHtml5ParserEnabled(true);
        $options->setDefaultFont(self::DEFAULT_FONT);
        $options->setChroot($chrootDirectories);
        $options->setTempDir($this->tempDir);
        $options->setFontCache($this->tempDir);

        return $options;
    }

    public function assembleHtmlDocument(
        string $bodyHtml,
        string $documentTitle,
        PdfPaperOrientation $orientation = PdfPaperOrientation::Portrait,
    ): string {
        $cssPath = $this->stylesheetPath ?? __DIR__.'/pdf-document.css';
        $stylesheet = file_get_contents($cssPath);
        if ($stylesheet === false) {
            throw new \RuntimeException(sprintf('PDF-Stylesheet "%s" konnte nicht gelesen werden.', $cssPath));
        }

        $escapedTitle = htmlspecialchars($documentTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $pageOrientationCss = sprintf('@page { size: A4 %s; }', $orientation->value);

        return sprintf(
            "<!DOCTYPE html>\n<html lang=\"de\">\n<head>\n<meta charset=\"UTF-8\">\n<title>%s</title>\n<style>\n%s\n%s\n</style>\n</head>\n<body>\n%s\n</body>\n</html>\n",
            $escapedTitle,
            $pageOrientationCss,
            $stylesheet,
            $bodyHtml,
        );
    }

    public function sanitizeFilename(string $baseName): string
    {
        $transliterated = strtr($baseName, [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'Ä' => 'Ae',
            'Ö' => 'Oe',
            'Ü' => 'Ue',
            'ß' => 'ss',
        ]);

        $withoutExtension = preg_replace('/\.pdf$/i', '', trim($transliterated)) ?? $transliterated;
        $withoutTraversal = str_replace(['..', '/', '\\', "\0"], '-', $withoutExtension);
        $asciiOnly = preg_replace('/[^A-Za-z0-9._-]+/', '-', $withoutTraversal) ?? '';
        $collapsed = preg_replace('/-{2,}/', '-', $asciiOnly) ?? '';
        $trimmed = trim($collapsed, '.-_');

        if (strlen($trimmed) > self::MAX_FILENAME_BASE_LENGTH) {
            $trimmed = rtrim(substr($trimmed, 0, self::MAX_FILENAME_BASE_LENGTH), '.-_');
        }

        if ($trimmed === '') {
            $trimmed = 'bericht';
        }

        return $trimmed.'.pdf';
    }

    private function ensureTempDirExists(): void
    {
        if (!is_dir($this->tempDir) && !@mkdir($this->tempDir, 0775, true) && !is_dir($this->tempDir)) {
            throw new \RuntimeException(sprintf('Dompdf-Arbeitsverzeichnis "%s" konnte nicht erstellt werden.', $this->tempDir));
        }
    }
}
