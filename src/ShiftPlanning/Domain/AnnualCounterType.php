<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

enum AnnualCounterType: string
{
    case Bildungsurlaub = 'bildungsurlaub';
    case Krank = 'krank';
    case Kindkrank = 'kindkrank';
    case KrankMitAttest = 'krank_mit_attest';
    case Karenztag = 'karenztag';
}
