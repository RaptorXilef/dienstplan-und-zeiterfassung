<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

/**
 * Generates strictly validated, CSP-safe CSS rules for custom and built-in schedule code badges.
 *
 * Security guarantee:
 * - Every CSS class slug is re-validated against `/^[a-z0-9_-]+$/`.
 * - Every color value is re-validated against `/^#[0-9A-Fa-f]{6}$/`.
 * - Never interpolates raw user text, labels, or arbitrary CSS strings.
 */
final readonly class ScheduleCodeStylesheetBuilder
{
    public function buildCss(ScheduleCodeCatalog $catalog): string
    {
        $rules = [];

        foreach ($catalog->allDefinitionsForStylesheet() as $definition) {
            $slug = $definition->cssSlug();
            if (preg_match(ScheduleCodeDefinition::CSS_SLUG_PATTERN, $slug) !== 1) {
                continue;
            }

            $textHex = $this->safeHex($definition->textColorHex);
            $bgHex = $this->safeHex($definition->badgeBackgroundHex);
            if ($textHex === null && $bgHex === null) {
                continue;
            }

            $declarations = [];
            if ($textHex !== null) {
                $declarations[] = sprintf('    color: %s;', $textHex);
            }
            if ($bgHex !== null) {
                $declarations[] = sprintf('    background-color: %s;', $bgHex);
            }

            $borderSeed = $textHex ?? $bgHex;
            $declarations[] = sprintf('    border-color: color-mix(in srgb, %s 35%%, transparent);', $borderSeed);

            $rules[] = sprintf(
                "  .schedule-code-badge--%s {\n%s\n  }",
                $slug,
                implode("\n", $declarations),
            );
        }

        if ($rules === []) {
            return "@layer components {\n}\n";
        }

        return "@layer components {\n".implode("\n\n", $rules)."\n}\n";
    }

    private function safeHex(?string $hex): ?string
    {
        if ($hex === null) {
            return null;
        }

        $trimmed = trim($hex);
        if (preg_match(ScheduleCodeDefinition::HEX_COLOR_PATTERN, $trimmed) !== 1) {
            return null;
        }

        return strtolower($trimmed);
    }
}
