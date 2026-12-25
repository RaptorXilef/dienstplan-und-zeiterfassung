<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface StepUpVerificationInterface
{
    public const string ACTION_MAIL_CRON_REVEAL = 'mail_cron.reveal_secret';

    public function getActorContext(AuthenticatedActorInterface $actor): StepUpActorContext;

    public function verify(
        AuthenticatedActorInterface $actor,
        string $actionKey,
        string $currentPassword,
        ?string $totpCode = null,
        ?string $passkeyProofToken = null,
    ): StepUpVerificationOutcome;
}
