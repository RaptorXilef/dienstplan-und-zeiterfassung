<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Reporting\Infrastructure\Pdf\DompdfDocumentRenderer;
use App\Reporting\Infrastructure\Pdf\PdfDocumentRendererInterface;
use App\Reporting\Infrastructure\Pdf\PdfPaperOrientation;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class DompdfDocumentRendererTest extends TestCase
{
    private string $tempDir;
    private DompdfDocumentRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dienstplan-dompdf-unit-'.bin2hex(random_bytes(6));
        $projectDir = dirname(__DIR__, 3);
        $twig = new Environment(new ArrayLoader([
            'sample.html.twig' => '<h1>{{ heading }}</h1><p>{{ text }}</p>',
        ]));

        $this->renderer = new DompdfDocumentRenderer($twig, $projectDir, $this->tempDir);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir.DIRECTORY_SEPARATOR.'*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function testRenderHtmlFragmentProducesValidPdfInPortraitAndLandscapeWithGermanUtf8(): void
    {
        $html = '<h1>Zeiterfassung Maerz 2026</h1><p>Umlaute: ä ö ü ß, Arbeitszeit 07:30-15:30</p>';
        $this->assertHtmlFragmentRendersInBothOrientations($this->renderer, $html);
    }

    private function assertHtmlFragmentRendersInBothOrientations(PdfDocumentRendererInterface $renderer, string $html): void
    {
        $portraitPdf = $renderer->renderHtmlFragment(
            bodyHtml: $html,
            documentTitle: 'Zeiterfassung Portrait',
            orientation: PdfPaperOrientation::Portrait,
        );
        self::assertStringStartsWith('%PDF-1.', $portraitPdf);
        self::assertGreaterThan(1000, strlen($portraitPdf));
        self::assertStringContainsString('%%EOF', $portraitPdf);

        $landscapePdf = $renderer->renderHtmlFragment(
            bodyHtml: $html,
            documentTitle: 'Bereichsplan Landscape',
            orientation: PdfPaperOrientation::Landscape,
        );
        self::assertStringStartsWith('%PDF-1.', $landscapePdf);
        self::assertGreaterThan(1000, strlen($landscapePdf));
        self::assertStringContainsString('%%EOF', $landscapePdf);
    }

    public function testRenderTemplateUsesTwigAutoEscapingAndProducesValidPdf(): void
    {
        $pdf = $this->renderer->renderTemplate(
            template: 'sample.html.twig',
            context: [
                'heading' => 'Monatsuebersicht',
                'text' => 'Mitarbeiterin Mueller <test> & Co.',
            ],
            documentTitle: 'Monatsuebersicht',
            orientation: PdfPaperOrientation::Portrait,
        );

        self::assertStringStartsWith('%PDF-1.', $pdf);
        self::assertGreaterThan(1000, strlen($pdf));
        self::assertStringContainsString('%%EOF', $pdf);
    }

    public function testCreateHardenedOptionsEnforcesStrictSecurityAndIsolation(): void
    {
        $options = $this->renderer->createHardenedOptions();

        self::assertFalse($options->isRemoteEnabled());
        self::assertFalse($options->isPhpEnabled());
        self::assertFalse($options->isJavascriptEnabled());
        self::assertTrue($options->isHtml5ParserEnabled());
        self::assertSame('DejaVu Sans', $options->getDefaultFont());
        self::assertSame($this->tempDir, $options->getTempDir());
        self::assertSame($this->tempDir, $options->getFontCache());
        self::assertDirectoryExists($this->tempDir);

        $chroot = $options->getChroot();
        self::assertContains(dirname(__DIR__, 3), $chroot);
    }

    public function testSanitizeFilenameProducesSafeAsciiPdfFilename(): void
    {
        self::assertSame(
            'zeiterfassung-2026-03-Mueller-Strauss.pdf',
            $this->renderer->sanitizeFilename('zeiterfassung-2026-03-Müller Strauß'),
        );
        self::assertSame(
            'etc-passwd.pdf',
            $this->renderer->sanitizeFilename('../../etc/passwd'),
        );
        self::assertSame(
            'plan-2026.pdf',
            $this->renderer->sanitizeFilename("plan\r\n\0 2026.PDF"),
        );
        self::assertSame(
            'bericht.pdf',
            $this->renderer->sanitizeFilename('   ///...   '),
        );

        $sanitized = $this->renderer->sanitizeFilename('bereichsplan-2026-kw10-Bären & Löwen!');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9._-]+\.pdf$/', $sanitized);
    }
}
