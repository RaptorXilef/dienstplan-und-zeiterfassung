<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryHandler;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryQuery;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverCommand;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverHandler;
use App\Reporting\Application\YearRollover\YearRolloverOptions;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class OvertimeCreditWorkflowTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testLeitungGrantsCreditIntegratesAcrossScheduleTimesheetAnnualSummaryRolloverAndRevocation(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-20 09:00:00', $utc));

        $facility = $this->createFacility('Kita Mehrzeit Gutschrift', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 4,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::Schedule,
        ));

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Elementar'));

        $staffId = StaffId::fromString('019b9100-0000-7000-8000-000000000001');
        $exactEightHourBlock = new ShiftBlockRecord(8, 0, 16, 30);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Clara Fachkraft',
                    personnelNumber: 'CF-01',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 25,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, $exactEightHourBlock),
                                2 => new DayEntryRecord(2, $exactEightHourBlock),
                                3 => new DayEntryRecord(3, $exactEightHourBlock),
                                4 => new DayEntryRecord(4, $exactEightHourBlock),
                                5 => new DayEntryRecord(5, $exactEightHourBlock),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-oc@example.test',
            displayName: 'Sabine Leitung',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'clara-oc@example.test',
            displayName: 'Clara Fachkraft',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        // 1. Leitung opens /overtime-credits and checks hidden custom reason field by default
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-overtime-credit-custom-wrap][hidden]');
        self::assertSelectorNotExists('[data-overtime-credit-custom-note][required]');
        $grantToken = (string) $crawler->filter('[data-overtime-credit-form] input[name="_token"]')->attr('value');

        // 2. "Sonstiges" without free text is rejected cleanly
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), [
            '_token' => $grantToken,
            'staff_id' => $staffId->toString(),
            'credit_date' => '2026-06-16',
            'hours' => '1',
            'minutes' => '30',
            'reason_preset' => 'Sonstiges',
            'reason_note' => '',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich');

        // 3. Leitung grants +01:30 h with 1-click Kita preset
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        $grantToken = (string) $crawler->filter('[data-overtime-credit-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), [
            '_token' => $grantToken,
            'staff_id' => $staffId->toString(),
            'credit_date' => '2026-06-16',
            'hours' => '1',
            'minutes' => '30',
            'reason_preset' => 'MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)',
            'reason_note' => '',
        ]);
        self::assertResponseRedirects();
        $crawlerAfterGrant = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', '+01:30 h');
        self::assertSelectorTextContains('body', 'MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)');
        self::assertSelectorTextContains('body', 'Sabine Leitung');
        self::assertSelectorTextContains('body', 'Aktiv');

        // Verify persistence + Security Audit Log + In-App Notification
        $this->entityManager->clear();
        /** @var OvertimeCreditRepositoryInterface $creditRepo */
        $creditRepo = static::getContainer()->get(OvertimeCreditRepositoryInterface::class);
        $credits = $creditRepo->findByFacility($facility->getId());
        self::assertCount(1, $credits);
        $credit = $credits[0];
        self::assertTrue($credit->isActive());
        self::assertSame(90, $credit->effectiveMinutes());

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $grantAudits = $auditRepo->findLatest(10, SecurityAuditAction::OvertimeCreditGranted->value);
        self::assertCount(1, $grantAudits);
        self::assertSame($credit->id, $grantAudits[0]->getTargetId());

        /** @var NotificationRepositoryInterface $notificationRepo */
        $notificationRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        $empNotifications = $notificationRepo->findForUser($employee->getId(), false, 10);
        self::assertCount(1, $empNotifications);
        self::assertSame(NotificationType::OvertimeCreditGranted, $empNotifications[0]->getType());
        self::assertStringContainsString('+01:30 h', $empNotifications[0]->getBody());
        self::assertStringContainsString('MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)', $empNotifications[0]->getBody());

        // 4. Verify Weekly Schedule (KW 25/2026): Soll stays 40:00, balance becomes +01:30 with credit badge
        $scheduleCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/25?detail=4', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('40:00', trim($scheduleCrawler->filter('[data-metric="weeklyTarget"]')->first()->text()));
        self::assertSame('40:00', trim($scheduleCrawler->filter('[data-metric="weeklyActual"]')->first()->text()));
        self::assertSame('+01:30', trim($scheduleCrawler->filter('[data-metric="weeklyDelta"]')->first()->text()));
        self::assertSame('+01:30', trim($scheduleCrawler->filter('[data-metric="overtimeBalance"]')->first()->text()));
        self::assertSelectorTextContains('[data-metric="weeklyOvertimeCredit"]', '+01:30 h Mehrzeit-Gutschrift');

        // 5. Verify Monthly Timesheet (June 2026, checked as completed in July)
        $clock->setNow(new \DateTimeImmutable('2026-07-05 09:00:00', $utc));
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/6', $facility->getIdString(), $staffId->toString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.timesheet-credits-section', '16.06.2026');
        self::assertSelectorTextContains('.timesheet-credits-section', '+01:30 h');
        self::assertSelectorTextContains('.timesheet-credits-section', 'MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)');
        self::assertSelectorTextContains('.timesheet-credits-section', 'Sabine Leitung');
        self::assertSelectorTextContains('.timesheet-carryover-summary', '+01:30');

        // 6. Verify Annual Summary 2026 and Year Rollover 2026 -> 2027
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.annual-summary-table', '+01:30');

        /** @var ExecuteYearRolloverHandler $rolloverHandler */
        $rolloverHandler = static::getContainer()->get(ExecuteYearRolloverHandler::class);
        $rolloverResult = $rolloverHandler->handle(new ExecuteYearRolloverCommand(
            facilityId: $facility->getId(),
            sourceYear: 2026,
            options: new YearRolloverOptions(
                carryOverLeave: true,
                carryOverOvertime: true,
                carryOverAzv: true,
                carryOverRegeneration: true,
                includeInactiveStaff: false,
                updateFacilityPlanningYear: false,
                confirmOverwrite: true,
            ),
            actor: $leitung,
        ));
        self::assertCount(1, $rolloverResult->targetSnapshot->staffMembers);
        self::assertSame(90, $rolloverResult->targetSnapshot->staffMembers[0]->overtimeCarryoverMinutes);

        // 7. Verify employee sees own credit on personal /time-tracking dashboard
        $this->loginUserWithMfa($employee);
        $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-own-overtime-credits]', '+01:30 h');
        self::assertSelectorTextContains('[data-own-overtime-credits]', 'MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)');
        self::assertSelectorTextContains('[data-own-overtime-credits]', 'Sabine Leitung');

        // 8. Leitung revokes the credit with mandatory reason
        $this->loginUserWithMfa($leitung);
        $revokeToken = (string) $crawlerAfterGrant->filter('#overtime-credit-revoke-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/%s/revoke', $facility->getIdString(), $credit->id), [
            '_token' => $revokeToken,
            'revocation_reason' => 'Versehentlich fuer falschen Tag gebucht',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', 'revisionssicher storniert');
        self::assertSelectorTextContains('body', 'Storniert');
        self::assertSelectorTextContains('body', 'Versehentlich fuer falschen Tag gebucht');

        // Verify credit is NOT deleted, effective minutes = 0, audit + notification recorded
        $this->entityManager->clear();
        $reloadedCredit = $creditRepo->findById($facility->getId(), $credit->id);
        self::assertNotNull($reloadedCredit);
        self::assertFalse($reloadedCredit->isActive());
        self::assertSame(0, $reloadedCredit->effectiveMinutes());

        $revokeAudits = $auditRepo->findLatest(10, SecurityAuditAction::OvertimeCreditRevoked->value);
        self::assertCount(1, $revokeAudits);
        self::assertSame($credit->id, $revokeAudits[0]->getTargetId());

        $empNotificationsAfterRevoke = $notificationRepo->findForUser($employee->getId(), false, 10);
        self::assertCount(2, $empNotificationsAfterRevoke);
        self::assertSame(NotificationType::OvertimeCreditRevoked, $empNotificationsAfterRevoke[0]->getType());
        self::assertStringContainsString('Versehentlich fuer falschen Tag gebucht', $empNotificationsAfterRevoke[0]->getBody());

        // 9. Verify balances reverted to 00:00 across Schedule, Timesheet, and Annual Summary
        $scheduleAfterRevoke = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/25?detail=4', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('00:00', trim($scheduleAfterRevoke->filter('[data-metric="overtimeBalance"]')->first()->text()));
        self::assertSame(0, $scheduleAfterRevoke->filter('[data-metric="weeklyOvertimeCredit"]')->count());

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/6', $facility->getIdString(), $staffId->toString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.timesheet-carryover-summary', '00:00');
        self::assertSelectorTextContains('.timesheet-credits-section', 'Storniert');

        /** @var BuildAnnualSummaryHandler $annualHandler */
        $annualHandler = static::getContainer()->get(BuildAnnualSummaryHandler::class);
        $summaryAfterRevoke = $annualHandler->handle(new BuildAnnualSummaryQuery($facility->getId(), 2026, $leitung));
        self::assertCount(1, $summaryAfterRevoke->rows);
        self::assertSame(0, $summaryAfterRevoke->rows[0]->totalOvertimeCreditMinutes);
        self::assertSame(0, $summaryAfterRevoke->rows[0]->endOvertimeMinutes);
    }

    public function testPlanerAndMitarbeiterReceive403AndColleaguesHaveStrictDsgvoIsolation(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-16 09:00:00', $utc));

        $facility = $this->createFacility('Kita RBAC DSGVO', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::Schedule,
        ));

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staffAId = StaffId::fromString('019b9100-0000-7000-8000-000000000101');
        $staffBId = StaffId::fromString('019b9100-0000-7000-8000-000000000102');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffAId,
                    displayName: 'Anna Alpha',
                    personnelNumber: null,
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staffBId,
                    displayName: 'Ben Beta',
                    personnelNumber: null,
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-rbac-oc@example.test',
            displayName: 'Leitung RBAC',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $planer = $this->createUser(
            email: 'planer-rbac-oc@example.test',
            displayName: 'Planer RBAC',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$area->getId()],
        );
        $empA = $this->createUser(
            email: 'anna-rbac-oc@example.test',
            displayName: 'Anna Alpha',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAId,
        );
        $empB = $this->createUser(
            email: 'ben-rbac-oc@example.test',
            displayName: 'Ben Beta',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffBId,
        );

        // Leitung grants a secret credit to Anna Alpha
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        $token = (string) $crawler->filter('[data-overtime-credit-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), [
            '_token' => $token,
            'staff_id' => $staffAId->toString(),
            'credit_date' => '2026-06-16',
            'hours' => '2',
            'minutes' => '0',
            'reason_preset' => 'Sonstiges',
            'reason_note' => 'Vertrauliche Elternarbeit Anna',
        ]);
        self::assertResponseRedirects();

        /** @var OvertimeCreditRepositoryInterface $creditRepo */
        $creditRepo = static::getContainer()->get(OvertimeCreditRepositoryInterface::class);
        $credits = $creditRepo->findByFacility($facility->getId());
        self::assertCount(1, $credits);
        $creditId = $credits[0]->id;

        // Planer MUST get 403 on GET, grant, and revoke
        $this->loginUserWithMfa($planer);
        $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/%s/revoke', $facility->getIdString(), $creditId), ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Mitarbeiter MUST get 403 on GET, grant, and revoke
        $this->loginUserWithMfa($empA);
        $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/%s/revoke', $facility->getIdString(), $creditId), ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Colleague Ben Beta MUST NEVER see Anna's credit on /time-tracking, /schedule, or /reports/areas
        $this->loginUserWithMfa($empB);
        $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Vertrauliche Elternarbeit Anna', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/25', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Mehrzeit-Gutschrift', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Vertrauliche Elternarbeit Anna', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/25', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Vertrauliche Elternarbeit Anna', (string) $this->client->getResponse()->getContent());
    }

    public function testKitaYearCutoffDateSeparatesOvertimeCreditsByPeriod(): void
    {
        $facility = $this->createFacility('Kita Stichtag 31.07.', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 4,
            annualSummaryCutoffOverride: AnnualCutoffDate::kitaYear(),
            updateAnnualSummaryCutoff: true,
        ));

        $staffId = StaffId::fromString('019b9100-0000-7000-8000-000000000201');
        $staffRecord = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Klara Kitajahr',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        foreach ([2025, 2026, 2027] as $year) {
            $workspaceRepo->save(new WorkspaceSnapshot(
                facilityId: $facility->getId(),
                planningYear: $year,
                facilityName: $facility->getName(),
                facilityType: $facility->getType(),
                breakCalculationSetting: BreakCalculationSetting::MinuteExact,
                staffMembers: [$staffRecord],
            ));
        }

        $leitung = $this->createUser('leitung-kitajahr-oc@example.test', 'Leitung Kitajahr', 'Password12345!', UserRole::Leitung, $facility->getId());
        $this->loginUserWithMfa($leitung);

        // Credit 1: 2026-07-15 (+01:30 = 90 min) -> belongs to Kita-Jahr 2025/2026 (endYear=2026)
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        $token = (string) $crawler->filter('[data-overtime-credit-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), [
            '_token' => $token,
            'staff_id' => $staffId->toString(),
            'credit_date' => '2026-07-15',
            'hours' => '1',
            'minutes' => '30',
            'reason_preset' => 'Vorbereitung / Dokumentation zu Hause',
        ]);
        self::assertResponseRedirects();

        // Credit 2: 2026-08-10 (+02:00 = 120 min) -> belongs to Kita-Jahr 2026/2027 (endYear=2027)
        $crawler2 = $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        $token2 = (string) $crawler2->filter('[data-overtime-credit-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), [
            '_token' => $token2,
            'staff_id' => $staffId->toString(),
            'credit_date' => '2026-08-10',
            'hours' => '2',
            'minutes' => '0',
            'reason_preset' => 'Elternabend / Veranstaltung',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var BuildAnnualSummaryHandler $annualHandler */
        $annualHandler = static::getContainer()->get(BuildAnnualSummaryHandler::class);

        $summary2026 = $annualHandler->handle(new BuildAnnualSummaryQuery($facility->getId(), 2026, $leitung));
        self::assertSame('2025/2026', $summary2026->periodKey);
        self::assertSame(90, $summary2026->rows[0]->totalOvertimeCreditMinutes);
        self::assertSame(90, $summary2026->rows[0]->endOvertimeMinutes);

        $summary2027 = $annualHandler->handle(new BuildAnnualSummaryQuery($facility->getId(), 2027, $leitung));
        self::assertSame('2026/2027', $summary2027->periodKey);
        self::assertSame(120, $summary2027->rows[0]->totalOvertimeCreditMinutes);
        self::assertSame(120, $summary2027->rows[0]->endOvertimeMinutes);
    }

    public function testFileZipModeRoundtripAndLegacyZipImportWithoutOvertimeCreditsKey(): void
    {
        $this->client->disableReboot();

        $facility = $this->createFacility('Kita FileZip Gutschrift', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $leitung = $this->createUser('leitung-zip-oc@example.test', 'Leitung Zip', 'Password12345!', UserRole::Leitung, $facility->getId());
        $this->loginUserWithMfa($leitung);

        // Initialize FileZip workspace via UI and add a staff member via HTTP form
        $wsCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->submit($wsCrawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();

        $staffNewCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $staffForm = $staffNewCrawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Maren Datei',
            'personnel_number' => 'MD-01',
            'weekly_work_days' => '5',
            'weekly_hours' => '40',
            'annual_leave_days' => '30',
        ]);
        $this->client->submit($staffForm);
        self::assertResponseRedirects();

        // Grant +01:30 credit in FileZip mode
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/overtime-credits', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('[data-overtime-credit-form] input[name="_token"]')->attr('value');
        $staffIdValue = (string) $crawler->filter('#oc-staff-id option[value!=""]')->first()->attr('value');
        self::assertNotSame('', $staffIdValue);

        $this->client->request('POST', sprintf('/facilities/%s/overtime-credits/grant', $facility->getIdString()), [
            '_token' => $token,
            'staff_id' => $staffIdValue,
            'credit_date' => '2026-06-16',
            'hours' => '1',
            'minutes' => '30',
            'reason_preset' => 'Sonderarbeit ausserhalb der Dienstzeit',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Sonderarbeit ausserhalb der Dienstzeit');
        self::assertSelectorTextContains('.banner-warning', 'Ungespeicherte Sitzungsdaten');

        // Export .zip, clear session via UI, re-import .zip via UI upload, and verify credit + balance survive intact!
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download?year=2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $exportedZip = (string) $this->client->getResponse()->getContent();
        self::assertNotSame('', $exportedZip);

        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        $decodedExport = $codec->decode($exportedZip, $facility->getId());
        self::assertCount(1, $decodedExport->overtimeCredits);
        self::assertSame(90, $decodedExport->overtimeCredits[0]->effectiveMinutes());
        self::assertSame('Sonderarbeit ausserhalb der Dienstzeit', $decodedExport->overtimeCredits[0]->reason);

        // Clear FileZip session via UI
        $wsLoadedCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->submit($wsLoadedCrawler->selectButton('Sitzung schliessen')->form());
        self::assertResponseRedirects();

        // Upload exported .zip back into session
        $wsEmptyCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $uploadToken = (string) $wsEmptyCrawler->filter('form[action$="/workspace/upload"] input[name="_token"]')->attr('value');
        $tmpUpload = tempnam(sys_get_temp_dir(), 'dpz_oc_upload_');
        self::assertIsString($tmpUpload);
        file_put_contents($tmpUpload, $exportedZip);
        try {
            $uploadedFile = new UploadedFile($tmpUpload, 'workspace-2026.zip', 'application/zip', null, true);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facility->getIdString()),
                ['_token' => $uploadToken],
                ['workspace_archive' => $uploadedFile],
            );
            self::assertResponseRedirects();
        } finally {
            @unlink($tmpUpload);
        }

        // Verify credit & annual summary reflect +01:30 after re-import
        $this->client->request('GET', sprintf('/facilities/%s/overtime-credits?year=2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Sonderarbeit ausserhalb der Dienstzeit');
        self::assertSelectorTextContains('body', '+01:30 h');

        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.annual-summary-table', '+01:30');

        // Verify legacy .zip archive WITHOUT "overtime_credits" key imports cleanly with []
        $legacyZip = $this->buildLegacyZipWithoutOvertimeCredits($exportedZip);
        $decodedLegacy = $codec->decode($legacyZip, $facility->getId());
        self::assertSame([], $decodedLegacy->overtimeCredits);
        self::assertCount(1, $decodedLegacy->staffMembers);
    }

    private function buildLegacyZipWithoutOvertimeCredits(string $validZipBinary): string
    {
        $srcTmp = tempnam(sys_get_temp_dir(), 'dpz_leg_src_');
        $dstTmp = tempnam(sys_get_temp_dir(), 'dpz_leg_dst_');
        self::assertIsString($srcTmp);
        self::assertIsString($dstTmp);

        try {
            file_put_contents($srcTmp, $validZipBinary);
            $srcZip = new \ZipArchive();
            self::assertTrue($srcZip->open($srcTmp, \ZipArchive::RDONLY));
            $manifestRaw = (string) $srcZip->getFromName('manifest.json');
            $workspaceRaw = (string) $srcZip->getFromName('workspace.json');
            $srcZip->close();

            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestRaw, true, 64, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $workspace */
            $workspace = json_decode($workspaceRaw, true, 64, JSON_THROW_ON_ERROR);
            unset($workspace['overtime_credits']);

            $newWorkspaceJson = json_encode($workspace, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $manifest['checksum_sha256'] = hash('sha256', $newWorkspaceJson);
            $newManifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

            $dstZip = new \ZipArchive();
            self::assertTrue($dstZip->open($dstTmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
            $dstZip->addFromString('manifest.json', $newManifestJson);
            $dstZip->addFromString('workspace.json', $newWorkspaceJson);
            $dstZip->close();

            $binary = file_get_contents($dstTmp);
            self::assertIsString($binary);

            return $binary;
        } finally {
            @unlink($srcTmp);
            @unlink($dstTmp);
        }
    }
}
