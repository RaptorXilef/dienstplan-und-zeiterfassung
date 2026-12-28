<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\MailRecipientLookupInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Identity\Application\PasswordReset\PasswordResetService;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\SystemOperations\CronRateLimiterInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\PasswordResetTokenEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\Identity\Infrastructure\Security\ActiveUserChecker;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

final class UserLifecycleAndPlannerModelWorkflowTest extends DatabaseWebTestCase
{
    private const string VALID_CRON_TOKEN = 'cron_retention_secret_token_0123456789abcdef0123456789abcdef';

    private ?string $previousEnvCronToken = null;
    private ?string $previousServerCronToken = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousEnvCronToken = isset($_ENV['APP_CRON_TOKEN']) && is_string($_ENV['APP_CRON_TOKEN']) ? $_ENV['APP_CRON_TOKEN'] : null;
        $this->previousServerCronToken = isset($_SERVER['APP_CRON_TOKEN']) && is_string($_SERVER['APP_CRON_TOKEN']) ? $_SERVER['APP_CRON_TOKEN'] : null;
        $this->setCronTokenEnv('');
    }

    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        $this->setCronTokenEnv($this->previousEnvCronToken ?? '');
        if ($this->previousServerCronToken !== null) {
            $_SERVER['APP_CRON_TOKEN'] = $this->previousServerCronToken;
        }

        parent::tearDown();
    }

    public function testAdminEmailChangePreservesUuidTotpAndPasskeyAndEnforcesRbacHierarchy(): void
    {
        $facility = $this->createFacility('Kita Email Test', FacilityType::Kita, 2026);
        $superAdmin = $this->createUser('super-email@example.test', 'Super Email', 'SuperPassword123!', UserRole::SuperAdmin);
        $admin = $this->createUser('admin-email@example.test', 'Admin Email', 'AdminPassword123!', UserRole::Admin);
        $leitung = $this->createUser('leitung-email@example.test', 'Leitung Email', 'LeitungPassword123!', UserRole::Leitung, $facility->getId());
        $staffUser = $this->createUser('old-staff@example.test', 'Mitarbeiterin Alt', 'StaffPassword123!', UserRole::Mitarbeiter, $facility->getId());
        $otherUser = $this->createUser('taken@example.test', 'Vergebene Adresse', 'OtherPassword123!', UserRole::Mitarbeiter, $facility->getId());

        $originalUuid = $staffUser->getIdString();
        $this->enrollTotpForUser($staffUser);

        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        $passkeyRepo->save(new UserPasskeyEntity(
            id: '019b1000-0000-7000-8000-00000000aa01',
            userId: $staffUser->getId(),
            credentialId: 'Y3JlZC1lbWFpbC10ZXN0',
            publicKeyCredentialSourceJson: '{"publicKeyCredentialId":"Y3JlZC1lbWFpbC10ZXN0"}',
            label: 'Arbeits-Laptop',
            signCount: 1,
            transports: ['internal'],
            createdAt: new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC')),
        ));

        // 1. Admin CAN update staff user's email; duplicate email is rejected
        $this->loginUserWithMfa($admin);
        $editCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $originalUuid));
        self::assertResponseIsSuccessful();
        $editToken = (string) $editCrawler->filter('form[action$="/edit"] input[name="_token"]')->attr('value');

        // Duplicate email check
        $this->client->request('POST', sprintf('/accounts/%s/edit', $originalUuid), [
            '_token' => $editToken,
            'email' => $otherUser->getEmail(),
            'display_name' => 'Mitarbeiterin Alt',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
        ]);
        self::assertResponseRedirects(sprintf('/accounts/%s/edit', $originalUuid));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'wird bereits von einem anderen Benutzerkonto verwendet');

        // Valid normalized email update
        $editCrawler2 = $this->client->request('GET', sprintf('/accounts/%s/edit', $originalUuid));
        $editToken2 = (string) $editCrawler2->filter('form[action$="/edit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/accounts/%s/edit', $originalUuid), [
            '_token' => $editToken2,
            'email' => '  NEW-STAFF@EXAMPLE.TEST  ',
            'display_name' => 'Mitarbeiterin Neu',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $updated = $userRepo->findById($staffUser->getId());
        self::assertNotNull($updated);
        self::assertSame($originalUuid, $updated->getIdString());
        self::assertSame('new-staff@example.test', $updated->getEmail());
        self::assertTrue($updated->isTotpEnabled());
        self::assertNotNull($updated->getTotpSecretEncrypted());
        self::assertGreaterThan(0, $updated->remainingRecoveryCodeCount());
        self::assertSame(1, $passkeyRepo->countByUserId($updated->getId()));

        // Audit log records old -> new email, actor, timestamp
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $emailAuditEntries = $auditRepo->findLatest(10, SecurityAuditAction::UserEmailChangedByAdmin->value);
        self::assertCount(1, $emailAuditEntries);
        self::assertSame('old-staff@example.test', $emailAuditEntries[0]->getMetadata()['old_email'] ?? null);
        self::assertSame('new-staff@example.test', $emailAuditEntries[0]->getMetadata()['new_email'] ?? null);
        self::assertSame($admin->getIdString(), $emailAuditEntries[0]->getActorUserId());

        // 2. Admin CANNOT edit SuperAdmin's email (403)
        $this->client->request('GET', sprintf('/accounts/%s/edit', $superAdmin->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', sprintf('/accounts/%s/edit', $superAdmin->getIdString()), [
            '_token' => 'any-token',
            'email' => 'hijacked@example.test',
            'display_name' => 'Super',
            'role' => UserRole::SuperAdmin->value,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Leitung CANNOT change another user's email even via forged POST (403)
        $this->loginUserWithMfa($leitung);
        $leitungEditCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $originalUuid));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $leitungEditCrawler->filter('input[name="email"]')->count());
        $leitungToken = (string) $leitungEditCrawler->filter('form[action$="/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $originalUuid), [
            '_token' => $leitungToken,
            'email' => 'forged-by-leitung@example.test',
            'display_name' => 'Mitarbeiterin Neu',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 4. Old email cannot log in; new email CAN log in
        $this->client->getCookieJar()->clear();
        $this->submitLoginForm('old-staff@example.test', 'StaffPassword123!');
        self::assertResponseRedirects('/login');

        $this->submitLoginForm('new-staff@example.test', 'StaffPassword123!');
        self::assertResponseRedirects();
        self::assertNotSame('/login', $this->client->getResponse()->headers->get('Location'));
    }

    public function testThreeWayPlannerModelSubnavTimesheetAndKioskAccess(): void
    {
        $facility = $this->createFacility('Kita 3-Wege Planer', FacilityType::Kita, 2026);
        $this->enableTimeTracking($facility->getId());

        $linkedStaffId = StaffId::fromString('019b1000-0000-7000-8000-00000000cc01');
        $otherStaffId = StaffId::fromString('019b1000-0000-7000-8000-00000000cc02');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->buildStaffRecord($linkedStaffId, 'Petra Planerin', 'P-01', 0),
                $this->buildStaffRecord($otherStaffId, 'Kollegin Zwei', 'K-02', 1),
            ],
        ));

        $externalPlaner = $this->createUser(
            email: 'extern-planer@example.test',
            displayName: 'Externer Planer',
            plainPassword: 'PlanerPassword123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            linkedStaffId: null,
        );
        $linkedPlaner = $this->createUser(
            email: 'mitarbeiter-planer@example.test',
            displayName: 'Petra Planerin',
            plainPassword: 'PlanerPassword123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            linkedStaffId: $linkedStaffId,
        );
        $unlinkedLeitung = $this->createUser(
            email: 'leitung-verwaltung@example.test',
            displayName: 'Verwaltungs-Leitung',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: null,
        );

        // Verify accounts UI shows the explicit optional helper hint for linked_staff_id
        $this->loginUserWithMfa($unlinkedLeitung);
        $accountsCrawler = $this->client->request('GET', '/accounts?facility='.$facility->getIdString());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Leer lassen fuer externe Planer oder reine Verwaltungs-Leitung ohne eigene Schichten/Stempeluhr.');

        // Unlinked Leitung: Team-Stempelzeiten sidebar link points directly to /time-tracking/overview (NOT broken personal /time-tracking)
        $leitungSubnavTimeLink = $accountsCrawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->reduce(
            static fn ($node): bool => trim($node->text()) === 'Team-Stempelzeiten',
        );
        self::assertSame(1, $leitungSubnavTimeLink->count());
        self::assertSame(
            sprintf('/facilities/%s/time-tracking/overview', $facility->getIdString()),
            $leitungSubnavTimeLink->attr('href'),
        );

        // A. External Planner (linkedStaffId = null):
        // - CAN access /schedule (200)
        // - Does NOT see Mein Bereich or personal Stempeluhr / Meine Termine / Urlaub, Krank & freie Tage links
        // - Gets 403 on /reports/timesheet
        // - Does NOT appear on Kiosk grid and is not offered Kiosk PIN setup
        $this->loginUserWithMfa($externalPlaner);
        $scheduleCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        self::assertSame(0, $scheduleCrawler->filter('nav.app-sidebar-nav [data-nav-group="self_service"]')->count());
        $externalSubnavLinks = $scheduleCrawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertContains('Dienstplan erstellen / verwalten', $externalSubnavLinks);
        self::assertNotContains('Team-Stempelzeiten', $externalSubnavLinks);
        self::assertNotContains('Ein- & Ausstempeln', $externalSubnavLinks);
        self::assertNotContains('Meine Termine', $externalSubnavLinks);
        self::assertNotContains('Urlaub, Krank & freie Tage', $externalSubnavLinks);

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // B. Linked Planner (linkedStaffId != null):
        // - CAN access /schedule (200), /time-tracking (200), /requests (200), own timesheet (200), NOT other timesheet (403)
        // - CAN punch on /time-tracking AND set up Kiosk PIN + punch on Kiosk!
        $this->loginUserWithMfa($linkedPlaner);
        $linkedScheduleCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        self::assertSame(1, $linkedScheduleCrawler->filter('nav.app-sidebar-nav [data-nav-group="self_service"]')->count());
        $linkedGroupOrder = $linkedScheduleCrawler->filter('nav.app-sidebar-nav [data-nav-group]')->each(
            static fn ($node): string => (string) $node->attr('data-nav-group'),
        );
        self::assertSame(['self_service', 'planning', 'facility_management'], $linkedGroupOrder);
        $linkedSubnavLinks = $linkedScheduleCrawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertContains('Dienstplan erstellen / verwalten', $linkedSubnavLinks);
        self::assertContains('Ein- & Ausstempeln', $linkedSubnavLinks);
        self::assertContains('Meine Termine', $linkedSubnavLinks);
        self::assertContains('Urlaub, Krank & freie Tage', $linkedSubnavLinks);

        // Own time tracking dashboard + live check-in punch
        $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Petra Planerin');

        // Own absence requests hub
        $this->client->request('GET', sprintf('/facilities/%s/requests', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        // Own monthly timesheet allowed, other staff denied
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet', $facility->getIdString()));
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Petra Planerin');

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/5', $facility->getIdString(), $otherStaffId->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Kiosk password login -> PIN setup -> Kiosk card visible -> Kiosk PIN login -> Kiosk punch!
        $this->client->getCookieJar()->clear();
        $kioskCrawler = $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $kioskLoginToken = (string) $kioskCrawler->filter('form[action$="/password-login"] input[name="_token"]')->attr('value');

        // External planner logs in on Kiosk: must NOT get Kiosk PIN setup redirect (goes straight to facility dashboard)
        $this->client->request('POST', sprintf('/kiosk/%s/password-login', $facility->getIdString()), [
            '_token' => $kioskLoginToken,
            'email' => $externalPlaner->getEmail(),
            'password' => 'PlanerPassword123!',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/dashboard', $facility->getIdString()));

        // Linked planner logs in on Kiosk: redirected to Kiosk PIN setup -> sets PIN -> punches on Kiosk!
        $this->client->getCookieJar()->clear();
        $kioskCrawler2 = $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        $kioskLoginToken2 = (string) $kioskCrawler2->filter('form[action$="/password-login"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/kiosk/%s/password-login', $facility->getIdString()), [
            '_token' => $kioskLoginToken2,
            'email' => $linkedPlaner->getEmail(),
            'password' => 'PlanerPassword123!',
        ]);
        self::assertResponseRedirects(sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));

        $pinSetupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $pinSetupForm = $pinSetupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '4829',
            'pin_confirm' => '4829',
        ]);
        $this->client->submit($pinSetupForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));
        $punchAfterSetupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $punchAfterSetupCrawler->filter('main a[href]'));

        // Log out of punch-only mode back to Kiosk card grid (keeping kiosk device cookie)
        $this->client->submit($punchAfterSetupCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects(sprintf('/kiosk/%s', $facility->getIdString()));

        // Kiosk grid shows Petra Planerin (linked), never Externer Planer (unlinked)
        $kioskGridCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Petra Planerin');
        self::assertStringNotContainsString('Externer Planer', (string) $this->client->getResponse()->getContent());

        // Kiosk PIN login -> Kiosk punch screen (200)
        $pinLoginToken = (string) $kioskGridCrawler->filter('form[action$="/pin-login"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/kiosk/%s/pin-login', $facility->getIdString()), [
            '_token' => $pinLoginToken,
            'user_id' => $linkedPlaner->getIdString(),
            'pin' => '4829',
        ]);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Petra Planerin');
    }

    public function testAccountOffboardingImmediateReadLockCronRetentionCliAndLastSuperAdminGuard(): void
    {
        $this->client->disableReboot();

        $tz = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-31 08:30:00', $tz));

        $facility = $this->createFacility('Kita Offboarding', FacilityType::Kita, 2026);
        $this->enableTimeTracking($facility->getId());

        $staffId = StaffId::fromString('019b1000-0000-7000-8000-00000000dd01');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                $this->buildStaffRecord($staffId, 'Erika Austritt', 'E-01', 0),
            ],
        ));

        $superAdmin = $this->createUser('super-life@example.test', 'Superadmin Life', 'SuperLife123!', UserRole::SuperAdmin);
        $leitung = $this->createUser('leitung-life@example.test', 'Leitung Life', 'LeitungLife123!', UserRole::Leitung, $facility->getId());
        $employee = $this->createUser(
            email: 'erika.austritt@example.test',
            displayName: 'Erika Austritt',
            plainPassword: 'EmployeeLife123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $this->enrollTotpForUser($employee);

        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        $passkeyRepo->save(new UserPasskeyEntity(
            id: '019b1000-0000-7000-8000-00000000dd11',
            userId: $employee->getId(),
            credentialId: 'Y3JlZC1vZmZib2FyZGluZw',
            publicKeyCredentialSourceJson: '{"publicKeyCredentialId":"Y3JlZC1vZmZib2FyZGluZw"}',
            label: 'Diensthandy',
            signCount: 2,
            transports: ['internal'],
            createdAt: new \DateTimeImmutable('2026-01-10 08:00:00', new \DateTimeZone('UTC')),
        ));

        /** @var PasswordResetTokenRepositoryInterface $resetTokenRepo */
        $resetTokenRepo = static::getContainer()->get(PasswordResetTokenRepositoryInterface::class);
        $resetTokenRepo->save(new PasswordResetTokenEntity(
            id: '019b1000-0000-7000-8000-00000000dd12',
            userId: $employee->getId(),
            tokenHash: hash('sha256', 'dummy-reset-token-for-retention-cleanup'),
            expiresAt: new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC')),
            createdAt: new \DateTimeImmutable('2026-12-31 09:00:00', new \DateTimeZone('UTC')),
        ));

        // 1. Last-SuperAdmin guard: SuperAdmin cannot set access_end_date on sole active SuperAdmin
        $this->loginUserWithMfa($superAdmin);
        $saEditCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $superAdmin->getIdString()));
        self::assertResponseIsSuccessful();
        $saEditToken = (string) $saEditCrawler->filter('form[action$="/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $superAdmin->getIdString()), [
            '_token' => $saEditToken,
            'lifecycle_submitted' => '1',
            'display_name' => 'Superadmin Life',
            'role' => UserRole::SuperAdmin->value,
            'access_end_date' => '2026-12-31',
        ]);
        self::assertResponseRedirects(sprintf('/accounts/%s/edit', $superAdmin->getIdString()));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'letzte aktive Superadmin');

        // 2. Set accessEndDate = 2026-12-31 and retention_years = 8 -> scheduledDeletionAt = 2034-12-31
        $empEditCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $employee->getIdString()));
        self::assertResponseIsSuccessful();
        $empEditToken = (string) $empEditCrawler->filter('form[action$="/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $employee->getIdString()), [
            '_token' => $empEditToken,
            'lifecycle_submitted' => '1',
            'display_name' => 'Erika Austritt',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
            'linked_staff_id' => $staffId->toString(),
            'access_end_date' => '2026-12-31',
            'retention_years' => '8',
            'deactivation_reason' => 'Befristeter Vertrag endet',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedEmp = $userRepo->findById($employee->getId());
        self::assertNotNull($reloadedEmp);
        self::assertSame('2026-12-31', $reloadedEmp->getAccessEndDateIso());
        self::assertSame('2034-12-31', $reloadedEmp->getScheduledDeletionAtIso());
        self::assertTrue($reloadedEmp->isActive());

        // 3. On 2026-12-31 (last workday): employee CAN enroll Kiosk PIN and log in & punch!
        $this->client->getCookieJar()->clear();
        $kioskCrawler = $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        $kioskPwToken = (string) $kioskCrawler->filter('form[action$="/password-login"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/kiosk/%s/password-login', $facility->getIdString()), [
            '_token' => $kioskPwToken,
            'email' => $employee->getEmail(),
            'password' => 'EmployeeLife123!',
        ]);
        self::assertResponseRedirects(sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));

        // Complete MFA verification in test session so employee can finish pin setup on Kiosk
        $this->loginUserWithMfa($reloadedEmp);
        $pinSetupCrawler = $this->client->request('GET', sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $pinSetupForm = $pinSetupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '7391',
            'pin_confirm' => '7391',
        ]);
        $this->client->submit($pinSetupForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));
        $punchAfterSetup = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $punchAfterSetup->filter('main a[href]'));

        // C1: Punch-only session blocks main-app routes until user leaves kiosk punch mode
        $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseStatusCodeSame(403);

        // Remember device cookie for later Kiosk PIN check on 2027-01-01
        $kioskCookieJar = $this->client->getCookieJar()->all();

        // Log out of punch-only mode and sign in with password on Kiosk (now enrolled -> standard session with kiosk origin)
        $this->client->submit($punchAfterSetup->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        $kioskAgainCrawler = $this->client->followRedirect();
        $kioskPwToken2 = (string) $kioskAgainCrawler->filter('form[action$="/password-login"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/kiosk/%s/password-login', $facility->getIdString()), [
            '_token' => $kioskPwToken2,
            'email' => $employee->getEmail(),
            'password' => 'EmployeeLife123!',
        ]);
        $this->loginUserWithMfa($reloadedEmp);

        // Active dashboard works on 2026-12-31
        $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        // 4. Advance clock to 2027-01-01 00:05:00 -> IMMEDIATE read-only block across EVERY entry point!
        $clock->setNow(new \DateTimeImmutable('2027-01-01 00:05:00', $tz));

        // 4a. Existing authenticated session is immediately invalidated on next request (returning to Kiosk origin)!
        $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseRedirects(sprintf('/kiosk/%s', $facility->getIdString()));

        // Verify pure read check: NO hidden DB writes occurred!
        $this->entityManager->clear();
        $stillNotFinalized = $userRepo->findById($employee->getId());
        self::assertNotNull($stillNotFinalized);
        self::assertTrue($stillNotFinalized->isActive(), 'Read-only access block must NOT perform hidden DB writes.');
        self::assertNull($stillNotFinalized->getDeactivatedAt(), 'deactivatedAt must remain null until cron runs.');

        // 4b. Standard /login is blocked with clear German expiry message
        $this->submitLoginForm($employee->getEmail(), 'EmployeeLife123!');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Austrittsdatum automatisch abgelaufen');

        // 4c. Passkey UserChecker blocks expired user
        /** @var ActiveUserChecker $userChecker */
        $userChecker = static::getContainer()->get(ActiveUserChecker::class);
        try {
            $userChecker->checkPreAuth($stillNotFinalized);
            self::fail('Expected ActiveUserChecker to block expired account for Passkey/Login.');
        } catch (CustomUserMessageAccountStatusException $exception) {
            self::assertStringContainsString('Austrittsdatum', $exception->getMessageKey());
        }

        // 4d. Kiosk card grid hides expired user; Kiosk PIN & password login rejected (without DB mutation!)
        $kioskAfterExpiry = $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Erika Austritt', (string) $this->client->getResponse()->getContent());

        /** @var KioskDeviceEnrollmentRepositoryInterface $enrollmentRepo */
        $enrollmentRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        $enrollmentsBeforePinAttempt = $enrollmentRepo->countByUserId($employee->getId());
        self::assertGreaterThan(0, $enrollmentsBeforePinAttempt);

        $kioskPinCsrf = (string) $kioskAfterExpiry->filter('form[action$="/pin-login"] input[name="_token"]')->count() > 0
            ? (string) $kioskAfterExpiry->filter('form[action$="/pin-login"] input[name="_token"]')->attr('value')
            : '';
        if ($kioskPinCsrf !== '') {
            $this->client->request('POST', sprintf('/kiosk/%s/pin-login', $facility->getIdString()), [
                '_token' => $kioskPinCsrf,
                'user_id' => $employee->getIdString(),
                'pin' => '7391',
            ]);
            self::assertResponseRedirects(sprintf('/kiosk/%s', $facility->getIdString()));
            self::assertSame($enrollmentsBeforePinAttempt, $enrollmentRepo->countByUserId($employee->getId()));
        }

        $kioskPwCsrf = (string) $kioskAfterExpiry->filter('form[action$="/password-login"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/kiosk/%s/password-login', $facility->getIdString()), [
            '_token' => $kioskPwCsrf,
            'email' => $employee->getEmail(),
            'password' => 'EmployeeLife123!',
        ]);
        self::assertResponseRedirects(sprintf('/kiosk/%s', $facility->getIdString()));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Austrittsdatum automatisch abgelaufen');

        // 4e. ForgotPassword silently skips expired user & MailRecipientLookup marks inactive
        /** @var PasswordResetService $passwordResetService */
        $passwordResetService = static::getContainer()->get(PasswordResetService::class);
        $passwordResetService->requestReset($employee->getEmail(), '127.0.0.1', static fn (string $t): string => 'https://example.test/reset/'.$t);
        /** @var MailRecipientLookupInterface $mailLookup */
        $mailLookup = static::getContainer()->get(MailRecipientLookupInterface::class);
        $mailProfile = $mailLookup->findByUserId($employee->getId());
        self::assertNotNull($mailProfile);
        self::assertFalse($mailProfile->isActive);

        // 4f. Historical reports remain readable for Leitung
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Erika Austritt');

        // 5. POST /cron/account-retention security tests
        // 5a. Empty APP_CRON_TOKEN -> 503 Service Unavailable
        $this->setCronTokenEnv('');
        $this->client->request('POST', '/cron/account-retention');
        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);

        // 5b. Configure valid APP_CRON_TOKEN and test missing, query-string-only, wrong, and rate-limited requests
        $this->setCronTokenEnv(self::VALID_CRON_TOKEN);
        $this->client->enableReboot();
        $this->client->request('POST', '/cron/account-retention');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        // Query-string token MUST be rejected!
        $this->client->request('POST', '/cron/account-retention?token='.self::VALID_CRON_TOKEN);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        // 8 more wrong attempts (total 10 failed attempts) -> 11th triggers 429 Too Many Requests
        for ($i = 3; $i <= 10; ++$i) {
            $this->client->request('POST', '/cron/account-retention', [], [], [
                'HTTP_X_CRON_TOKEN' => 'wrong-token-attempt-'.$i,
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        }

        $this->client->request('POST', '/cron/account-retention', [], [], [
            'HTTP_X_CRON_TOKEN' => 'wrong-token-attempt-11',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));

        // Reset rate limiter & restore clock after kernel reboot
        /** @var CronRateLimiterInterface $cronRateLimiter */
        $cronRateLimiter = static::getContainer()->get(CronRateLimiterInterface::class);
        $cronRateLimiter->reset('127.0.0.1');
        $cronRateLimiter->reset('unknown');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-01 02:00:00', $tz));

        // 5c. Valid Authorization: Bearer <token> -> 200 OK finalizing isActive = false
        $this->client->disableReboot();
        $this->client->request('POST', '/cron/account-retention', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.self::VALID_CRON_TOKEN,
        ]);
        self::assertResponseIsSuccessful();
        $cacheControl = strtolower((string) $this->client->getResponse()->headers->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);

        /** @var array<string, mixed> $lockPayload */
        $lockPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ok', $lockPayload['status']);
        self::assertFalse($lockPayload['dryRun']);
        self::assertSame('2027-01-01', $lockPayload['evaluatedDate']);
        self::assertSame(1, $lockPayload['lockedCount']);
        self::assertSame(0, $lockPayload['anonymizedCount']);

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $finalizedEmp = $userRepo->findById($employee->getId());
        self::assertNotNull($finalizedEmp);
        self::assertFalse($finalizedEmp->isActive());
        self::assertNotNull($finalizedEmp->getDeactivatedAt());
        self::assertSame('2034-12-31', $finalizedEmp->getScheduledDeletionAtIso());

        // 6. Reactivate on 2027-01-05 -> user can log in again!
        $clock->setNow(new \DateTimeImmutable('2027-01-05 09:00:00', $tz));
        $this->loginUserWithMfa($superAdmin);
        $accountsCrawler = $this->client->request('GET', '/accounts?facility='.$facility->getIdString());
        self::assertResponseIsSuccessful();
        $toggleAction = sprintf('/accounts/%s/toggle-active', $employee->getIdString());
        $reactivateToken = (string) $accountsCrawler->filter(sprintf('form[action="%s"] input[name="_token"]', $toggleAction))->attr('value');

        $this->client->request('POST', $toggleAction, [
            '_token' => $reactivateToken,
            'active' => '1',
            'clear_access_end_date' => '1',
        ]);
        self::assertResponseRedirects();

        $this->client->getCookieJar()->clear();
        $this->submitLoginForm($employee->getEmail(), 'EmployeeLife123!');
        self::assertResponseRedirects();
        self::assertNotSame('/login', $this->client->getResponse()->headers->get('Location'));

        // 7. Deactivate again with scheduledDeletionAt = 2034-12-31, advance clock to 2034-12-31
        $this->loginUserWithMfa($superAdmin);
        $accountsCrawler2 = $this->client->request('GET', '/accounts?facility='.$facility->getIdString());
        $deactivateToken = (string) $accountsCrawler2->filter(sprintf(
            'button[data-row-dialog-target="deactivate-user-dialog"][data-row-action="%s"]',
            $toggleAction,
        ))->attr('data-row-csrf');
        self::assertNotSame('', $deactivateToken);

        $this->client->request('POST', $toggleAction, [
            '_token' => $deactivateToken,
            'active' => '0',
            'reason' => 'Endgueltiger Austritt',
            'scheduled_deletion_at' => '2034-12-31',
        ]);
        self::assertResponseRedirects();

        $clock->setNow(new \DateTimeImmutable('2034-12-31 03:00:00', $tz));

        // 7a. SuperAdmin /admin/system shows retention card & dry-run preview (fresh session after 7-year clock jump)
        $this->loginUserWithMfa($superAdmin);
        $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Konten-Aufbewahrung & Cron-Status');
        self::assertSelectorTextContains('body', 'Aufbewahrungspruefung jetzt manuell ausfuehren');
        self::assertSelectorTextContains('body', 'DSGVO-Anonymisierung');

        // 7b. Cron endpoint with X-Cron-Token + dry_run=1 -> reports anonymizedCount=1 with ZERO DB changes
        $this->client->request('POST', '/cron/account-retention?dry_run=1', [], [], [
            'HTTP_X_CRON_TOKEN' => self::VALID_CRON_TOKEN,
        ]);
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $dryRunPayload */
        $dryRunPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($dryRunPayload['dryRun']);
        self::assertSame(1, $dryRunPayload['anonymizedCount']);

        $this->entityManager->clear();
        $stillNotAnonymized = $userRepo->findById($employee->getId());
        self::assertNotNull($stillNotAnonymized);
        self::assertNull($stillNotAnonymized->getAnonymizedAt());
        self::assertSame('erika.austritt@example.test', $stillNotAnonymized->getEmail());

        // 7c. CLI command --dry-run runs cleanly (exit 0) without DB mutations
        self::assertNotNull(static::$kernel);
        $application = new Application(static::$kernel);
        $cliCommand = $application->find('app:identity:process-retention');
        $dryRunTester = new CommandTester($cliCommand);
        self::assertSame(Command::SUCCESS, $dryRunTester->execute(['--dry-run' => true]));
        $normalizedDryRunOutput = preg_replace('/\s+/', ' ', $dryRunTester->getDisplay()) ?? $dryRunTester->getDisplay();
        self::assertStringContainsString('Dry-Run abgeschlossen', $normalizedDryRunOutput);

        // 7d. Live POST /cron/account-retention with X-Cron-Token anonymizes user cleanly!
        $this->client->request('POST', '/cron/account-retention', [], [], [
            'HTTP_X_CRON_TOKEN' => self::VALID_CRON_TOKEN,
        ]);
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $livePayload */
        $livePayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ok', $livePayload['status']);
        self::assertFalse($livePayload['dryRun']);
        self::assertSame(0, $livePayload['lockedCount']);
        self::assertSame(1, $livePayload['anonymizedCount']);

        $this->entityManager->clear();
        $anonymized = $userRepo->findById($employee->getId());
        self::assertNotNull($anonymized);
        self::assertTrue($anonymized->isAnonymized());
        self::assertFalse($anonymized->isActive());
        self::assertSame(sprintf('deleted-%s@anonymized.invalid', $employee->getIdString()), $anonymized->getEmail());
        self::assertSame('Geloeschtes Konto', $anonymized->getDisplayName());
        self::assertFalse($anonymized->isTotpEnabled());
        self::assertNull($anonymized->getTotpSecretEncrypted());
        self::assertSame([], $anonymized->getRecoveryCodeHashes());
        self::assertFalse($anonymized->hasKioskPin());
        self::assertNull($anonymized->getScheduledDeletionAt());
        self::assertSame(0, $passkeyRepo->countByUserId($employee->getId()));
        self::assertSame(0, $enrollmentRepo->countByUserId($employee->getId()));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $anonAudit = $auditRepo->findLatest(10, SecurityAuditAction::UserRetentionAnonymized->value);
        self::assertCount(1, $anonAudit);

        // Historical facility reports STILL load cleanly (200 OK) with intact FKs!
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        // 7e. Live CLI command runs idempotently (exit 0, alreadyProcessedCount = 1)
        $liveTester = new CommandTester($cliCommand);
        self::assertSame(Command::SUCCESS, $liveTester->execute([]));
        $normalizedLiveOutput = preg_replace('/\s+/', ' ', $liveTester->getDisplay()) ?? $liveTester->getDisplay();
        self::assertStringContainsString('0 Konto/Konten gesperrt, 0 anonymisiert', $normalizedLiveOutput);

        // Suppress unused cookie jar notice
        self::assertNotEmpty($kioskCookieJar);
    }

    private function enableTimeTracking(FacilityId $facilityId): void
    {
        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facilityId,
            name: 'Kita Test',
            type: FacilityType::Kita->value,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        ));
    }

    private function buildStaffRecord(StaffId $id, string $name, string $pnr, int $sortOrder): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: $pnr,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
        );
    }

    private function setCronTokenEnv(string $value): void
    {
        $_ENV['APP_CRON_TOKEN'] = $value;
        $_SERVER['APP_CRON_TOKEN'] = $value;
    }
}
