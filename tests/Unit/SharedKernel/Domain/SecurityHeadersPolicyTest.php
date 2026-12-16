<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Domain;

use App\SharedKernel\Domain\SecurityHeadersPolicy;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersPolicyTest extends TestCase
{
    public function testProductionHttpsReturnsStrictCspAndHsts(): void
    {
        $policy = new SecurityHeadersPolicy();
        $headers = $policy->buildHeaders('prod', '/facilities', isSecure: true);

        self::assertSame('nosniff', $headers['X-Content-Type-Options'] ?? null);
        self::assertSame('DENY', $headers['X-Frame-Options'] ?? null);
        self::assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy'] ?? null);
        self::assertSame('max-age=31536000; includeSubDomains', $headers['Strict-Transport-Security'] ?? null);

        $permissionsPolicy = $headers['Permissions-Policy'] ?? '';
        self::assertStringContainsString('camera=()', $permissionsPolicy);
        self::assertStringContainsString('microphone=()', $permissionsPolicy);
        self::assertStringContainsString('geolocation=()', $permissionsPolicy);
        self::assertStringContainsString('payment=()', $permissionsPolicy);
        self::assertStringNotContainsString('publickey-credentials', $permissionsPolicy);

        $csp = $headers['Content-Security-Policy'] ?? '';
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringContainsString("style-src 'self'", $csp);
        self::assertStringContainsString("img-src 'self'", $csp);
        self::assertStringContainsString("font-src 'self'", $csp);
        self::assertStringContainsString("connect-src 'self'", $csp);
        self::assertStringContainsString("manifest-src 'self'", $csp);
        self::assertStringContainsString("worker-src 'self'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringContainsString("base-uri 'self'", $csp);
        self::assertStringContainsString("form-action 'self'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString('upgrade-insecure-requests', $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
        self::assertStringNotContainsString('unsafe-eval', $csp);
        self::assertStringNotContainsString('5173', $csp);
    }

    public function testProductionHttpOmitsHstsAndUpgradeInsecureRequests(): void
    {
        $policy = new SecurityHeadersPolicy();
        $headers = $policy->buildHeaders('prod', '/login', isSecure: false);

        self::assertArrayNotHasKey('Strict-Transport-Security', $headers);

        $csp = $headers['Content-Security-Policy'] ?? '';
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringNotContainsString('upgrade-insecure-requests', $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
    }

    public function testTestEnvironmentUsesStrictCspWithoutHsts(): void
    {
        $policy = new SecurityHeadersPolicy();
        $headers = $policy->buildHeaders('test', '/login', isSecure: true);

        self::assertArrayNotHasKey('Strict-Transport-Security', $headers);

        $csp = $headers['Content-Security-Policy'] ?? '';
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringContainsString("style-src 'self'", $csp);
        self::assertStringContainsString("manifest-src 'self'", $csp);
        self::assertStringContainsString("worker-src 'self'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
        self::assertStringNotContainsString('5173', $csp);
        self::assertStringNotContainsString('upgrade-insecure-requests', $csp);
    }

    public function testDevEnvironmentSkipsCspForProfilerAndWebDebugToolbar(): void
    {
        $policy = new SecurityHeadersPolicy();

        $profilerHeaders = $policy->buildHeaders('dev', '/_profiler/abc123', isSecure: false);
        self::assertArrayNotHasKey('Content-Security-Policy', $profilerHeaders);
        self::assertArrayNotHasKey('Strict-Transport-Security', $profilerHeaders);
        self::assertSame('nosniff', $profilerHeaders['X-Content-Type-Options'] ?? null);

        $wdtHeaders = $policy->buildHeaders('dev', '/_wdt/xyz789', isSecure: false);
        self::assertArrayNotHasKey('Content-Security-Policy', $wdtHeaders);
    }

    public function testDevEnvironmentAllowsViteDevServerOriginsOnlyInDev(): void
    {
        $policy = new SecurityHeadersPolicy();
        $devHeaders = $policy->buildHeaders('dev', '/facilities', isSecure: true);

        self::assertArrayNotHasKey('Strict-Transport-Security', $devHeaders);

        $devCsp = $devHeaders['Content-Security-Policy'] ?? '';
        self::assertStringContainsString('http://localhost:5173', $devCsp);
        self::assertStringContainsString('http://127.0.0.1:5173', $devCsp);
        self::assertStringContainsString('ws://localhost:5173', $devCsp);
        self::assertStringContainsString('ws://127.0.0.1:5173', $devCsp);
    }

    public function testPrivateNoStoreCacheAppliesOnlyToAuthenticatedNonAttachmentResponses(): void
    {
        $policy = new SecurityHeadersPolicy();

        self::assertTrue($policy->shouldApplyPrivateNoStoreCache(isAuthenticated: true, isAttachmentDownload: false));
        self::assertFalse($policy->shouldApplyPrivateNoStoreCache(isAuthenticated: true, isAttachmentDownload: true));
        self::assertFalse($policy->shouldApplyPrivateNoStoreCache(isAuthenticated: false, isAttachmentDownload: false));
        self::assertFalse($policy->shouldApplyPrivateNoStoreCache(isAuthenticated: false, isAttachmentDownload: true));
    }
}
