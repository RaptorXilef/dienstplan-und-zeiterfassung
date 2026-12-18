<?php

declare(strict_types=1);

namespace App\Automation\Application;

final class StaffingRuleNotFoundException extends \RuntimeException
{
    public static function forId(string $ruleId): self
    {
        return new self(sprintf('Besetzungsregel "%s" wurde in dieser Einrichtung nicht gefunden.', $ruleId));
    }
}
