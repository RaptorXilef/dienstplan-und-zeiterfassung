<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface OutboundMailerPortInterface
{
    public function sendForScope(
        ?FacilityId $facilityId,
        ?CarrierId $carrierId,
        ?MailTriggerType $trigger,
        OutboundEmailMessage $message,
        bool $isSystemLevelMail = false,
        MailOutboxPriority $priority = MailOutboxPriority::Normal,
    ): MailSendResult;

    public function isTriggerEnabledForScope(
        ?FacilityId $facilityId,
        ?CarrierId $carrierId,
        MailTriggerType $trigger,
        bool $isSystemLevelMail = false,
    ): bool;

    public function resolveEffectiveStatus(
        ?FacilityId $facilityId,
        ?CarrierId $carrierId,
        bool $isSystemLevelMail = false,
    ): EffectiveMailConfigStatus;
}
