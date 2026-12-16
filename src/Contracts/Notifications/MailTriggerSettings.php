<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

final readonly class MailTriggerSettings
{
    public function __construct(
        public bool $notifications = false,
        public bool $requestDecisions = false,
        public bool $ownScheduleChanges = false,
        public bool $schedulePublish = false,
        public bool $passwordReset = false,
    ) {
    }

    public static function allDisabled(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            notifications: (bool) ($data[MailTriggerType::Notifications->value] ?? false),
            requestDecisions: (bool) ($data[MailTriggerType::RequestDecisions->value] ?? false),
            ownScheduleChanges: (bool) ($data[MailTriggerType::OwnScheduleChanges->value] ?? false),
            schedulePublish: (bool) ($data[MailTriggerType::SchedulePublish->value] ?? false),
            passwordReset: (bool) ($data[MailTriggerType::PasswordReset->value] ?? false),
        );
    }

    public function isEnabled(MailTriggerType $trigger): bool
    {
        return match ($trigger) {
            MailTriggerType::Notifications => $this->notifications,
            MailTriggerType::RequestDecisions => $this->requestDecisions,
            MailTriggerType::OwnScheduleChanges => $this->ownScheduleChanges,
            MailTriggerType::SchedulePublish => $this->schedulePublish,
            MailTriggerType::PasswordReset => $this->passwordReset,
        };
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(): array
    {
        return [
            MailTriggerType::Notifications->value => $this->notifications,
            MailTriggerType::RequestDecisions->value => $this->requestDecisions,
            MailTriggerType::OwnScheduleChanges->value => $this->ownScheduleChanges,
            MailTriggerType::SchedulePublish->value => $this->schedulePublish,
            MailTriggerType::PasswordReset->value => $this->passwordReset,
        ];
    }

    /**
     * @return list<MailTriggerType>
     */
    public function enabledTriggers(): array
    {
        $enabled = [];
        foreach (MailTriggerType::cases() as $trigger) {
            if ($this->isEnabled($trigger)) {
                $enabled[] = $trigger;
            }
        }

        return $enabled;
    }
}
