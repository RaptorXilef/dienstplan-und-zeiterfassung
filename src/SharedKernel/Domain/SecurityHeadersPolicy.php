<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class SecurityHeadersPolicy
{
    private const array VITE_DEV_HTTP_ORIGINS = [
        'http://localhost:5173',
        'http://127.0.0.1:5173',
    ];

    private const array VITE_DEV_WS_ORIGINS = [
        'ws://localhost:5173',
        'ws://127.0.0.1:5173',
    ];

    /**
     * @return array<string, string>
     */
    public function buildHeaders(string $environment, string $pathInfo, bool $isSecure): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];

        $csp = $this->buildContentSecurityPolicy($environment, $pathInfo, $isSecure);
        if ($csp !== null) {
            $headers['Content-Security-Policy'] = $csp;
        }

        if ($environment === 'prod' && $isSecure) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        return $headers;
    }

    public function buildContentSecurityPolicy(string $environment, string $pathInfo, bool $isSecure): ?string
    {
        if ($environment === 'dev' && $this->isDevProfilerPath($pathInfo)) {
            return null;
        }

        if ($environment === 'dev') {
            $httpOrigins = implode(' ', self::VITE_DEV_HTTP_ORIGINS);
            $connectOrigins = implode(' ', [...self::VITE_DEV_HTTP_ORIGINS, ...self::VITE_DEV_WS_ORIGINS]);

            $directives = [
                "default-src 'self'",
                "script-src 'self' {$httpOrigins}",
                "style-src 'self' 'unsafe-inline' {$httpOrigins}",
                "img-src 'self' {$httpOrigins}",
                "font-src 'self' {$httpOrigins}",
                "connect-src 'self' {$connectOrigins}",
                "manifest-src 'self'",
                "worker-src 'self'",
                "object-src 'none'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'none'",
            ];

            return implode('; ', $directives);
        }

        $directives = [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self'",
            "img-src 'self'",
            "font-src 'self'",
            "connect-src 'self'",
            "manifest-src 'self'",
            "worker-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ];

        if ($environment === 'prod' && $isSecure) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }

    public function shouldApplyPrivateNoStoreCache(
        bool $isAuthenticated,
        bool $isAttachmentDownload,
        bool $isPrivateCachedImage = false,
    ): bool {
        return $isAuthenticated && !$isAttachmentDownload && !$isPrivateCachedImage;
    }

    private function isDevProfilerPath(string $pathInfo): bool
    {
        return $pathInfo === '/_profiler'
            || str_starts_with($pathInfo, '/_profiler/')
            || $pathInfo === '/_wdt'
            || str_starts_with($pathInfo, '/_wdt/');
    }
}
