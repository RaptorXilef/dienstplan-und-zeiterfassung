<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Identity\Application\PasswordReset\PasswordResetService;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\PasswordResetTokenEntity;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Notifications\Application\Mail\MailConfigurationService;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\FacilityId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\CapturingMailSender;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class StaffAccountOnboardingWorkflowTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();
    }

    protected function tearDown(): void
    {
        CapturingMailSender::resetAndDisable();
        parent::tearDown();
    }

    public function testLeitungCreatesStaffWithRealEmailAccountAndEnforcesInitialPasswordChange(): void
    {
        $facility = $this->createFacility('Kita Kombi Echt', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-kombi-echt@example.test',
            displayName: 'Leitung Echt',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        $createUrl = sprintf('/facilities/%s/staff/new', $facility->getIdString());
        $crawler = $this->client->request('GET', $createUrl);
        self::assertResponseIsSuccessful();

        // Only Mitarbeiter and Planer are offered in onboarding role select
        self::assertCount(1, $crawler->filter('[data-wizard-account-panel]'));
        $roleValues = $crawler->filter('#staff-account-role option')->each(
            static fn ($node): string => (string) $node->attr('value'),
        );
        self::assertSame([UserRole::Mitarbeiter->value, UserRole::Planer->value], $roleValues);

        $form = $crawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Lena Echtkonto',
            'short_name' => 'Lena E.',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'create_account' => '1',
            'account_role' => UserRole::Mitarbeiter->value,
            'account_display_name' => 'Lena Echtkonto',
            'account_email_mode' => 'real',
            'account_email' => 'lena.echt@kita-real.de',
            'account_password' => 'InitialPass2026!',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', 'Mitarbeiter und Benutzerkonto wurden angelegt.');

        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        self::assertCount(1, $snapshot->staffMembers);
        $createdStaff = $snapshot->staffMembers[0];
        self::assertSame('Lena Echtkonto', $createdStaff->displayName);

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $createdUser = $userRepo->findByEmail('lena.echt@kita-real.de');
        self::assertNotNull($createdUser);
        self::assertSame('Lena Echtkonto', $createdUser->getDisplayName());
        self::assertSame(UserRole::Mitarbeiter, $createdUser->highestRole());
        self::assertFalse($createdUser->isFictionalEmail());
        self::assertTrue($createdUser->mustChangePassword());
        self::assertNotNull($createdUser->getLinkedStaffId());
        self::assertTrue($createdUser->getLinkedStaffId()->equals($createdStaff->id));
        self::assertNotNull($createdUser->getFacilityId());
        self::assertTrue($createdUser->getFacilityId()->equals($facility->getId()));

        /** @var list<SecurityAuditLogEntity> $auditEntries */
        $auditEntries = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => SecurityAuditAction::UserCreated->value,
            'targetId' => $createdUser->getIdString(),
        ]);
        self::assertCount(1, $auditEntries);
        self::assertSame('staff_onboarding', $auditEntries[0]->getMetadata()['source'] ?? null);
        self::assertSame(false, $auditEntries[0]->getMetadata()['isFictionalEmail'] ?? null);
        self::assertSame(true, $auditEntries[0]->getMetadata()['mustChangePassword'] ?? null);

        // New user logs in with initial password -> enforced redirect to /account/security#zugangsdaten
        $this->client->getCookieJar()->clear();
        $this->submitLoginForm('lena.echt@kita-real.de', 'InitialPass2026!');
        self::assertResponseRedirects();

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseRedirects('/account/security#zugangsdaten');

        $securityCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Erstpasswort jetzt aendern', (string) $this->client->getResponse()->getContent());

        // Change password clears mustChangePassword and unlocks the application
        $pwForm = $securityCrawler->selectButton('Passwort aendern')->form([
            'current_password' => 'InitialPass2026!',
            'new_password' => 'MeinNeuesSicheresPasswort2026!',
            'confirm_new_password' => 'MeinNeuesSicheresPasswort2026!',
        ]);
        $this->client->submit($pwForm);
        self::assertResponseRedirects('/account/security');

        /** @var UserRepositoryInterface $userRepoAfterPw */
        $userRepoAfterPw = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedUser = $userRepoAfterPw->findByEmail('lena.echt@kita-real.de');
        self::assertNotNull($reloadedUser);
        self::assertFalse($reloadedUser->mustChangePassword());

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
    }

    public function testFictionalPlanerAccountWithoutCarrierSkipsAllOutgoingMailsWhileKeepingInAppNotifications(): void
    {
        // Standalone facility WITHOUT carrier
        $facility = $this->createFacility('Kita Solo Fiktiv', FacilityType::Kita, 2026, carrierId: null);
        $this->seedActiveFacilityMailConfig($facility->getId());

        $leitung = $this->createUser(
            email: 'leitung-solo@kita-real.de',
            displayName: 'Leitung Solo',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        $createUrl = sprintf('/facilities/%s/staff/new', $facility->getIdString());
        $crawler = $this->client->request('GET', $createUrl);
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Tom Planer',
            'personnel_number' => '4711',
            'weekly_work_days' => '5',
            'weekly_hours' => '38.5',
            'annual_leave_days' => '30.0',
            'create_account' => '1',
            'account_role' => UserRole::Planer->value,
            'account_display_name' => 'Tom Planer Konto',
            'account_email_mode' => 'fictional',
            // Non-reserved domain without carrier short code: ONLY persisted isFictionalEmail catches this!
            'account_email' => 'tom.planer@kita-real.de',
            'account_password' => 'PlanerInitPass2026!',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $planer = $userRepo->findByEmail('tom.planer@kita-real.de');
        self::assertNotNull($planer);
        self::assertSame(UserRole::Planer, $planer->highestRole());
        self::assertTrue($planer->isFictionalEmail());
        self::assertTrue($planer->mustChangePassword());

        // 1. Trigger notification -> In-App notification created, 0 emails sent, 0 errors
        CapturingMailSender::clearCaptured();
        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $planer->getId(),
            facilityId: $facility->getId(),
            type: NotificationType::ShiftSwapRequested,
            title: 'Neuer Tauschvorschlag',
            body: 'Bitte pruefen Sie die Tauschanfrage fuer Donnerstag.',
        ));

        self::assertCount(0, CapturingMailSender::captured());
        $inAppNotifications = $this->entityManager->getRepository(NotificationEntity::class)->findBy([
            'recipientUserId' => $planer->getIdString(),
        ]);
        self::assertCount(1, $inAppNotifications);

        // 2. Password reset request -> 0 tokens, 0 emails sent, 0 errors
        /** @var PasswordResetService $passwordResetService */
        $passwordResetService = static::getContainer()->get(PasswordResetService::class);
        $passwordResetService->requestReset(
            rawEmail: 'tom.planer@kita-real.de',
            clientIp: '127.0.0.1',
            resetUrlBuilder: static fn (string $token): string => 'https://example.invalid/reset/'.$token,
        );
        self::assertCount(0, CapturingMailSender::captured());
        $resetTokens = $this->entityManager->getRepository(PasswordResetTokenEntity::class)->findBy([
            'userId' => $planer->getIdString(),
        ]);
        self::assertCount(0, $resetTokens);

        // 3. Direct admin test mail via sendWithEntity -> cleanly skipped, 0 emails sent
        /** @var MailConfigurationService $mailConfigService */
        $mailConfigService = static::getContainer()->get(MailConfigurationService::class);
        $testMailResult = $mailConfigService->sendTestMail(
            actor: $leitung,
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->getIdString(),
            recipientEmail: 'tom.planer@kita-real.de',
            scopeDisplayLabel: $facility->getName(),
        );
        self::assertFalse($testMailResult->success);
        self::assertStringContainsString('fiktive Login-Adresse', (string) $testMailResult->errorMessage);
        self::assertCount(0, CapturingMailSender::captured());

        // 4. Logged-in fictional user sees calm info banner on /account/security
        $this->loginUserWithMfa($planer);
        $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Ihr Konto nutzt eine fiktive Login-Adresse ohne Postfach (kein E-Mail-Versand)',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    public function testAccountValidationErrorsPersistZeroOrphanStaffRecordsAndNeverEchoPassword(): void
    {
        $facility = $this->createFacility('Kita Atomar', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-atomar@kita-real.de',
            displayName: 'Leitung Atomar',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->createUser(
            email: 'bereits.vergeben@kita-real.de',
            displayName: 'Bestand Nutzer',
            plainPassword: 'BestandPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        $createUrl = sprintf('/facilities/%s/staff/new', $facility->getIdString());

        // Case A: Duplicate email
        $crawler1 = $this->client->request('GET', $createUrl);
        $form1 = $crawler1->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Kein Waise Eins',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'create_account' => '1',
            'account_role' => UserRole::Mitarbeiter->value,
            'account_display_name' => 'Kein Waise Eins Konto',
            'account_email_mode' => 'real',
            'account_email' => 'bereits.vergeben@kita-real.de',
            'account_password' => 'SuperGeheimesTestPW2026!',
        ]);
        $this->client->submit($form1);
        self::assertResponseIsSuccessful();
        $html1 = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('wird bereits von einem anderen Benutzerkonto verwendet', $html1);
        self::assertStringContainsString('Kein Waise Eins Konto', $html1);
        self::assertStringContainsString('bereits.vergeben@kita-real.de', $html1);
        self::assertStringNotContainsString('SuperGeheimesTestPW2026!', $html1);

        // Case B: Weak password (< 10 chars)
        $crawler2 = $this->client->request('GET', $createUrl);
        $form2 = $crawler2->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Kein Waise Zwei',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'create_account' => '1',
            'account_role' => UserRole::Mitarbeiter->value,
            'account_display_name' => 'Kein Waise Zwei',
            'account_email_mode' => 'real',
            'account_email' => 'frisch@kita-real.de',
            'account_password' => 'kurz123',
        ]);
        $this->client->submit($form2);
        self::assertResponseIsSuccessful();
        $html2 = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('mindestens 10 Zeichen', $html2);
        self::assertStringNotContainsString('kurz123', $html2);

        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        self::assertCount(0, $snapshot->staffMembers);

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        self::assertNull($userRepo->findByEmail('frisch@kita-real.de'));
    }

    public function testDelegatedPlanerCannotSeeOrForgeAccountCreationAndHigherRolesAreBlocked(): void
    {
        $facility = $this->createFacility('Kita RBAC Onboarding', FacilityType::Kita, 2026);
        $admin = $this->createUser(
            email: 'admin-rbac@example.test',
            displayName: 'Admin RBAC',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $delegatedPlaner = $this->createUser(
            email: 'planer-delegated@example.test',
            displayName: 'Planer Delegiert',
            plainPassword: 'PlanerPassword123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            delegatedPermissions: [Permission::StaffCreate],
        );

        // 1. Delegated Planer sees NO account-creation UI on /staff/new
        $this->loginUserWithMfa($delegatedPlaner);
        $createUrl = sprintf('/facilities/%s/staff/new', $facility->getIdString());
        $planerCrawler = $this->client->request('GET', $createUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $planerCrawler->filter('[data-wizard-account-panel]'));
        self::assertCount(0, $planerCrawler->filter('input[name="create_account"]'));

        $csrfToken = (string) $planerCrawler->filter('form[method="post"] input[name="_token"]')->attr('value');

        // 2. Delegated Planer forging create_account=1 -> hard 403, 0 staff, 0 accounts
        $this->client->request('POST', $createUrl, [
            '_token' => $csrfToken,
            'display_name' => 'Gefaelscht Planer',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'create_account' => '1',
            'account_role' => UserRole::Mitarbeiter->value,
            'account_display_name' => 'Gefaelscht Planer',
            'account_email_mode' => 'real',
            'account_email' => 'forged-by-planer@kita-real.de',
            'account_password' => 'ForgedPass2026!',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Even Admin forging account_role=ROLE_LEITUNG on /staff/new -> hard 403, 0 staff, 0 accounts
        $this->loginUserWithMfa($admin);
        $adminCrawler = $this->client->request('GET', $createUrl);
        self::assertResponseIsSuccessful();
        $adminToken = (string) $adminCrawler->filter('form[method="post"] input[name="_token"]')->attr('value');

        $this->client->request('POST', $createUrl, [
            '_token' => $adminToken,
            'display_name' => 'Eskalation Versuch',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'create_account' => '1',
            'account_role' => UserRole::Leitung->value,
            'account_display_name' => 'Eskalation Versuch',
            'account_email_mode' => 'real',
            'account_email' => 'forged-leitung@kita-real.de',
            'account_password' => 'ForgedPass2026!',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        self::assertCount(0, $snapshot->staffMembers);

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        self::assertNull($userRepo->findByEmail('forged-by-planer@kita-real.de'));
        self::assertNull($userRepo->findByEmail('forged-leitung@kita-real.de'));
    }

    public function testStandaloneAccountsCreateAndEditPersistFictionalEmailModeAndControlMailDispatch(): void
    {
        $facility = $this->createFacility('Kita Konten Schalter', FacilityType::Kita, 2026, carrierId: null);
        $this->seedActiveFacilityMailConfig($facility->getId());

        $leitung = $this->createUser(
            email: 'leitung-schalter@kita-real.de',
            displayName: 'Leitung Schalter',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        // 1. Create account via /accounts with email_mode = fictional
        $accountsCrawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $createToken = (string) $accountsCrawler->filter('form[action="/accounts/create"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/accounts/create', [
            '_token' => $createToken,
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
            'email_mode' => 'fictional',
            'email' => 'schalter.ma@kita-real.de',
            'display_name' => 'Schalter Mitarbeiter',
            'password' => 'SchalterPass2026!',
        ]);
        self::assertResponseRedirects();

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Kein E-Mail-Versand', (string) $this->client->getResponse()->getContent());

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $created = $userRepo->findByEmail('schalter.ma@kita-real.de');
        self::assertNotNull($created);
        self::assertTrue($created->isFictionalEmail());

        // Mail dispatch MUST skip while fictional
        CapturingMailSender::clearCaptured();
        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $created->getId(),
            facilityId: $facility->getId(),
            type: NotificationType::ShiftSwapRequested,
            title: 'Test Fiktiv',
            body: 'Darf nicht per Mail gesendet werden.',
        ));
        $this->drainMailOutbox();
        self::assertCount(0, CapturingMailSender::captured());

        // 2. Edit account via /accounts/{id}/edit -> switch to real email -> mail dispatch now delivers!
        $editUrl = sprintf('/accounts/%s/edit', $created->getIdString());
        $editCrawler = $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        $editToken = (string) $editCrawler->filter('form[action$="/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', $editUrl, [
            '_token' => $editToken,
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
            'email_mode' => 'real',
            'display_name' => 'Schalter Mitarbeiter',
        ]);
        self::assertResponseRedirects();

        /** @var UserRepositoryInterface $userRepoAfterReal */
        $userRepoAfterReal = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedReal = $userRepoAfterReal->findById($created->getId());
        self::assertNotNull($reloadedReal);
        self::assertFalse($reloadedReal->isFictionalEmail());

        CapturingMailSender::clearCaptured();
        /** @var NotificationDispatcherInterface $dispatcherAfterReal */
        $dispatcherAfterReal = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcherAfterReal->dispatch(new NotificationDispatchItem(
            recipientUserId: $reloadedReal->getId(),
            facilityId: $facility->getId(),
            type: NotificationType::ShiftSwapRequested,
            title: 'Test Echt',
            body: 'Muss per Mail zugestellt werden.',
        ));
        $this->drainMailOutbox();
        self::assertCount(1, CapturingMailSender::captured());
        self::assertSame('schalter.ma@kita-real.de', CapturingMailSender::captured()[0]['message']->toEmail);

        // 3. Switch back to fictional -> mail dispatch skips again
        $editCrawler2 = $this->client->request('GET', $editUrl);
        $editToken2 = (string) $editCrawler2->filter('form[action$="/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', $editUrl, [
            '_token' => $editToken2,
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facility->getIdString(),
            'email_mode' => 'fictional',
            'display_name' => 'Schalter Mitarbeiter',
        ]);
        self::assertResponseRedirects();

        /** @var UserRepositoryInterface $userRepoAfterFictional */
        $userRepoAfterFictional = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedFictional = $userRepoAfterFictional->findById($created->getId());
        self::assertNotNull($reloadedFictional);
        self::assertTrue($reloadedFictional->isFictionalEmail());

        CapturingMailSender::clearCaptured();
        /** @var NotificationDispatcherInterface $dispatcherAfterFictional */
        $dispatcherAfterFictional = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcherAfterFictional->dispatch(new NotificationDispatchItem(
            recipientUserId: $reloadedFictional->getId(),
            facilityId: $facility->getId(),
            type: NotificationType::ShiftSwapRequested,
            title: 'Test Wieder Fiktiv',
            body: 'Darf erneut nicht per Mail gesendet werden.',
        ));
        $this->drainMailOutbox();
        self::assertCount(0, CapturingMailSender::captured());
    }

    private function seedActiveFacilityMailConfig(FacilityId $facilityId): void
    {
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);

        $entity = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facilityId->toString(),
            isActive: true,
            globalFallbackAllowed: false,
            driver: MailDriverType::Smtp,
            fromEmail: 'noreply@kita-real.de',
            fromName: 'Kita Test',
            replyToEmail: null,
            settings: new MailTransportSettings(smtpHost: 'smtp.kita-real.de', smtpPort: 587),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials()),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: true,
            ),
            updatedByDisplayName: 'Test Admin',
            now: new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $repo->save($entity);
    }
}
