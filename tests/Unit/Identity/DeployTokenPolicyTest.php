<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\SystemOperations\DeployTokenPolicy;
use PHPUnit\Framework\TestCase;

final class DeployTokenPolicyTest extends TestCase
{
    public function testEmptyAndWhitespaceTokensAreDisabledInAllEnvironments(): void
    {
        $policy = new DeployTokenPolicy();

        foreach (['prod', 'dev', 'test'] as $env) {
            self::assertFalse($policy->isEnabled('', $env));
            self::assertFalse($policy->isEnabled('   ', $env));
            self::assertFalse($policy->isEnabled(str_repeat(' ', 40), $env));
            self::assertFalse($policy->matches('', '', $env));
        }
    }

    public function testProductionRequiresAtLeast32Characters(): void
    {
        $policy = new DeployTokenPolicy();

        $tooShort = str_repeat('a', 31);
        $valid = str_repeat('a', 32);

        self::assertFalse($policy->isEnabled($tooShort, 'prod'));
        self::assertFalse($policy->matches($tooShort, $tooShort, 'prod'));

        self::assertTrue($policy->isEnabled($valid, 'prod'));
        self::assertTrue($policy->matches($valid, $valid, 'prod'));
    }

    public function testNonProductionRequiresAtLeast16Characters(): void
    {
        $policy = new DeployTokenPolicy();

        $tooShort = str_repeat('b', 15);
        $valid = str_repeat('b', 16);

        foreach (['dev', 'test'] as $env) {
            self::assertFalse($policy->isEnabled($tooShort, $env));
            self::assertFalse($policy->matches($tooShort, $tooShort, $env));

            self::assertTrue($policy->isEnabled($valid, $env));
            self::assertTrue($policy->matches($valid, $valid, $env));
        }
    }

    public function testMatchesRejectsEmptyOrDifferentSubmittedTokens(): void
    {
        $policy = new DeployTokenPolicy();
        $configured = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

        self::assertTrue($policy->matches($configured, $configured, 'prod'));
        self::assertFalse($policy->matches($configured, '', 'prod'));
        self::assertFalse($policy->matches($configured, 'wrong-token', 'prod'));
        self::assertFalse($policy->matches($configured, $configured.'x', 'prod'));
        self::assertFalse($policy->matches($configured, $configured.' ', 'prod'));
    }
}
