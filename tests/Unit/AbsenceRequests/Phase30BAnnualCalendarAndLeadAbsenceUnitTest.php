<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\AnnualCalendarAbsenceEntry;
use App\AbsenceRequests\Domain\AnnualCalendarDay;
use App\AbsenceRequests\Domain\AnnualCalendarRequestInput;
use App\AbsenceRequests\Domain\AnnualCalendarSickInput;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\MailRecipientLookupInterface;
use App\Contracts\Notifications\MailRecipientProfile;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailSendResult;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Notifications\Infrastructure\Mail\NotificationEmailBridge;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;

final class Phase30BAnnualCalendarAndLeadAbsenceUnitTest extends TestCase
{
    public function testDirectAbsenceEntityLifecycleConfirmationDisputeAndCancellationCleanup(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000003001');
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000003002');
        $leadUserId = UserId::fromString('01950000-0000-7000-8000-000000003003');
        $now = new \DateTimeImmutable('2027-01-05 09:00:00', new \DateTimeZone('UTC'));

        // 1) Self-submitted request cannot be confirmed/disputed via Four-Eyes flow
        $selfReq = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000003010',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $leadUserId,
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-01-11'),
            endDate: new \DateTimeImmutable('2027-01-12'),
            createdAt: $now,
        );
        self::assertFalse($selfReq->isRecordedByManagement());
        self::assertSame(AbsenceEmployeeConfirmationStatus::NotRequired, $selfReq->getEmployeeConfirmationStatus());

        try {
            $selfReq->confirmByEmployee($now);
            self::fail('Expected self-submitted request to reject confirmByEmployee().');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Vier-Augen-Prinzip', $e->getMessage());
        }

        // 2) Management-recorded with linked account -> Pending -> Disputed -> Confirmed
        $directReq = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000003011',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $leadUserId,
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-01-11'),
            endDate: new \DateTimeImmutable('2027-01-12'),
            createdAt: $now,
        );
        $directReq->markRecordedByManagement(
            actorUserId: $leadUserId,
            actorDisplayName: 'Leitung Test',
            recordedAt: $now,
            confirmationStatus: AbsenceEmployeeConfirmationStatus::Pending,
            decisionReason: 'Muendlich abgestimmt',
        );

        self::assertTrue($directReq->isRecordedByManagement());
        self::assertSame(AbsenceRequestStatus::Approved, $directReq->getStatus());
        self::assertSame(AbsenceEmployeeConfirmationStatus::Pending, $directReq->getEmployeeConfirmationStatus());
        self::assertSame('Bestaetigung ausstehend', $directReq->getEmployeeConfirmationStatus()->label());
        self::assertTrue($directReq->getEmployeeConfirmationStatus()->requiresAction());

        $disputedAt = $now->modify('+1 hour');
        $directReq->disputeByEmployee('  Bitte nur Montag eintragen  ', $disputedAt);
        self::assertSame(AbsenceEmployeeConfirmationStatus::Disputed, $directReq->getEmployeeConfirmationStatus());
        self::assertSame('Rueckfrage offen', $directReq->getEmployeeConfirmationStatus()->label());
        self::assertSame('Bitte nur Montag eintragen', $directReq->getEmployeeConfirmationNote());
        self::assertEquals($disputedAt, $directReq->getEmployeeConfirmedAt());

        $confirmedAt = $now->modify('+2 hours');
        $directReq->confirmByEmployee($confirmedAt);
        self::assertSame(AbsenceEmployeeConfirmationStatus::Confirmed, $directReq->getEmployeeConfirmationStatus());
        self::assertSame('Bestaetigt', $directReq->getEmployeeConfirmationStatus()->label());
        self::assertNull($directReq->getEmployeeConfirmationNote());
        self::assertEquals($confirmedAt, $directReq->getEmployeeConfirmedAt());
        self::assertFalse($directReq->getEmployeeConfirmationStatus()->requiresAction());

        // 3) Cancelling due to sick leave clears pending confirmation so no orphan remains
        $directPending = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000003012',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $leadUserId,
            type: AbsenceRequestType::Azv,
            startDate: new \DateTimeImmutable('2027-01-13'),
            endDate: new \DateTimeImmutable('2027-01-13'),
            createdAt: $now,
        );
        $directPending->markRecordedByManagement($leadUserId, 'Leitung Test', $now, AbsenceEmployeeConfirmationStatus::Pending);
        $directPending->cancelDueToSickLeave($now->modify('+30 minutes'), 'Ersetzt durch Krankmeldung');
        self::assertSame(AbsenceRequestStatus::Cancelled, $directPending->getStatus());
        self::assertSame(AbsenceEmployeeConfirmationStatus::NotRequired, $directPending->getEmployeeConfirmationStatus());
    }

    public function testAnnualCalendarAggregatesTypesQuotasPeriodRulesAndPendingLimitsAccurately(): void
    {
        $evaluator = new AbsenceQuotaEvaluator();
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000003100');
        $areaMitte = AreaId::fromString('01950000-0000-7000-8000-000000003101');
        $areaSued = AreaId::fromString('01950000-0000-7000-8000-000000003102');

        $staffA = StaffId::fromString('01950000-0000-7000-8000-000000003111');
        $staffB = StaffId::fromString('01950000-0000-7000-8000-000000003112');
        $staffC = StaffId::fromString('01950000-0000-7000-8000-000000003113');
        $staffSued = StaffId::fromString('01950000-0000-7000-8000-000000003114');
        $staffInactive = StaffId::fromString('01950000-0000-7000-8000-000000003115');
        $staffSeconded = StaffId::fromString('01950000-0000-7000-8000-000000003116');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Jahreskalender',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord($staffA, 'Anna Mitte', 'P-1', $areaMitte, false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
                new StaffMemberRecord($staffB, 'Berta Mitte', 'P-2', $areaMitte, false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 1, true),
                new StaffMemberRecord($staffC, 'Carla Mitte', 'P-3', $areaMitte, false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 2, true),
                new StaffMemberRecord($staffSued, 'Dora Sued', 'P-4', $areaSued, false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 3, true),
                new StaffMemberRecord($staffInactive, 'Inaktiv Alt', 'P-5', $areaMitte, false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 4, false),
                new StaffMemberRecord($staffSeconded, 'Abgeordnet Gast', 'P-6', $areaMitte, false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 5, true),
            ],
            weeks: [
                // 2027-01-01 is Friday (KW 53 of 2026); KW 1 of 2027 is Mon 2027-01-04 .. Fri 2027-01-08
                new WeekScheduleRecord(
                    weekNumber: 1,
                    facilityDayNotices: [
                        1 => 'Feiertag', // 2027-01-04
                    ],
                    employeeRows: [
                        new EmployeeWeekRecord($staffC, [
                            // 2027-01-05 (Tue): schedule-only RT entry
                            2 => new DayEntryRecord(2, dayNote: 'Regenerationstag'),
                        ]),
                    ],
                ),
            ],
        );

        $rules = [
            new QuotaRuleDefinition('default', 'Standard', null, null, maxPerArea: 3, maxPerFacility: 6),
            new QuotaRuleDefinition('jan-limit', 'Januar-Limit', '2027-01-01', '2027-01-31', maxPerArea: 2, maxPerFacility: 4),
        ];

        $requests = [
            // 2027-01-06 (Wed): 1 approved Urlaub in Mitte -> tight (1/2)
            new AnnualCalendarRequestInput('r1', $staffA, AbsenceRequestType::Urlaub, AbsenceRequestStatus::Approved, '2027-01-06', '2027-01-07', 'Urlaub', null, true, AbsenceEmployeeConfirmationStatus::Pending),
            // 2027-01-07 (Thu): 2nd approved AZV in Mitte -> reached (2/2!)
            new AnnualCalendarRequestInput('r2', $staffB, AbsenceRequestType::Azv, AbsenceRequestStatus::Approved, '2027-01-07', '2027-01-07', 'AZV'),
            // 2027-01-08 (Fri): 0 approved + 2 pending in Mitte -> tight (pending reaches limit 0+2 >= 2!)
            new AnnualCalendarRequestInput('r3', $staffA, AbsenceRequestType::Urlaub, AbsenceRequestStatus::Pending, '2027-01-08', '2027-01-08', 'Urlaub'),
            new AnnualCalendarRequestInput('r4', $staffB, AbsenceRequestType::OvertimeReductionDay, AbsenceRequestStatus::Pending, '2027-01-08', '2027-01-08', 'Mehrzeitabbau'),
            // 2027-02-02 (Tue): outside Jan rule -> Standard rule max 3/area -> 1 approved -> open (1/3 < 2 and < 75%)
            new AnnualCalendarRequestInput('r5', $staffA, AbsenceRequestType::Urlaub, AbsenceRequestStatus::Approved, '2027-02-02', '2027-02-02', 'Urlaub'),
            // Inactive & seconded staff on 2027-01-12 must be excluded!
            new AnnualCalendarRequestInput('r6', $staffInactive, AbsenceRequestType::Urlaub, AbsenceRequestStatus::Approved, '2027-01-12', '2027-01-12', 'Urlaub'),
            new AnnualCalendarRequestInput('r7', $staffSeconded, AbsenceRequestType::Urlaub, AbsenceRequestStatus::Approved, '2027-01-12', '2027-01-12', 'Urlaub'),
            // Sued staff on 2027-01-06
            new AnnualCalendarRequestInput('r8', $staffSued, AbsenceRequestType::Urlaub, AbsenceRequestStatus::Approved, '2027-01-06', '2027-01-06', 'Urlaub'),
        ];

        $sickLeaves = [
            new AnnualCalendarSickInput($staffC, SickLeaveType::KrankMitAttest, '2027-01-07', '2027-01-07'),
        ];

        $secondments = [
            $staffSeconded->toString() => [
                new StaffSecondmentRecord(
                    id: 'sec-1',
                    carrierId: 'car-1',
                    staffId: $staffSeconded->toString(),
                    sourceFacilityId: $facilityId->toString(),
                    targetFacilityId: 'fac-other',
                    startDate: '2027-01-11',
                    endDate: '2027-01-15',
                    createdByUserId: 'u1',
                    createdAt: new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC')),
                ),
            ],
        ];

        $areasById = [
            $areaMitte->toString() => 'Mitte',
            $areaSued->toString() => 'Sued',
        ];
        $notices = [2027 => [1 => [1 => 'Feiertag']]];

        // A) Sensitive view, filtered to area Mitte
        $projection = $evaluator->buildManagementAnnualCalendar(
            year: 2027,
            selectedAreaId: $areaMitte,
            allowedAreaIds: [],
            snapshotsByYear: [2027 => $snapshot],
            absenceRequests: $requests,
            sickLeaves: $sickLeaves,
            outgoingSecondmentsByStaff: $secondments,
            rules: $rules,
            areasById: $areasById,
            facilityDayNoticesByYearWeek: $notices,
            canViewSensitive: true,
        );

        self::assertCount(12, $projection->months);
        self::assertSame(365, count($projection->daysByDateIso));

        // Holiday: 2027-01-04
        self::assertSame(AnnualCalendarDay::STATUS_HOLIDAY, $projection->daysByDateIso['2027-01-04']->status);

        // 2027-01-05: 1 schedule RT in Mitte -> tight (1/2)
        $dayJan05 = $projection->daysByDateIso['2027-01-05'];
        self::assertSame(AnnualCalendarDay::STATUS_TIGHT, $dayJan05->status);
        self::assertSame(1, $dayJan05->approvedCount);
        self::assertSame(1, $dayJan05->approvedByCategory[AnnualCalendarAbsenceEntry::CATEGORY_RT] ?? 0);

        // 2027-01-06: 1 Urlaub in Mitte (1/2 tight), 2 in facility (Mitte + Sued)
        $dayJan06 = $projection->daysByDateIso['2027-01-06'];
        self::assertSame(AnnualCalendarDay::STATUS_TIGHT, $dayJan06->status);
        self::assertNotNull($dayJan06->ruleStatus);
        self::assertSame('Januar-Limit', $dayJan06->ruleStatus->ruleName);
        self::assertSame(1, $dayJan06->ruleStatus->areaCurrentCount);
        self::assertSame(2, $dayJan06->ruleStatus->areaMaxAllowed);
        self::assertSame(2, $dayJan06->ruleStatus->facilityCurrentCount);
        self::assertSame('1/2', $dayJan06->compactBadgeText);

        // 2027-01-07: 2 approved (Urlaub + AZV) + 1 sick (KA, does NOT count toward quota) -> reached (2/2)
        $dayJan07 = $projection->daysByDateIso['2027-01-07'];
        self::assertSame(AnnualCalendarDay::STATUS_REACHED, $dayJan07->status);
        self::assertSame(2, $dayJan07->approvedCount);
        self::assertSame(1, $dayJan07->sickCount);
        self::assertNotNull($dayJan07->ruleStatus);
        self::assertTrue($dayJan07->ruleStatus->isAreaReached);
        self::assertSame(0, $dayJan07->ruleStatus->areaRemainingSlots());
        self::assertSame('2/2', $dayJan07->compactBadgeText);
        self::assertStringContainsString('Limit erreicht', $dayJan07->ariaLabel);
        self::assertStringContainsString('Krankmeldung', $dayJan07->ariaLabel);

        // 2027-01-08: 0 approved + 2 pending in Mitte -> tight (pending reaches limit!)
        $dayJan08 = $projection->daysByDateIso['2027-01-08'];
        self::assertSame(AnnualCalendarDay::STATUS_TIGHT, $dayJan08->status);
        self::assertSame(0, $dayJan08->approvedCount);
        self::assertSame(2, $dayJan08->pendingCount);
        self::assertNotNull($dayJan08->ruleStatus);
        self::assertTrue($dayJan08->ruleStatus->isAreaTight);

        // 2027-01-12: inactive & seconded excluded -> 0 entries, status none
        $dayJan12 = $projection->daysByDateIso['2027-01-12'];
        self::assertSame(AnnualCalendarDay::STATUS_NONE, $dayJan12->status);
        self::assertSame([], $dayJan12->entries);

        // 2027-02-02: Standard rule (max 3/area), 1 approved -> open!
        $dayFeb02 = $projection->daysByDateIso['2027-02-02'];
        self::assertSame(AnnualCalendarDay::STATUS_OPEN, $dayFeb02->status);
        self::assertNotNull($dayFeb02->ruleStatus);
        self::assertSame('Standard', $dayFeb02->ruleStatus->ruleName);
        self::assertSame(1, $dayFeb02->ruleStatus->areaCurrentCount);
        self::assertSame(3, $dayFeb02->ruleStatus->areaMaxAllowed);

        // B) Art. 9 DSGVO masking (canViewSensitive = false) & Planer area isolation (allowedAreaIds = [Mitte])
        $maskedProjection = $evaluator->buildManagementAnnualCalendar(
            year: 2027,
            selectedAreaId: null,
            allowedAreaIds: [$areaMitte],
            snapshotsByYear: [2027 => $snapshot],
            absenceRequests: $requests,
            sickLeaves: $sickLeaves,
            outgoingSecondmentsByStaff: $secondments,
            rules: $rules,
            areasById: $areasById,
            facilityDayNoticesByYearWeek: $notices,
            canViewSensitive: false,
        );

        // On 2027-01-06, Dora Sued MUST NOT appear in entries for Mitte-only planner!
        $maskedJan06 = $maskedProjection->daysByDateIso['2027-01-06'];
        $namesJan06 = array_map(static fn (AnnualCalendarAbsenceEntry $e): string => $e->staffDisplayName, $maskedJan06->entries);
        self::assertSame(['Anna Mitte'], $namesJan06);

        // On 2027-01-07, sick leave for Carla Mitte MUST be masked to neutral "Abwesend" with zero health codes!
        $maskedJan07 = $maskedProjection->daysByDateIso['2027-01-07'];
        self::assertSame(0, $maskedJan07->sickCount);
        self::assertSame(3, $maskedJan07->approvedCount); // 2 approved + 1 neutral masked
        self::assertStringNotContainsString('Krank', $maskedJan07->ariaLabel);
        self::assertStringNotContainsString('KA', $maskedJan07->ariaLabel);

        $carlaEntries = array_values(array_filter(
            $maskedJan07->entries,
            static fn (AnnualCalendarAbsenceEntry $e): bool => $e->staffDisplayName === 'Carla Mitte',
        ));
        self::assertCount(1, $carlaEntries);
        self::assertFalse($carlaEntries[0]->isSick);
        self::assertSame('Abwesend', $carlaEntries[0]->typeLabel);
        self::assertSame('A', $carlaEntries[0]->shortCode);
        self::assertSame(AnnualCalendarAbsenceEntry::CATEGORY_ABSENT_NEUTRAL, $carlaEntries[0]->category);
    }

    public function testNotificationEmailBridgeUsesNeutralArt9SafeCopyWithoutFreeTextNotes(): void
    {
        $recipientUserId = UserId::fromString('01950000-0000-7000-8000-000000003201');
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000003202');

        $recipientLookup = $this->createStub(MailRecipientLookupInterface::class);
        $recipientLookup->method('findByUserId')->willReturn(new MailRecipientProfile(
            email: 'real.user@example.org',
            displayName: 'Erika Muster',
            facilityId: $facilityId,
            carrierId: null,
            isActive: true,
            preferences: UserMailPreferences::defaults(),
        ));

        $facilityDirectory = $this->createStub(FacilityDirectoryInterface::class);
        $carrierDirectory = $this->createStub(CarrierDirectoryInterface::class);

        $sentMessages = [];
        $mailer = $this->createStub(OutboundMailerPortInterface::class);
        $mailer->method('isTriggerEnabledForScope')->willReturn(true);
        $mailer->method('sendForScope')->willReturnCallback(
            static function () use (&$sentMessages): MailSendResult {
                /** @var OutboundEmailMessage $msg */
                $msg = func_get_arg(3);
                $sentMessages[] = $msg;

                return MailSendResult::ok(MailScopeType::Facility);
            },
        );

        $bridge = new NotificationEmailBridge(
            recipientLookup: $recipientLookup,
            facilityDirectory: $facilityDirectory,
            carrierDirectory: $carrierDirectory,
            outboundMailer: $mailer,
            requestStack: new RequestStack(),
            logger: new NullLogger(),
        );

        $secretFreeText = 'VERTRAULICHE-NOTIZ-XYZ-987';
        $bridge->deliverForItem(new NotificationDispatchItem(
            recipientUserId: $recipientUserId,
            facilityId: $facilityId,
            type: NotificationType::AbsenceRecordedConfirmationRequired,
            title: 'Urlaub eingetragen: '.$secretFreeText,
            body: 'Details: '.$secretFreeText,
            actionUrl: '/facilities/'.$facilityId->toString().'/requests?tab=requests#ar-confirm-card',
        ));
        $bridge->deliverForItem(new NotificationDispatchItem(
            recipientUserId: $recipientUserId,
            facilityId: $facilityId,
            type: NotificationType::AbsenceRecordedDisputed,
            title: 'Rueckfrage: '.$secretFreeText,
            body: 'Text: '.$secretFreeText,
            actionUrl: '/facilities/'.$facilityId->toString().'/requests?tab=approvals#ar-disputed-entries',
        ));

        self::assertCount(2, $sentMessages);
        foreach ($sentMessages as $message) {
            self::assertStringNotContainsString($secretFreeText, $message->subject);
            self::assertStringNotContainsString($secretFreeText, $message->textBody);
            self::assertStringNotContainsString($secretFreeText, $message->htmlBody ?? '');
            self::assertStringContainsString('im Portal', $message->textBody);
        }
    }
}
