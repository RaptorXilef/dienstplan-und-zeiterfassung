<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications\Domain\Mail;

use App\Contracts\Notifications\MailRecipientProfile;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\UserMailPreferences;
use App\Notifications\Domain\Mail\NotificationMailPolicy;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class NotificationMailPolicyTest extends TestCase
{
    public function testMapsAllNotificationTypesToExpectedMailTriggers(): void
    {
        $policy = new NotificationMailPolicy();

        $expectedMapping = [
            NotificationType::ShiftSwapRequested->value => MailTriggerType::Notifications,
            NotificationType::ShiftAdjustmentRequested->value => MailTriggerType::Notifications,
            NotificationType::TimeRecordEditConfirmationRequired->value => MailTriggerType::Notifications,
            NotificationType::OvertimeCreditGranted->value => MailTriggerType::Notifications,
            NotificationType::OvertimeCreditRevoked->value => MailTriggerType::Notifications,
            NotificationType::RemoteWorkRequested->value => MailTriggerType::Notifications,
            NotificationType::SickReportSubmitted->value => MailTriggerType::Notifications,
            NotificationType::AbsenceCancellationRequested->value => MailTriggerType::Notifications,
            NotificationType::AbsenceRequestSubmitted->value => MailTriggerType::Notifications,
            NotificationType::TimeCorrectionRequested->value => MailTriggerType::Notifications,
            NotificationType::LeadApprovalEmergencyFallback->value => MailTriggerType::Notifications,
            NotificationType::SupportTicketCreated->value => MailTriggerType::Notifications,
            NotificationType::SupportTicketAssigned->value => MailTriggerType::Notifications,
            NotificationType::SupportTicketReporterReplied->value => MailTriggerType::Notifications,
            NotificationType::ShiftSwapApproved->value => MailTriggerType::RequestDecisions,
            NotificationType::ShiftSwapRejected->value => MailTriggerType::RequestDecisions,
            NotificationType::ShiftAdjustmentApproved->value => MailTriggerType::RequestDecisions,
            NotificationType::ShiftAdjustmentRejected->value => MailTriggerType::RequestDecisions,
            NotificationType::AbsenceRequestApproved->value => MailTriggerType::RequestDecisions,
            NotificationType::AbsenceRequestRejected->value => MailTriggerType::RequestDecisions,
            NotificationType::TimeCorrectionApproved->value => MailTriggerType::RequestDecisions,
            NotificationType::TimeCorrectionRejected->value => MailTriggerType::RequestDecisions,
            NotificationType::RemoteWorkApproved->value => MailTriggerType::RequestDecisions,
            NotificationType::RemoteWorkRejected->value => MailTriggerType::RequestDecisions,
            NotificationType::SickCertificateRequested->value => MailTriggerType::RequestDecisions,
            NotificationType::AbsenceCancellationApproved->value => MailTriggerType::RequestDecisions,
            NotificationType::AbsenceCancellationRejected->value => MailTriggerType::RequestDecisions,
            NotificationType::SupportTicketResolved->value => MailTriggerType::RequestDecisions,
            NotificationType::SupportTicketAdminReplied->value => MailTriggerType::RequestDecisions,
            NotificationType::OwnScheduleChanged->value => MailTriggerType::OwnScheduleChanges,
            NotificationType::SchedulePublished->value => MailTriggerType::SchedulePublish,
        ];

        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertCount(count(NotificationType::cases()), $expectedMapping);

        foreach (NotificationType::cases() as $type) {
            self::assertSame($expectedMapping[$type->value], $policy->triggerForNotificationType($type));
        }
    }

    public function testRespectsActiveFlagScopeTriggerUserOptInAndFictionalCarrierGuard(): void
    {
        $policy = new NotificationMailPolicy();
        $userId = UserId::fromString('01950000-0000-7000-8000-000000000001');

        $defaultRecipient = new MailRecipientProfile(
            userId: $userId,
            email: 'anna@example.org',
            displayName: 'Anna Muster',
            facilityId: null,
            carrierId: null,
            isActive: true,
            preferences: UserMailPreferences::defaults(),
        );

        // Default preferences allow Notifications / RequestDecisions / OwnScheduleChanges, but SchedulePublish is opt-in (false)
        self::assertTrue($policy->shouldSendEmail($defaultRecipient, MailTriggerType::Notifications, true, 'jus', 'de'));
        self::assertTrue($policy->shouldSendEmail($defaultRecipient, MailTriggerType::RequestDecisions, true, 'jus', 'de'));
        self::assertTrue($policy->shouldSendEmail($defaultRecipient, MailTriggerType::OwnScheduleChanges, true, 'jus', 'de'));
        self::assertFalse($policy->shouldSendEmail($defaultRecipient, MailTriggerType::SchedulePublish, true, 'jus', 'de'));

        // Disabled scope trigger blocks delivery even when user opted in
        $optedInRecipient = new MailRecipientProfile(
            userId: $userId,
            email: 'anna@example.org',
            displayName: 'Anna Muster',
            facilityId: null,
            carrierId: null,
            isActive: true,
            preferences: new UserMailPreferences(
                receiveNotificationEmails: true,
                receiveRequestDecisionEmails: true,
                receiveOwnScheduleChangeEmails: true,
                receiveSchedulePublishEmail: true,
            ),
        );
        self::assertTrue($policy->shouldSendEmail($optedInRecipient, MailTriggerType::SchedulePublish, true, 'jus', 'de'));
        self::assertFalse($policy->shouldSendEmail($optedInRecipient, MailTriggerType::SchedulePublish, false, 'jus', 'de'));

        // Inactive user is never emailed
        $inactiveRecipient = new MailRecipientProfile(
            userId: $userId,
            email: 'anna@example.org',
            displayName: 'Anna Muster',
            facilityId: null,
            carrierId: null,
            isActive: false,
            preferences: $optedInRecipient->preferences,
        );
        self::assertFalse($policy->shouldSendEmail($inactiveRecipient, MailTriggerType::Notifications, true, 'jus', 'de'));

        // Fictional carrier email (1234@jus.de) and reserved TLD (.test) are always skipped
        $fictionalCarrierRecipient = new MailRecipientProfile(
            userId: $userId,
            email: '1234@jus.de',
            displayName: 'Ben Fiktiv',
            facilityId: null,
            carrierId: null,
            isActive: true,
            preferences: $optedInRecipient->preferences,
        );
        self::assertFalse($policy->shouldSendEmail($fictionalCarrierRecipient, MailTriggerType::Notifications, true, 'jus', 'de'));
        self::assertFalse($policy->shouldSendEmail($fictionalCarrierRecipient, MailTriggerType::SchedulePublish, true, 'jus', 'de'));

        // Explicit isFictionalEmail flag blocks delivery even on non-reserved domains without a carrier short code
        $explicitFictionalRecipient = new MailRecipientProfile(
            userId: $userId,
            email: 'max@kita-real.de',
            displayName: 'Max Fiktiv',
            facilityId: null,
            carrierId: null,
            isActive: true,
            preferences: $optedInRecipient->preferences,
            isFictionalEmail: true,
        );
        self::assertFalse($policy->shouldSendEmail($explicitFictionalRecipient, MailTriggerType::Notifications, true, null, null));
        self::assertFalse($policy->shouldSendEmail($explicitFictionalRecipient, MailTriggerType::RequestDecisions, true, null, null));
        self::assertFalse($policy->shouldSendEmail($explicitFictionalRecipient, MailTriggerType::OwnScheduleChanges, true, null, null));
        self::assertFalse($policy->shouldSendEmail($explicitFictionalRecipient, MailTriggerType::SchedulePublish, true, null, null));

        // User opt-out blocks specific trigger while keeping others enabled
        $optedOutRecipient = new MailRecipientProfile(
            userId: $userId,
            email: 'anna@example.org',
            displayName: 'Anna Muster',
            facilityId: null,
            carrierId: null,
            isActive: true,
            preferences: new UserMailPreferences(
                receiveNotificationEmails: false,
                receiveRequestDecisionEmails: true,
                receiveOwnScheduleChangeEmails: false,
                receiveSchedulePublishEmail: false,
            ),
        );
        self::assertFalse($policy->shouldSendEmail($optedOutRecipient, MailTriggerType::Notifications, true, 'jus', 'de'));
        self::assertTrue($policy->shouldSendEmail($optedOutRecipient, MailTriggerType::RequestDecisions, true, 'jus', 'de'));
        self::assertFalse($policy->shouldSendEmail($optedOutRecipient, MailTriggerType::OwnScheduleChanges, true, 'jus', 'de'));

        // Support ticket notifications honor dedicated receiveSupportTicketEmails preference independently of routine receiveNotificationEmails
        self::assertTrue($policy->shouldSendEmail($optedOutRecipient, MailTriggerType::Notifications, true, 'jus', 'de', NotificationType::SupportTicketCreated));
        self::assertTrue($policy->shouldSendEmail($optedOutRecipient, MailTriggerType::Notifications, true, 'jus', 'de', NotificationType::SupportTicketAssigned));
        self::assertTrue($policy->shouldSendEmail($optedOutRecipient, MailTriggerType::Notifications, true, 'jus', 'de', NotificationType::SupportTicketReporterReplied));
        self::assertTrue($policy->shouldSendEmail($optedOutRecipient, MailTriggerType::RequestDecisions, true, 'jus', 'de', NotificationType::SupportTicketAdminReplied));

        $supportOptOutRecipient = new MailRecipientProfile(
            userId: $userId,
            email: 'admin@example.org',
            displayName: 'Admin Muster',
            facilityId: null,
            carrierId: null,
            isActive: true,
            preferences: new UserMailPreferences(
                receiveNotificationEmails: true,
                receiveRequestDecisionEmails: true,
                receiveOwnScheduleChangeEmails: true,
                receiveSchedulePublishEmail: false,
                receiveSupportTicketEmails: false,
            ),
        );
        self::assertFalse($policy->shouldSendEmail($supportOptOutRecipient, MailTriggerType::Notifications, true, null, null, NotificationType::SupportTicketCreated));
        self::assertFalse($policy->shouldSendEmail($supportOptOutRecipient, MailTriggerType::Notifications, true, null, null, NotificationType::SupportTicketAssigned));
        self::assertFalse($policy->shouldSendEmail($supportOptOutRecipient, MailTriggerType::Notifications, true, null, null, NotificationType::SupportTicketReporterReplied));
        self::assertTrue($policy->shouldSendEmail($supportOptOutRecipient, MailTriggerType::Notifications, true, null, null, NotificationType::SickReportSubmitted));
    }
}
