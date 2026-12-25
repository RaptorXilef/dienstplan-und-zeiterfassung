<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

final readonly class UserMailPreferences
{
    public function __construct(
        public bool $receiveNotificationEmails = true,
        public bool $receiveRequestDecisionEmails = true,
        public bool $receiveOwnScheduleChangeEmails = true,
        public bool $receiveSchedulePublishEmail = false,
        public bool $receiveSupportTicketEmails = true,
    ) {
    }

    public static function defaults(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public static function fromArray(?array $data): self
    {
        if ($data === null) {
            return self::defaults();
        }

        return new self(
            receiveNotificationEmails: array_key_exists('receive_notification_emails', $data)
                ? (bool) $data['receive_notification_emails']
                : true,
            receiveRequestDecisionEmails: array_key_exists('receive_request_decision_emails', $data)
                ? (bool) $data['receive_request_decision_emails']
                : true,
            receiveOwnScheduleChangeEmails: array_key_exists('receive_own_schedule_change_emails', $data)
                ? (bool) $data['receive_own_schedule_change_emails']
                : true,
            receiveSchedulePublishEmail: array_key_exists('receive_schedule_publish_email', $data) && (bool) $data['receive_schedule_publish_email'],
            receiveSupportTicketEmails: array_key_exists('receive_support_ticket_emails', $data)
                ? (bool) $data['receive_support_ticket_emails']
                : true,
        );
    }

    /**
     * @return array{
     *     receive_notification_emails: bool,
     *     receive_request_decision_emails: bool,
     *     receive_own_schedule_change_emails: bool,
     *     receive_schedule_publish_email: bool,
     *     receive_support_ticket_emails: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'receive_notification_emails' => $this->receiveNotificationEmails,
            'receive_request_decision_emails' => $this->receiveRequestDecisionEmails,
            'receive_own_schedule_change_emails' => $this->receiveOwnScheduleChangeEmails,
            'receive_schedule_publish_email' => $this->receiveSchedulePublishEmail,
            'receive_support_ticket_emails' => $this->receiveSupportTicketEmails,
        ];
    }

    public function allowsTrigger(MailTriggerType $trigger): bool
    {
        return match ($trigger) {
            MailTriggerType::Notifications => $this->receiveNotificationEmails,
            MailTriggerType::RequestDecisions => $this->receiveRequestDecisionEmails,
            MailTriggerType::OwnScheduleChanges => $this->receiveOwnScheduleChangeEmails,
            MailTriggerType::SchedulePublish => $this->receiveSchedulePublishEmail,
            MailTriggerType::PasswordReset => true,
        };
    }
}
