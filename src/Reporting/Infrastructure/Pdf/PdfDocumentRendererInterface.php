<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Pdf;

interface PdfDocumentRendererInterface
{
    /**
     * @param array<string, mixed> $context
     */
    public function renderTemplate(
        string $template,
        array $context,
        string $documentTitle,
        PdfPaperOrientation $orientation = PdfPaperOrientation::Portrait,
    ): string;

    public function renderHtmlFragment(
        string $bodyHtml,
        string $documentTitle,
        PdfPaperOrientation $orientation = PdfPaperOrientation::Portrait,
    ): string;

    public function sanitizeFilename(string $baseName): string;
}
