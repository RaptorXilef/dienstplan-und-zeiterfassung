<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Application\Signature\SignTimesheetCommand;
use App\Reporting\Application\Signature\SignTimesheetHandler;
use App\Reporting\Application\Signature\SignTimesheetValidationException;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\RetroactiveEdit\RetroactivelyEditTimeRecordCommand;
use App\TimeTracking\Application\RetroactiveEdit\RetroactivelyEditTimeRecordHandler;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Twig\Environment;

final class TimesheetSignatureWorkflowTest extends DatabaseWebTestCase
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

    public function testEndToEndSigningTamperDetectionResigningVisibilityMatrixAndEncryptionRotation(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        // Set "today" to 2026-12-10 -> October & November 2026 are completed, December 2026 is active, January 2027 is future
        $clock->setNow(new \DateTimeImmutable('2026-12-10 09:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger EES Nord');
        $foreignCarrier = $this->createCarrier('Traeger Fremd Sued');

        $facility = $this->createFacility(
            name: 'Kita EES Sonnenschein',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        $otherFacility = $this->createFacility(
            name: 'Kita EES Nebenstandort',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );

        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $krippe = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staffId = StaffId::fromString('019c2300-0000-7000-8000-000000000001');
        $otherStaffId = StaffId::fromString('019c2300-0000-7000-8000-000000000002');

        $week42 = IsoWeek::fromDate(new \DateTimeImmutable('2026-10-12'));
        $week46 = IsoWeek::fromDate(new \DateTimeImmutable('2026-11-10'));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($krippe->getId(), $facility->getId(), $krippe->getName(), 0),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Erika EesMuster',
                    personnelNumber: 'PN-2301',
                    areaId: $krippe->getId(),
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
                    id: $otherStaffId,
                    displayName: 'Bernd Kollege',
                    personnelNumber: 'PN-2302',
                    areaId: $krippe->getId(),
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
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $week42->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(dayOfWeek: 1, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-10-01 08:00:00', new \DateTimeZone('UTC')), 'test-publisher'),
                (new WeekScheduleRecord(
                    weekNumber: $week46->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                2 => new DayEntryRecord(dayOfWeek: 2, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC')), 'test-publisher'),
            ],
        ));

        // Seed a tracked time record on 2026-11-10 so we can retroactively edit +5 min later
        $calculator = new TrackedWorkTimeCalculator();
        $seg = new TimeInterval(
            new \DateTimeImmutable('2026-11-10 08:00:00', $berlin),
            new \DateTimeImmutable('2026-11-10 16:30:00', $berlin),
            WorkLocation::OnSite,
        );
        $calcResult = $calculator->calculate([$seg], [], false, BreakCalculationMode::MinuteExact);
        $timeRecord = new TimeRecordEntity(
            id: '019c2300-0000-7000-8000-000000000050',
            facilityId: $facility->getId(),
            staffId: $staffId,
            workDate: new \DateTimeImmutable('2026-11-10', $berlin),
            now: new \DateTimeImmutable('2026-11-10 16:30:00', $berlin),
        );
        $timeRecord->applyPunchTransition(
            new PunchState(PunchSessionStatus::CheckedOut, [$seg], []),
            $calcResult,
            new \DateTimeImmutable('2026-11-10 16:30:00', $berlin),
        );
        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $timeRecordRepo->save($timeRecord);

        // Create all actor roles
        $employee = $this->createUser('ees-emp@example.test', 'Erika EesMuster', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $staffId);
        $otherEmployee = $this->createUser('ees-other@example.test', 'Bernd Kollege', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $otherStaffId);
        $planer = $this->createUser('ees-planer@example.test', 'Petra Planer', 'Password123!', UserRole::Planer, facilityId: $facility->getId(), linkedStaffId: $otherStaffId);
        $leitung = $this->createUser('ees-leitung@example.test', 'Lukas Leitung', 'Password123!', UserRole::Leitung, facilityId: $facility->getId(), linkedStaffId: $otherStaffId);
        $assignedRegional = $this->createUser('ees-reg-yes@example.test', 'Regina Regional', 'Password123!', UserRole::RegionalLead, carrierId: $carrier->getId(), regionalFacilityIds: [$facility->getId()]);
        $unassignedRegional = $this->createUser('ees-reg-no@example.test', 'Ralf Fremdregion', 'Password123!', UserRole::RegionalLead, carrierId: $carrier->getId(), regionalFacilityIds: [$otherFacility->getId()]);
        $ownCarrierUser = $this->createUser('ees-carrier@example.test', 'Carsten Traeger', 'Password123!', UserRole::Carrier, carrierId: $carrier->getId(), delegatedPermissions: [Permission::FacilityManageSettings]);
        $foreignCarrierUser = $this->createUser('ees-foreign-carrier@example.test', 'Frieda Fremdtraeger', 'Password123!', UserRole::Carrier, carrierId: $foreignCarrier->getId());
        $admin = $this->createUser('ees-admin@example.test', 'Ada Admin', 'Password123!', UserRole::Admin);
        $this->enrollTotpForUser($admin);
        $superAdmin = $this->createUser('ees-superadmin@example.test', 'Sven Superadmin', 'Password123!', UserRole::SuperAdmin);
        $this->enrollTotpForUser($superAdmin);

        // Attach a Phase 21A carrier brand logo so PDF checks verify brand header + EES block together
        $this->loginUserWithMfa($ownCarrierUser);
        $brandingUrl = sprintf('/carriers/%s/branding', $carrier->getIdString());
        $logoUrl = sprintf('/carriers/%s/logo', $carrier->getIdString());
        $brandingCrawler = $this->client->request('GET', $brandingUrl);
        self::assertResponseIsSuccessful();
        $logoToken = (string) $brandingCrawler->filter(sprintf('form[action="%s"] input[name="_token"]', $logoUrl))->attr('value');
        $tempLogoPath = tempnam(sys_get_temp_dir(), 'dpz_ees_logo_');
        self::assertIsString($tempLogoPath);
        $pngLogoPath = $tempLogoPath.'.png';
        @unlink($tempLogoPath);
        file_put_contents($pngLogoPath, $this->createRawPngBytes());
        try {
            $this->client->request('POST', $logoUrl, ['_token' => $logoToken], ['logo' => new UploadedFile($pngLogoPath, 'carrier-logo.png', 'image/png', null, true)]);
            self::assertResponseRedirects($brandingUrl);
        } finally {
            @unlink($pngLogoPath);
        }

        $novTimesheetUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/11', $facility->getIdString(), $staffId->toString());
        $novTimesheetPdfUrl = $novTimesheetUrl.'/pdf';
        $novBulkUrl = sprintf('/facilities/%s/reports/timesheet/bulk/2026/11', $facility->getIdString());
        $novBulkPdfUrl = $novBulkUrl.'/pdf';
        $novSignUrl = $novTimesheetUrl.'/sign';
        $novImageUrl = $novTimesheetUrl.'/signature-image';
        $octTimesheetUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/10', $facility->getIdString(), $staffId->toString());
        $octSignUrl = $octTimesheetUrl.'/sign';
        $eesSettingsUrl = sprintf('/carriers/%s/ees-settings', $carrier->getIdString());

        // 1. Authorization checks on signing: Leitung, Admin, another employee -> 403
        foreach ([$leitung, $admin, $otherEmployee, $ownCarrierUser] as $nonOwner) {
            $this->loginUserWithMfa($nonOwner);
            $this->client->request('POST', $novSignUrl, [
                'confirm_accuracy' => '1',
                'signature_mode' => 'typed_name',
                'signature_typed_name' => 'Fremdversuch',
            ]);
            self::assertResponseStatusCodeSame(403, sprintf('Expected 403 when %s tries to sign employee timesheet.', $nonOwner->getEmail()));
        }

        // 2. Employee cannot sign active/future month (December 2026 on 2026-12-10)
        $this->loginUserWithMfa($employee);
        $decCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staffId->toString()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $decCrawler->filter('[data-signature-pad-form]'));

        /** @var SignTimesheetHandler $signHandler */
        $signHandler = static::getContainer()->get(SignTimesheetHandler::class);
        try {
            $signHandler->handle(new SignTimesheetCommand(
                facilityId: $facility->getId(),
                staffId: $staffId,
                year: 2026,
                month: 12,
                actor: $employee,
                confirmAccuracy: true,
                signatureMode: TimesheetSignatureMode::TypedName,
                typedName: 'Erika EesMuster',
            ));
            self::fail('Expected active/future month signing to be rejected.');
        } catch (SignTimesheetValidationException $exception) {
            self::assertStringContainsString('abgeschlossene Monate', $exception->getMessage());
        }
        /** @var TimesheetSignatureRepositoryInterface $sigRepo */
        $sigRepo = static::getContainer()->get(TimesheetSignatureRepositoryInterface::class);
        self::assertNull($sigRepo->findActiveForMonth($facility->getId(), $staffId, 2026, 12));

        // 3. Employee signs October 2026 in typed_name mode
        $octCrawler = $this->client->request('GET', $octTimesheetUrl);
        self::assertResponseIsSuccessful();
        $octToken = (string) $octCrawler->filter('[data-signature-pad-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $octSignUrl, [
            '_token' => $octToken,
            'confirm_accuracy' => '1',
            'signature_mode' => TimesheetSignatureMode::TypedName->value,
            'signature_typed_name' => 'Erika EesMuster',
        ]);
        self::assertResponseRedirects($octTimesheetUrl);
        $octSig = $sigRepo->findActiveForMonth($facility->getId(), $staffId, 2026, 10);
        self::assertNotNull($octSig);
        self::assertSame(TimesheetSignatureMode::TypedName, $octSig->getSignatureMode());
        self::assertSame('Erika EesMuster', $octSig->getSignatureTypedName());
        self::assertSame(1, $octSig->getRevision());

        // 4. Employee signs November 2026 in drawn_canvas mode
        $novCrawler = $this->client->request('GET', $novTimesheetUrl);
        self::assertResponseIsSuccessful();
        $novToken = (string) $novCrawler->filter('[data-signature-pad-form] input[name="_token"]')->attr('value');
        $validPngDataUri = $this->createDrawnPngDataUri();

        $this->client->request('POST', $novSignUrl, [
            '_token' => $novToken,
            'confirm_accuracy' => '1',
            'signature_mode' => TimesheetSignatureMode::DrawnCanvas->value,
            'signature_typed_name' => 'Erika EesMuster',
            'signature_image_data' => $validPngDataUri,
        ]);
        self::assertResponseRedirects($novTimesheetUrl);

        $novSigRev1 = $sigRepo->findActiveForMonth($facility->getId(), $staffId, 2026, 11);
        self::assertNotNull($novSigRev1);
        self::assertSame(1, $novSigRev1->getRevision());
        self::assertSame(TimesheetSignatureMode::DrawnCanvas, $novSigRev1->getSignatureMode());
        self::assertTrue($novSigRev1->hasSignatureImage());
        $rev1ShortHash = $novSigRev1->getShortHash();

        // Verify raw SQL encryption of snapshot_payload_encrypted
        $rawEncryptedPayload = $this->entityManager->getConnection()->fetchOne(
            'SELECT snapshot_payload_encrypted FROM timesheet_signatures WHERE id = ?',
            [$novSigRev1->getId()],
        );
        self::assertIsString($rawEncryptedPayload);
        self::assertStringStartsWith('v2:', $rawEncryptedPayload);
        self::assertStringNotContainsString('Erika', $rawEncryptedPayload);

        // Verify audit event timesheet.signed was logged
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $signedEvents = $auditRepo->findLatest(10, SecurityAuditAction::TimesheetSigned->value);
        self::assertGreaterThanOrEqual(2, count($signedEvents));

        // 5. Kiosk PIN session hard-firewall: 403 on both /sign and /signature-image
        $this->loginUserWithMfa($employee);
        /** @var SessionFactoryInterface $sessionFactory */
        $sessionFactory = static::getContainer()->get('session.factory');
        $kioskSession = $sessionFactory->createSession();
        $sessionCookie = $this->client->getCookieJar()->get($kioskSession->getName());
        if ($sessionCookie !== null) {
            $kioskSession->setId($sessionCookie->getValue());
        }
        $kioskSession->start();
        $kioskSession->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facility->getIdString());
        $kioskSession->save();

        $this->client->request('GET', $novImageUrl);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $novSignUrl, [
            '_token' => $novToken,
            'confirm_accuracy' => '1',
            'signature_mode' => 'typed_name',
            'signature_typed_name' => 'Erika EesMuster',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Clear kiosk session flag for normal session tests
        $kioskSession->remove(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        $kioskSession->save();

        // 6. Strict Per-Organization Visibility Matrix (23B + 23C Web/Bulk/PDF) - DEFAULT (carrier=true, regional=false, leitung=false)
        /** @var BuildEmployeeTimesheetHandler $timesheetHandler */
        $timesheetHandler = static::getContainer()->get(BuildEmployeeTimesheetHandler::class);
        /** @var BuildBulkMonthlyTimesheetHandler $bulkHandler */
        $bulkHandler = static::getContainer()->get(BuildBulkMonthlyTimesheetHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        // Employee sees own signature + image 200 + valid single PDF with EES block, PNG data URI & Phase 21A logo
        $this->loginUserWithMfa($employee);
        $empHtml = $this->client->request('GET', $novTimesheetUrl)->html();
        self::assertStringContainsString($rev1ShortHash, $empHtml);
        self::assertStringContainsString('Unterschrieben', $empHtml);
        self::assertStringContainsString('UTC', $empHtml);
        $this->client->request('GET', $novImageUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->request('GET', $novTimesheetPdfUrl);
        $this->assertValidPdfResponse($this->client->getResponse());
        $empPdfHtml = $twig->render('reporting/pdf/timesheet.html.twig', [
            'timesheet' => $timesheetHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staffId, 2026, 11, $employee, includeSignatureImageDataUri: true)),
            'generatedAt' => '10.12.2026 09:00',
        ]);
        self::assertStringContainsString('Digital unterzeichnet (EES)', $empPdfHtml);
        self::assertStringContainsString('Erika EesMuster', $empPdfHtml);
        self::assertStringContainsString('Europe/Berlin', $empPdfHtml);
        self::assertStringContainsString('UTC', $empPdfHtml);
        self::assertStringContainsString($rev1ShortHash, $empPdfHtml);
        self::assertStringContainsString('(v2)', $empPdfHtml);
        self::assertStringContainsString('<img class="pdf-ees-image" src="data:image/png;base64,', $empPdfHtml);
        self::assertStringContainsString('data-pdf-logo-slot="left" data-pdf-logo-kind="carrier"', $empPdfHtml);
        self::assertStringNotContainsString('Datum, Unterschrift Mitarbeiter/in', $empPdfHtml);

        // Own carrier sees signature + image 200 + Single PDF + Bulk Web (with counts!) + Bulk PDF (signed + unsigned)
        $this->loginUserWithMfa($ownCarrierUser);
        $carrierHtml = $this->client->request('GET', $novTimesheetUrl)->html();
        self::assertStringContainsString($rev1ShortHash, $carrierHtml);
        $this->client->request('GET', $novImageUrl);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $novTimesheetPdfUrl);
        $this->assertValidPdfResponse($this->client->getResponse());

        $carrierBulkHtml = $this->client->request('GET', $novBulkUrl)->html();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('bulk-ees-summary', $carrierBulkHtml);
        self::assertStringContainsString('Unterschrieben: 1', $carrierBulkHtml);
        self::assertStringContainsString('Offen: 1', $carrierBulkHtml);
        self::assertStringContainsString($rev1ShortHash, $carrierBulkHtml);

        $this->client->request('GET', $novBulkPdfUrl);
        $this->assertValidPdfResponse($this->client->getResponse());
        $carrierBulkPdfHtml = $twig->render('reporting/pdf/timesheet_bulk.html.twig', [
            'bulk' => $bulkHandler->handle(new BuildBulkMonthlyTimesheetQuery($facility->getId(), 2026, 11, $ownCarrierUser, includeSignatureImageDataUri: true)),
            'generatedAt' => '10.12.2026 09:00',
        ]);
        self::assertStringContainsString('Digital unterzeichnet (EES)', $carrierBulkPdfHtml);
        self::assertStringContainsString('<img class="pdf-ees-image" src="data:image/png;base64,', $carrierBulkPdfHtml);
        self::assertStringContainsString($rev1ShortHash, $carrierBulkPdfHtml);
        // Unsigned colleague Bernd still gets classic manual signature line
        self::assertStringContainsString('Datum, Unterschrift Mitarbeiter/in', $carrierBulkPdfHtml);

        // Assigned RegionalLead & Leitung (hidden by default org policy):
        // Fail-closed on Single Web, Bulk Web, Single PDF, Bulk PDF, AND 403 on signature image!
        foreach ([$assignedRegional, $leitung] as $hiddenByPolicyUser) {
            $this->loginUserWithMfa($hiddenByPolicyUser);
            $html = $this->client->request('GET', $novTimesheetUrl)->html();
            self::assertStringNotContainsString($rev1ShortHash, $html);
            self::assertStringNotContainsString($novImageUrl, $html);
            self::assertStringNotContainsString('timesheet-ees-panel', $html);
            self::assertStringNotContainsString('ausgeblendet', $html);
            $this->client->request('GET', $novImageUrl);
            self::assertResponseStatusCodeSame(403);

            // Single PDF works (200) but contains ONLY classic manual signature lines with ZERO EES leakage
            $this->client->request('GET', $novTimesheetPdfUrl);
            $this->assertValidPdfResponse($this->client->getResponse());
            $hiddenSinglePdfHtml = $twig->render('reporting/pdf/timesheet.html.twig', [
                'timesheet' => $timesheetHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staffId, 2026, 11, $hiddenByPolicyUser, includeSignatureImageDataUri: true)),
                'generatedAt' => '10.12.2026 09:00',
            ]);
            self::assertStringContainsString('Datum, Unterschrift Mitarbeiter/in', $hiddenSinglePdfHtml);
            self::assertStringNotContainsString('Digital unterzeichnet (EES)', $hiddenSinglePdfHtml);
            self::assertStringNotContainsString($rev1ShortHash, $hiddenSinglePdfHtml);
            self::assertStringNotContainsString('pdf-ees-image', $hiddenSinglePdfHtml);
            self::assertStringNotContainsString('pdf-ees-box', $hiddenSinglePdfHtml);

            // Bulk Web & Bulk PDF also leak ZERO counts, ZERO badges, ZERO hashes
            $hiddenBulkWebHtml = $this->client->request('GET', $novBulkUrl)->html();
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('bulk-ees-summary', $hiddenBulkWebHtml);
            self::assertStringNotContainsString($rev1ShortHash, $hiddenBulkWebHtml);
            self::assertStringNotContainsString('timesheet-ees-panel', $hiddenBulkWebHtml);

            $this->client->request('GET', $novBulkPdfUrl);
            $this->assertValidPdfResponse($this->client->getResponse());
            $hiddenBulkPdfHtml = $twig->render('reporting/pdf/timesheet_bulk.html.twig', [
                'bulk' => $bulkHandler->handle(new BuildBulkMonthlyTimesheetQuery($facility->getId(), 2026, 11, $hiddenByPolicyUser, includeSignatureImageDataUri: true)),
                'generatedAt' => '10.12.2026 09:00',
            ]);
            self::assertStringNotContainsString('Digital unterzeichnet (EES)', $hiddenBulkPdfHtml);
            self::assertStringNotContainsString($rev1ShortHash, $hiddenBulkPdfHtml);
            self::assertStringNotContainsString('pdf-ees-image', $hiddenBulkPdfHtml);
        }
        foreach ([$planer, $foreignCarrierUser, $unassignedRegional, $otherEmployee] as $forbiddenUser) {
            $this->loginUserWithMfa($forbiddenUser);
            $this->client->request('GET', $novImageUrl);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', $novTimesheetPdfUrl);
            self::assertResponseStatusCodeSame(403);
        }

        // 7. Org visibility UI RBAC: RegionalLead, Leitung, Foreign Carrier get 403 on /carriers/{id}/ees-settings
        foreach ([$assignedRegional, $leitung, $foreignCarrierUser] as $forbiddenSettingsUser) {
            $this->loginUserWithMfa($forbiddenSettingsUser);
            $this->client->request('GET', $eesSettingsUrl);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', $eesSettingsUrl, ['ees_visible_to_facility_lead' => '1']);
            self::assertResponseStatusCodeSame(403);
        }

        // Own Carrier enables regional=true and leitung=true
        $this->loginUserWithMfa($ownCarrierUser);
        $settingsCrawler = $this->client->request('GET', $eesSettingsUrl);
        self::assertResponseIsSuccessful();
        $settingsToken = (string) $settingsCrawler->filter('form input[name="_token"]')->attr('value');
        $this->client->request('POST', $eesSettingsUrl, [
            '_token' => $settingsToken,
            'ees_visible_to_carrier' => '1',
            'ees_visible_to_regional_lead' => '1',
            'ees_visible_to_facility_lead' => '1',
        ]);
        self::assertResponseRedirects($eesSettingsUrl);

        // Assigned RegionalLead & Leitung now see details + get 200 on image + see EES verification block in PDFs!
        foreach ([$assignedRegional, $leitung] as $newlyAllowedUser) {
            $this->loginUserWithMfa($newlyAllowedUser);
            $html = $this->client->request('GET', $novTimesheetUrl)->html();
            self::assertStringContainsString($rev1ShortHash, $html);
            $this->client->request('GET', $novImageUrl);
            self::assertResponseIsSuccessful();

            $allowedPdfHtml = $twig->render('reporting/pdf/timesheet.html.twig', [
                'timesheet' => $timesheetHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staffId, 2026, 11, $newlyAllowedUser, includeSignatureImageDataUri: true)),
                'generatedAt' => '10.12.2026 09:00',
            ]);
            self::assertStringContainsString('Digital unterzeichnet (EES)', $allowedPdfHtml);
            self::assertStringContainsString($rev1ShortHash, $allowedPdfHtml);
            self::assertStringContainsString('<img class="pdf-ees-image" src="data:image/png;base64,', $allowedPdfHtml);
        }
        // Unassigned RegionalLead, Foreign Carrier, and Planer STILL get 403!
        foreach ([$unassignedRegional, $foreignCarrierUser, $planer] as $stillForbiddenUser) {
            $this->loginUserWithMfa($stillForbiddenUser);
            $this->client->request('GET', $novImageUrl);
            self::assertResponseStatusCodeSame(403);
        }

        // Own Carrier disables carrier=false -> even own Carrier gets 403 on image, while employee STILL gets 200!
        $this->loginUserWithMfa($ownCarrierUser);
        $settingsCrawler2 = $this->client->request('GET', $eesSettingsUrl);
        $settingsToken2 = (string) $settingsCrawler2->filter('form input[name="_token"]')->attr('value');
        $this->client->request('POST', $eesSettingsUrl, [
            '_token' => $settingsToken2,
            'ees_visible_to_regional_lead' => '0',
            'ees_visible_to_facility_lead' => '0',
        ]);
        self::assertResponseRedirects($eesSettingsUrl);

        $carrierHiddenHtml = $this->client->request('GET', $novTimesheetUrl)->html();
        self::assertStringNotContainsString($rev1ShortHash, $carrierHiddenHtml);
        $this->client->request('GET', $novImageUrl);
        self::assertResponseStatusCodeSame(403);

        $this->loginUserWithMfa($employee);
        $empStillHtml = $this->client->request('GET', $novTimesheetUrl)->html();
        self::assertStringContainsString($rev1ShortHash, $empStillHtml);
        $this->client->request('GET', $novImageUrl);
        self::assertResponseIsSuccessful();

        // 8. Retroactive time edit (+5 min on 2026-11-10) -> automatic tamper detection & audit event!
        /** @var RetroactivelyEditTimeRecordHandler $retroHandler */
        $retroHandler = static::getContainer()->get(RetroactivelyEditTimeRecordHandler::class);
        $retroHandler->handle(new RetroactivelyEditTimeRecordCommand(
            facilityId: $facility->getId(),
            staffId: $staffId,
            workDateIso: '2026-11-10',
            block1Start: '08:00',
            block1End: '16:35',
            block2Start: null,
            block2End: null,
            stampedBreakMinutes: 0,
            reason: 'Nachtraegliche Korrektur um 5 Minuten',
            actor: $leitung,
        ));

        $modifiedEvents = $auditRepo->findLatest(10, SecurityAuditAction::TimesheetModifiedAfterSignature->value);
        self::assertCount(1, $modifiedEvents);
        self::assertSame('time_tracking.retroactive_edit', $modifiedEvents[0]->getMetadata()['source'] ?? null);

        // Page now displays "Nach Unterschrift geaendert" and offers re-sign form!
        $this->loginUserWithMfa($employee);
        $changedCrawler = $this->client->request('GET', $novTimesheetUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Nach Unterschrift geaendert', $changedCrawler->html());
        self::assertCount(1, $changedCrawler->filter('[data-signature-pad-form]'));

        // Single PDF & Bulk PDF after post-signature modification:
        // Authorized viewers see warning box (NEVER valid EES!); unauthorized viewers see zero EES leakage!
        $this->client->request('GET', $novTimesheetPdfUrl);
        $this->assertValidPdfResponse($this->client->getResponse());
        $changedSinglePdfHtml = $twig->render('reporting/pdf/timesheet.html.twig', [
            'timesheet' => $timesheetHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staffId, 2026, 11, $employee, includeSignatureImageDataUri: true)),
            'generatedAt' => '10.12.2026 09:30',
        ]);
        self::assertStringContainsString('Nach Unterschrift geaendert - erneute Pruefung erforderlich', $changedSinglePdfHtml);
        self::assertStringContainsString('entwertet', $changedSinglePdfHtml);
        self::assertStringContainsString($rev1ShortHash, $changedSinglePdfHtml);
        self::assertStringNotContainsString('Digital unterzeichnet (EES)', $changedSinglePdfHtml);

        $this->loginUserWithMfa($admin);
        $this->client->request('GET', $novBulkPdfUrl);
        $this->assertValidPdfResponse($this->client->getResponse());
        $changedBulkPdfHtml = $twig->render('reporting/pdf/timesheet_bulk.html.twig', [
            'bulk' => $bulkHandler->handle(new BuildBulkMonthlyTimesheetQuery($facility->getId(), 2026, 11, $admin, includeSignatureImageDataUri: true)),
            'generatedAt' => '10.12.2026 09:30',
        ]);
        self::assertStringContainsString('Nach Unterschrift geaendert - erneute Pruefung erforderlich', $changedBulkPdfHtml);
        self::assertStringNotContainsString('Digital unterzeichnet (EES)', $changedBulkPdfHtml);

        // Leitung still has eesVisibleToFacilityLead=false -> ZERO changed warning or hash in Single or Bulk PDF!
        $hiddenChangedPdfHtml = $twig->render('reporting/pdf/timesheet.html.twig', [
            'timesheet' => $timesheetHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staffId, 2026, 11, $leitung, includeSignatureImageDataUri: true)),
            'generatedAt' => '10.12.2026 09:30',
        ]);
        self::assertStringNotContainsString('Nach Unterschrift geaendert', $hiddenChangedPdfHtml);
        self::assertStringNotContainsString($rev1ShortHash, $hiddenChangedPdfHtml);
        self::assertStringContainsString('Datum, Unterschrift Mitarbeiter/in', $hiddenChangedPdfHtml);

        // Re-login as employee for re-signing
        $this->loginUserWithMfa($employee);

        // 9. Append-only re-signing: rev 1 gets superseded_at, rev 2 created with updated hash!
        $resignToken = (string) $changedCrawler->filter('[data-signature-pad-form] input[name="_token"]')->attr('value');
        $clock->setNow(new \DateTimeImmutable('2026-12-10 10:30:00', $berlin));
        $this->client->request('POST', $novSignUrl, [
            '_token' => $resignToken,
            'confirm_accuracy' => '1',
            'signature_mode' => TimesheetSignatureMode::TypedName->value,
            'signature_typed_name' => 'Erika EesMuster',
        ]);
        self::assertResponseRedirects($novTimesheetUrl);

        $this->entityManager->clear();
        $allNovRevs = $sigRepo->findAllForMonth($facility->getId(), $staffId, 2026, 11);
        self::assertCount(2, $allNovRevs);
        self::assertSame(2, $allNovRevs[0]->getRevision());
        self::assertFalse($allNovRevs[0]->isSuperseded());
        self::assertSame(1, $allNovRevs[1]->getRevision());
        self::assertTrue($allNovRevs[1]->isSuperseded());
        self::assertNotSame($allNovRevs[0]->getSnapshotHashSha256(), $allNovRevs[1]->getSnapshotHashSha256());

        $resignEvents = $auditRepo->findLatest(10, SecurityAuditAction::TimesheetResignedAfterChange->value);
        self::assertCount(1, $resignEvents);

        // 9b. Audit-Log UI (/admin/audit-log?category=ees) displays readable German labels & concise metadata
        $this->loginUserWithMfa($superAdmin);
        $auditCrawler = $this->client->request('GET', '/admin/audit-log?category=ees');
        self::assertResponseIsSuccessful();
        $auditHtml = $auditCrawler->html();
        self::assertStringContainsString('Monats-Zeiterfassung elektronisch unterschrieben (EES)', $auditHtml);
        self::assertStringContainsString('Monats-Zeiterfassung nach Aenderung erneut unterschrieben (EES)', $auditHtml);
        self::assertStringContainsString('Bereits unterschriebene Monats-Zeiterfassung nachtraeglich geaendert', $auditHtml);
        self::assertStringContainsString('Sichtbarkeitsrichtlinie fuer digitale Unterschriften (EES) aktualisiert', $auditHtml);
        self::assertStringContainsString('Monat: 11/2026', $auditHtml);
        self::assertStringContainsString('Verfahren: Gezeichnete Unterschrift', $auditHtml);
        self::assertStringContainsString('Quelle: Nachtraegliche Zeitkorrektur', $auditHtml);
        self::assertStringContainsString('Traeger: ja, Regionalleitung: ja, Einrichtungsleitung: ja', $auditHtml);
        self::assertStringNotContainsString('data:image/png;base64,', $auditHtml);

        // 10. Verify ReportingFieldEncryptionRotationParticipant rotates timesheet_signatures.snapshot_payload_encrypted
        $oldKey = 'old-ees-rotation-key-2025';
        $oldCipher = new OpenSslSecretCipher('old-secret', $oldKey);
        $oldEncrypted = $oldCipher->encrypt($allNovRevs[0]->getSnapshotPayloadJson());
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE timesheet_signatures SET snapshot_payload_encrypted = ? WHERE id = ?',
            [$oldEncrypted, $allNovRevs[0]->getId()],
        );

        self::assertNotNull(static::$kernel);
        $application = new Application(static::$kernel);
        $rotateTester = new CommandTester($application->find('app:security:rotate-encryption-key'));
        self::assertSame(Command::SUCCESS, $rotateTester->execute(['--old-key' => $oldKey]));

        $reEncrypted = $this->entityManager->getConnection()->fetchOne(
            'SELECT snapshot_payload_encrypted FROM timesheet_signatures WHERE id = ?',
            [$allNovRevs[0]->getId()],
        );
        self::assertIsString($reEncrypted);
        self::assertNotSame($oldEncrypted, $reEncrypted);
        self::assertStringStartsWith('v2:', $reEncrypted);
    }

    private function createDrawnPngDataUri(): string
    {
        return 'data:image/png;base64,'.base64_encode($this->createRawPngBytes());
    }

    private function createRawPngBytes(): string
    {
        $image = imagecreatetruecolor(300, 100);
        self::assertInstanceOf(\GdImage::class, $image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        self::assertIsInt($transparent);
        imagefilledrectangle($image, 0, 0, 300, 100, $transparent);

        imagealphablending($image, true);
        $ink = imagecolorallocatealpha($image, 15, 23, 42, 0);
        self::assertIsInt($ink);
        imagesetthickness($image, 3);
        imageline($image, 20, 50, 260, 50, $ink);

        ob_start();
        imagepng($image, null, 6);
        $bytes = ob_get_clean();
        self::assertIsString($bytes);

        return $bytes;
    }

    private function assertValidPdfResponse(Response $response): void
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        $content = (string) $response->getContent();
        self::assertStringStartsWith('%PDF-1.', $content);
        self::assertGreaterThan(1000, strlen($content));
        self::assertStringContainsString('%%EOF', $content);
    }
}
