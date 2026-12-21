<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Pdf;

enum PdfPaperOrientation: string
{
    case Portrait = 'portrait';
    case Landscape = 'landscape';
}
