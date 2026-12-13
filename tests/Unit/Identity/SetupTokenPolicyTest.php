<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Application\SystemOperations\SetupTokenPolicy;
use PHPUnit\Framework\TestCase;

final class SetupTokenPolicyTest extends TestCase
{
    public function testProdBlocksEmptyOrShortSetupToken(): void
    {
        $emptyProd = new SetupTokenPolicy('prod', '');
        self::assertTrue($emptyProd->isProduction());
        self::assertTrue($emptyProd->isTokenRequired());
        self::assertTrue($emptyProd->isSetupBlockedByMissingProdToken());
        self::assertFalse($emptyProd->verifySubmittedToken(''));
        self::assertFalse($emptyProd->verifySubmittedToken('anything'));

        $shortProd = new SetupTokenPolicy('prod', 'short-15-chars!');
        self::assertTrue($shortProd->isSetupBlockedByMissingProdToken());
        self::assertFalse($shortProd->verifySubmittedToken('short-15-chars!'));
    }

    public function testProdAcceptsExactTokenWithAtLeastSixteenChars(): void
    {
        $token = 'a1b2c3d4e5f6g7h8';
        $policy = new SetupTokenPolicy('prod', $token);

        self::assertTrue($policy->hasConfiguredToken());
        self::assertTrue($policy->hasValidProdTokenConfiguration());
        self::assertFalse($policy->isSetupBlockedByMissingProdToken());
        self::assertFalse($policy->verifySubmittedToken(null));
        self::assertFalse($policy->verifySubmittedToken('wrong-token-value'));
        self::assertTrue($policy->verifySubmittedToken($token));
        self::assertTrue($policy->verifySubmittedToken('  '.$token.'  '));
    }

    public function testDevAllowsEmptyTokenAndEnforcesConfiguredToken(): void
    {
        $devOpen = new SetupTokenPolicy('dev', '');
        self::assertFalse($devOpen->isProduction());
        self::assertFalse($devOpen->isTokenRequired());
        self::assertFalse($devOpen->isSetupBlockedByMissingProdToken());
        self::assertTrue($devOpen->verifySubmittedToken(null));
        self::assertTrue($devOpen->verifySubmittedToken(''));

        $devWithToken = new SetupTokenPolicy('test', 'local-token-123');
        self::assertTrue($devWithToken->isTokenRequired());
        self::assertFalse($devWithToken->isSetupBlockedByMissingProdToken());
        self::assertFalse($devWithToken->verifySubmittedToken('wrong'));
        self::assertTrue($devWithToken->verifySubmittedToken('local-token-123'));
    }
}
