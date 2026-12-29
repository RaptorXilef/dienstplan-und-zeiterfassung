<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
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
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\KioskDeviceEnrollmentEntity;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\SharedKernel\Domain\StaffId;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Support\MutableIdleTimeoutClock;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final class Phase29FKioskAndPdfWorkflowTest extends DatabaseWebTestCase
{
    public function testKioskLogoutResilienceSubtleRedButtonAndDynamic10sWarning(): void
    {
        $this->client->disableReboot();

        /** @var MutableIdleTimeoutClock $idleClock */
        $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $idleClock->freeze(1_766_900_000);

        $facility = $this->createFacility('Kita Phase 29F Kiosk', FacilityType::Kita, 2026);
        /** @var UpdateFacilitySettingsHandler $facilitySettingsHandler */
        $facilitySettingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $facilitySettingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        ));

        $staffId = StaffId::fromString('019b2900-0000-7000-8000-000000000001');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Kiosk 29F Kraft',
                    personnelNumber: 'K-29F',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
        ));

        $employee = $this->createUser(
            email: 'kiosk-29f@example.test',
            displayName: 'Kiosk 29F Kraft',
            plainPassword: 'Password29F123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedEmployee = $userRepo->findById($employee->getId()) ?? $employee;
        $managedEmployee->setKioskPinHash(password_hash('2468', PASSWORD_BCRYPT), new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC')));
        $managedEmployee->setIdleTimeoutPreferences(900, 60);
        $userRepo->save($managedEmployee);

        $rawDeviceToken = str_repeat('b2', 32);
        /** @var KioskDeviceEnrollmentRepositoryInterface $enrollmentRepo */
        $enrollmentRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        $enrollmentRepo->save(new KioskDeviceEnrollmentEntity(
            id: '019b2900-0000-7000-8000-000000000002',
            deviceTokenHash: KioskDeviceCookieManager::hashToken($rawDeviceToken),
            facilityId: $facility->getId(),
            userId: $managedEmployee->getId(),
            createdAt: new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC')),
            expiresAt: new \DateTimeImmutable('2027-12-29 10:00:00', new \DateTimeZone('UTC')),
        ));

        $this->client->getCookieJar()->set(new Cookie(KioskDeviceCookieManager::COOKIE_NAME, $rawDeviceToken));

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());
        $logoutUrl = sprintf('/kiosk/%s/logout', $facility->getIdString());
        $kioskStatusUrl = sprintf('/kiosk/%s/session/idle-status', $facility->getIdString());

        // 1. Login via Kiosk PIN and verify K-01 keypad hook, K-02 subtle red logout button, and K-03 10s warning on 60s timeout
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-kiosk-keypad]');

        $this->client->submit($kioskCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $managedEmployee->getIdString(),
            'pin' => '2468',
        ]));
        self::assertResponseRedirects($punchUrl);

        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // K-02: Subtle red logout button present + Kiosk Hard Firewall (0 external <a href> inside <main>)
        self::assertSelectorExists('form[data-idle-logout-form] button.btn-kiosk-logout');
        self::assertCount(0, $punchCrawler->filter('main a[href]'));

        // K-03: Default 60s Kiosk timeout resolves to 10s warning (despite user's personal 60s desktop preference!)
        $dialog = $punchCrawler->filter('#idle-timeout-warning-dialog[data-idle-timeout-root]');
        self::assertSame('60', $dialog->attr('data-idle-timeout-seconds'));
        self::assertSame('10', $dialog->attr('data-idle-warning-seconds'));
        self::assertStringContainsString('10 Sekunden', $dialog->text());

        $this->client->request('GET', $kioskStatusUrl, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        /** @var array<string, mixed> $statusPayload */
        $statusPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(60, $statusPayload['timeoutSeconds'] ?? null);
        self::assertSame(10, $statusPayload['warningSeconds'] ?? null);

        // 2. K-02: Logout with expired/invalid CSRF token after 60s timeout already elapsed -> clean 303 redirect to /kiosk/{id}
        $idleClock->advanceSeconds(65);
        $this->client->request('POST', $logoutUrl, ['_token' => 'expired-or-invalid-csrf-token']);
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects($kioskUrl);

        // 3. K-02: Rapid double-submit POST /kiosk/{id}/logout on already-invalidated session -> still clean 303 redirect
        $this->client->request('POST', $logoutUrl, ['_token' => '']);
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects($kioskUrl);

        // 4. K-02: Logout succeeds cleanly even if user requires password change or was deactivated mid-session
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $managedEmployee->getIdString(),
            'pin' => '2468',
        ]));
        self::assertResponseRedirects($punchUrl);
        $this->client->followRedirect();

        $reloadedUser = $userRepo->findById($managedEmployee->getId());
        self::assertNotNull($reloadedUser);
        $reloadedUser->setMustChangePassword(true);
        $reloadedUser->deactivate();
        $userRepo->save($reloadedUser);

        $this->client->request('POST', $logoutUrl, ['_token' => 'stale-token']);
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects($kioskUrl);

        // 5. K-02: POST /logout with invalid CSRF in a kiosk-origin session redirects cleanly to /kiosk/{id} (no 500!)
        $this->entityManager->clear();
        $reactivatedUser = $userRepo->findById($managedEmployee->getId());
        self::assertNotNull($reactivatedUser);
        $reactivatedUser->setMustChangePassword(false);
        $reactivatedUser->activate();
        $userRepo->save($reactivatedUser);

        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $managedEmployee->getIdString(),
            'pin' => '2468',
        ]));
        self::assertResponseRedirects($punchUrl);
        $this->client->followRedirect();

        $this->client->request('POST', '/logout', ['_csrf_token' => 'invalid-logout-csrf']);
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects($kioskUrl);
    }

    public function testWeeklyScheduleNormalPdfColumnWidthsFit100PercentAndRenderCleanlyFor5And7Days(): void
    {
        // 1. Static CSS 2.1 column-width budget verification for ALL 5-day and 7-day detail levels (S4-04)
        $cssPath = dirname(__DIR__, 2).'/src/Reporting/Infrastructure/Pdf/pdf-document.css';
        $css = file_get_contents($cssPath);
        self::assertIsString($css);

        $extractWidth = static function (string $pattern) use ($css): float {
            $matched = preg_match($pattern, $css, $m);
            self::assertSame(1, $matched, sprintf('Expected CSS rule matching %s in pdf-document.css', $pattern));

            return (float) $m[1];
        };

        $w5Name = $extractWidth('/(?:^|\n)\.col-wk-name\s*\{\s*width:\s*([0-9.]+)%;/m');
        $w5Metric = $extractWidth('/(?:^|\n)\.col-wk-metric\s*\{\s*width:\s*([0-9.]+)%;/m');
        $w5Hours = $extractWidth('/(?:^|\n)\.col-wk-hours\s*\{\s*width:\s*([0-9.]+)%;/m');
        $w5Accounts = $extractWidth('/(?:^|\n)\.col-wk-accounts\s*\{\s*width:\s*([0-9.]+)%;/m');
        $w5Counters = $extractWidth('/(?:^|\n)\.col-wk-counters\s*\{\s*width:\s*([0-9.]+)%;/m');

        $w7Name = $extractWidth('/\.pdf-table-weekly-7d\s+\.col-wk-name\s*\{\s*width:\s*([0-9.]+)%;/');
        $w7Metric = $extractWidth('/\.pdf-table-weekly-7d\s+\.col-wk-metric\s*\{\s*width:\s*([0-9.]+)%;/');
        $w7Hours = $extractWidth('/\.pdf-table-weekly-7d\s+\.col-wk-hours\s*\{\s*width:\s*([0-9.]+)%;/');
        $w7Accounts = $extractWidth('/\.pdf-table-weekly-7d\s+\.col-wk-accounts\s*\{\s*width:\s*([0-9.]+)%;/');
        $w7Counters = $extractWidth('/\.pdf-table-weekly-7d\s+\.col-wk-counters\s*\{\s*width:\s*([0-9.]+)%;/');

        self::assertMatchesRegularExpression('/(?:^|\n)\.col-wk-day\s*\{\s*width:\s*auto;/m', $css);
        self::assertMatchesRegularExpression('/\.pdf-table-weekly-7d\s+\.col-wk-day\s*\{\s*width:\s*auto;/', $css);

        // Max fixed non-day sums at Level 6 (Name + Pause + Ist/Soll + Saldo + Konten + Zaehler) leave 52% for 5 days (10.4%/day) & 57% for 7 days (8.14%/day)
        $fixed5dL6 = $w5Name + $w5Metric + $w5Hours + $w5Metric + $w5Accounts + $w5Counters;
        $fixed7dL6 = $w7Name + $w7Metric + $w7Hours + $w7Metric + $w7Accounts + $w7Counters;

        self::assertSame(48.0, $fixed5dL6);
        self::assertSame(43.0, $fixed7dL6);

        // 2. Functional end-to-end Dompdf rendering for 5-day L6 and 7-day L6
        $facility = $this->createFacility('Kita Weekly PDF 29F', FacilityType::Kita, 2026);
        /** @var CreateAreaHandler $createAreaHandler */
        $createAreaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createAreaHandler->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Blau'));

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Tanja Testkraft',
            shortName: 'Tanja T.',
            personnelNumber: 'WK-29F',
            areaId: $area->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 2.0,
            regenerationDays: 1.0,
            isActive: true,
        ));

        $leitung = $this->createUser(
            email: 'leitung-wk29f@example.test',
            displayName: 'Leitung WK 29F',
            plainPassword: 'PasswordWk29F!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $workspaceRepo->save($snapshot->withWeeks([
            new WeekScheduleRecord(
                weekNumber: 11,
                employeeRows: [
                    new EmployeeWeekRecord($staff->id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                    ]),
                ],
            ),
            new WeekScheduleRecord(
                weekNumber: 12,
                employeeRows: [
                    new EmployeeWeekRecord($staff->id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                        6 => new DayEntryRecord(6, new ShiftBlockRecord(9, 0, 13, 0)),
                    ]),
                ],
            ),
        ]));

        $this->client->loginUser($leitung);

        // Verify 5-day L6 PDF renders 200 OK (%PDF-1.)
        $url5d = sprintf('/facilities/%s/reports/weekly-schedule/2026/11/pdf?mode=normal&detail=6&weekend=0', $facility->getIdString());
        $this->client->request('GET', $url5d);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-1.', (string) $this->client->getResponse()->getContent());

        // Verify 7-day L6 PDF renders 200 OK (%PDF-1.)
        $url7d = sprintf('/facilities/%s/reports/weekly-schedule/2026/12/pdf?mode=normal&detail=6&weekend=1', $facility->getIdString());
        $this->client->request('GET', $url7d);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-1.', (string) $this->client->getResponse()->getContent());

        // Verify Twig template attaches pdf-table-weekly-7d only on 7-day view
        /** @var BuildWeeklySchedulePdfHandler $weeklyHandler */
        $weeklyHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        $view5d = $weeklyHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 11,
            actor: $leitung,
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
            source: BuildWeeklySchedulePdfQuery::SOURCE_DRAFT,
            selectedAreaId: null,
            requestedDetailLevel: 6,
            showWeekend: false,
        ));
        $html5d = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $view5d,
            'generatedAt' => '29.12.2026 12:00',
        ]);
        self::assertStringContainsString('pdf-table-weekly"', $html5d);
        self::assertStringNotContainsString('pdf-table-weekly-7d', $html5d);

        $view7d = $weeklyHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 12,
            actor: $leitung,
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
            source: BuildWeeklySchedulePdfQuery::SOURCE_DRAFT,
            selectedAreaId: null,
            requestedDetailLevel: 6,
            showWeekend: true,
        ));
        $html7d = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $view7d,
            'generatedAt' => '29.12.2026 12:00',
        ]);
        self::assertStringContainsString('pdf-table-weekly pdf-table-weekly-7d', $html7d);
    }
}
