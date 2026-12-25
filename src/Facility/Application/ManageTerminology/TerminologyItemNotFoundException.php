<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageTerminology;

final class TerminologyItemNotFoundException extends \RuntimeException
{
    public static function preset(string $id): self
    {
        return new self(sprintf('Terminologie-Vorlage "%s" wurde nicht gefunden.', $id));
    }

    public static function term(string $id): self
    {
        return new self(sprintf('Begriff "%s" wurde nicht gefunden.', $id));
    }
}
