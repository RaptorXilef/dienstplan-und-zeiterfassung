<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\SystemOperations\MigrationRunnerInterface;
use App\Identity\Application\SystemOperations\MigrationStatus;
use App\Identity\Application\SystemOperations\SetupDetectionResult;
use App\Identity\Application\SystemOperations\SetupState;
use App\Identity\Application\SystemOperations\SetupTokenPolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\SystemOperations\SetupStateDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class SetupController extends AbstractController
{
    public const int MIN_SUPERADMIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private readonly SetupStateDetector $setupStateDetector,
        private readonly SetupTokenPolicy $setupTokenPolicy,
        private readonly MigrationRunnerInterface $migrationRunner,
        private readonly CreateUserHandler $createUserHandler,
        private readonly SecurityAuditLogger $auditLogger,
    ) {
    }

    #[Route('/setup', name: 'app_setup_index', methods: ['GET'])]
    public function index(): Response
    {
        $detection = $this->requireUninitializedState();
        $migrationStatus = $this->loadMigrationStatusSafely($detection);

        $tablesReady = $detection->state === SetupState::NoSuperAdmin
            && ($migrationStatus === null || !$migrationStatus->hasPendingMigrations());

        return $this->render('identity/setup.html.twig', [
            'detection' => $detection,
            'migrationStatus' => $migrationStatus,
            'tablesReady' => $tablesReady,
            'isProduction' => $this->setupTokenPolicy->isProduction(),
            'tokenRequired' => $this->setupTokenPolicy->isTokenRequired(),
            'setupBlockedByMissingProdToken' => $this->setupTokenPolicy->isSetupBlockedByMissingProdToken(),
            'minTokenLength' => SetupTokenPolicy::MIN_PROD_TOKEN_LENGTH,
            'minPasswordLength' => self::MIN_SUPERADMIN_PASSWORD_LENGTH,
        ]);
    }

    #[Route('/setup/migrate', name: 'app_setup_migrate', methods: ['POST'])]
    public function migrate(Request $request): Response
    {
        $detection = $this->requireUninitializedState();

        if (!$this->isCsrfTokenValid('setup_migrate', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }

        if ($this->setupTokenPolicy->isSetupBlockedByMissingProdToken()) {
            throw new AccessDeniedHttpException('Im Produktivbetrieb muss zuerst APP_SETUP_TOKEN (mindestens 16 Zeichen) in .env.prod.local gesetzt werden.');
        }

        $submittedToken = $request->request->getString('setup_token');
        if (!$this->setupTokenPolicy->verifySubmittedToken($submittedToken)) {
            $this->addFlash('error', 'Das angegebene Setup-Token ist ungueltig. Bitte pruefen Sie APP_SETUP_TOKEN.');

            return $this->redirectToRoute('app_setup_index');
        }

        if ($detection->state === SetupState::DatabaseUnreachable) {
            $this->addFlash('error', 'Die Datenbank ist derzeit nicht erreichbar. Migrationen konnten nicht gestartet werden.');

            return $this->redirectToRoute('app_setup_index');
        }

        try {
            $result = $this->migrationRunner->migrateToLatest();

            if ($result->alreadyUpToDate) {
                $this->addFlash('success', 'Die Datenbank ist bereits auf dem aktuellen Migrationsstand.');
            } else {
                $this->addFlash(
                    'success',
                    sprintf(
                        '%d Datenbank-Migration(en) erfolgreich ausgefuehrt. Sie koennen jetzt den ersten Superadmin anlegen.',
                        $result->executedCount,
                    ),
                );
            }
        } catch (\Throwable) {
            $this->addFlash('error', 'Beim Ausfuehren der Datenbank-Migrationen ist ein Fehler aufgetreten. Bitte pruefen Sie die Datenbankverbindung und -berechtigungen.');
        }

        return $this->redirectToRoute('app_setup_index');
    }

    #[Route('/setup/create-superadmin', name: 'app_setup_create_superadmin', methods: ['POST'])]
    public function createSuperAdmin(Request $request): Response
    {
        $detection = $this->requireUninitializedState();

        if (!$this->isCsrfTokenValid('setup_create_superadmin', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }

        if ($this->setupTokenPolicy->isSetupBlockedByMissingProdToken()) {
            throw new AccessDeniedHttpException('Im Produktivbetrieb muss zuerst APP_SETUP_TOKEN (mindestens 16 Zeichen) in .env.prod.local gesetzt werden.');
        }

        $submittedToken = $request->request->getString('setup_token');
        if (!$this->setupTokenPolicy->verifySubmittedToken($submittedToken)) {
            $this->addFlash('error', 'Das angegebene Setup-Token ist ungueltig. Bitte pruefen Sie APP_SETUP_TOKEN.');

            return $this->redirectToRoute('app_setup_index');
        }

        if ($detection->state !== SetupState::NoSuperAdmin) {
            $this->addFlash('error', 'Bitte fuehren Sie zuerst Schritt 1 (Datenbank-Migrationen) aus.');

            return $this->redirectToRoute('app_setup_index');
        }

        $migrationStatus = $this->loadMigrationStatusSafely($detection);
        if ($migrationStatus !== null && $migrationStatus->hasPendingMigrations()) {
            $this->addFlash('error', 'Es stehen noch offene Datenbank-Migrationen aus. Bitte fuehren Sie zuerst Schritt 1 vollstaendig aus.');

            return $this->redirectToRoute('app_setup_index');
        }

        $email = trim($request->request->getString('email'));
        $displayName = trim($request->request->getString('display_name'));
        $password = $request->request->getString('password');
        $confirmPassword = $request->request->getString('confirm_password');

        if ($email === '' || $displayName === '') {
            $this->addFlash('error', 'Bitte geben Sie E-Mail-Adresse und Anzeigenamen an.');

            return $this->redirectToRoute('app_setup_index');
        }

        if (mb_strlen($password) < self::MIN_SUPERADMIN_PASSWORD_LENGTH) {
            $this->addFlash(
                'error',
                sprintf('Das Passwort muss mindestens %d Zeichen lang sein.', self::MIN_SUPERADMIN_PASSWORD_LENGTH),
            );

            return $this->redirectToRoute('app_setup_index');
        }

        if (!hash_equals($password, $confirmPassword)) {
            $this->addFlash('error', 'Passwort und Passwort-Bestaetigung stimmen nicht ueberein.');

            return $this->redirectToRoute('app_setup_index');
        }

        try {
            $user = $this->createUserHandler->handle(new CreateUserCommand(
                email: $email,
                displayName: $displayName,
                plainPassword: $password,
                role: UserRole::SuperAdmin,
            ));

            $this->auditLogger->record(
                actor: $user,
                action: SecurityAuditAction::SuperAdminCreatedViaBrowserSetup,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'email' => $user->getEmail(),
                    'source' => 'browser_setup',
                ],
            );

            $this->addFlash(
                'success',
                'Der erste Superadmin wurde erfolgreich angelegt und die Ersteinrichtung dauerhaft gesperrt. Melden Sie sich jetzt an - direkt danach folgt die verpflichtende MFA-Einrichtung.',
            );

            return $this->redirectToRoute('app_login');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_setup_index');
        }
    }

    private function requireUninitializedState(): SetupDetectionResult
    {
        $detection = $this->setupStateDetector->detectDetailed();
        if ($detection->state === SetupState::Initialized) {
            throw new NotFoundHttpException('Die Ersteinrichtung wurde bereits abgeschlossen.');
        }

        return $detection;
    }

    private function loadMigrationStatusSafely(SetupDetectionResult $detection): ?MigrationStatus
    {
        if ($detection->state === SetupState::DatabaseUnreachable) {
            return null;
        }

        try {
            return $this->migrationRunner->getStatus();
        } catch (\Throwable) {
            return null;
        }
    }
}
