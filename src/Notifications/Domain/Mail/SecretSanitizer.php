<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

final readonly class SecretSanitizer
{
    /**
     * @param list<string> $secrets
     */
    public function sanitizeErrorMessage(string $message, array $secrets = [], int $maxLength = 450): string
    {
        $sanitized = preg_replace('/[\r\n\t]+/', ' ', trim($message)) ?? trim($message);

        foreach ($secrets as $secret) {
            if ($secret === '') {
                continue;
            }

            $variants = [
                $secret,
                rawurlencode($secret),
                urlencode($secret),
                base64_encode($secret),
            ];

            foreach ($variants as $variant) {
                if (strlen($variant) >= 3) {
                    $sanitized = str_replace($variant, '[REDACTED]', $sanitized);
                }
            }
        }

        // Scrub common credential and sensitive token URL patterns in HTTP/SMTP diagnostic messages
        $patterns = [
            '/Bearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer [REDACTED]',
            '/(api[-_]?key|client_secret|refresh_token|access_token|password|x-mail-cron-token|x-cron-token|token)\s*[:=]\s*[^\s&;,\'"]+/i' => '$1=[REDACTED]',
            '/\/\/[^:@\/\s]+:[^@\/\s]+@/i' => '//[REDACTED]:[REDACTED]@',
            '/(\/(?:reset-password|account\/email-change\/confirm)\/)[A-Za-z0-9._~+\/=-]+/i' => '$1[REDACTED]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $sanitized);
            if ($replaced !== null) {
                $sanitized = $replaced;
            }
        }

        $sanitized = preg_replace('/\s{2,}/', ' ', trim($sanitized)) ?? trim($sanitized);
        if ($sanitized === '') {
            return 'Unbekannter Versandfehler.';
        }

        if (mb_strlen($sanitized) > $maxLength) {
            return mb_substr($sanitized, 0, $maxLength - 3).'...';
        }

        return $sanitized;
    }
}
