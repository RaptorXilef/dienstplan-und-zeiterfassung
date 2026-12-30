<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\Permission;
use App\Contracts\Security\SecretEncryptionException;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Retention\ProcessAccountRetentionCommand;
use App\Identity\Application\Retention\ProcessAccountRetentionHandler;
use App\Identity\Application\SystemOperations\ClearApplicationCacheHandler;
use App\Identity\Application\SystemOperations\EmergencyBreachResetCommand;
use App\Identity\Application\SystemOperations\EmergencyBreachResetHandler;
use App\Identity\Application\SystemOperations\EncryptLegacyDatabaseFieldsCommand;
use App\Identity\Application\SystemOperations\EncryptLegacyDatabaseFieldsHandler;
use App\Identity\Application\SystemOperations\MaintenanceAction;
use App\Identity\Application\SystemOperations\MigrationRunnerInterface;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyCommand;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyHandler;
use App\Identity\Application\SystemOperations\RunPendingMigrationsHandler;
use App\Identity\Application\SystemOperations\SetupTokenPolicy;
use App\Identity\Application\SystemOperations\StepUpAuthenticator;
use App\Identity\Application\SystemOperations\StepUpProofStoreInterface;
use App\Identity\Domain\Security\PasskeyVerificationException;
use App\Identity\Domain\Security\StepUpAuthenticationException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\SystemOperations\CronTokenPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\WebAuthnPasskeyService;
use App\Identity\Infrastructure\SystemOperations\SetupStateDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class SystemMaintenanceController extends AbstractController
{
    public const string STEP_UP_PASSKEY_CSRF_TOKEN_ID = 'admin_system_step_up_passkey';

    public function __construct(
        private readonly SetupStateDetector $setupStateDetector,
        private readonly SetupTokenPolicy $setupTokenPolicy,
        private readonly MigrationRunnerInterface $migrationRunner,
        private readonly SecretCipherInterface $secretCipher,
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserPasskeyRepositoryInterface $passkeyRepository,
        private readonly StepUpAuthenticator $stepUpAuthenticator,
        private readonly StepUpProofStoreInterface $stepUpProofStore,
        private readonly WebAuthnPasskeyService $passkeyService,
        private readonly RunPendingMigrationsHandler $runPendingMigrationsHandler,
        private readonly ClearApplicationCacheHandler $clearApplicationCacheHandler,
        private readonly RotateEncryptionKeyHandler $rotateEncryptionKeyHandler,
        private readonly EncryptLegacyDatabaseFieldsHandler $encryptLegacyDatabaseFieldsHandler,
        private readonly EmergencyBreachResetHandler $emergencyBreachResetHandler,
        private readonly ProcessAccountRetentionHandler $processAccountRetentionHandler,
        private readonly CronTokenPolicy $cronTokenPolicy,
        private readonly SecurityAuditLogger $auditLogger,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        #[Autowire(param: 'kernel.environment')]
        private readonly string $appEnv,
        #[Autowire('%env(default::APP_CRON_TOKEN)%')]
        private readonly ?string $configuredCronToken = null,
    ) {
    }

    #[Route('/admin/system', name: 'app_admin_system_index', methods: ['GET'])]
    public function index(): Response
    {
        $actor = $this->requireSuperAdmin();

        $detection = $this->setupStateDetector->detectDetailed();
        $migrationStatus = $this->migrationRunner->getStatus();

        $encryptionDryRun = null;
        $encryptionDryRunError = null;
        try {
            $encryptionDryRun = $this->rotateEncryptionKeyHandler->handle(new RotateEncryptionKeyCommand(
                actor: $actor,
                oldKey: null,
                dryRun: true,
                source: 'browser_overview',
            ));
        } catch (SecretEncryptionException $exception) {
            $encryptionDryRunError = $exception->getMessage();
        }

        $allUsers = $this->userRepository->findAllOrdered();
        $passkeyCountsByUserId = $this->passkeyRepository->countGroupedByUserId();
        $totpEnabledUserCount = 0;
        $passkeyUserCount = 0;
        $totalPasskeyCount = 0;

        foreach ($allUsers as $user) {
            if ($user->isTotpEnabled()) {
                ++$totpEnabledUserCount;
            }

            $userPasskeyCount = $passkeyCountsByUserId[$user->getIdString()] ?? 0;
            if ($userPasskeyCount > 0) {
                ++$passkeyUserCount;
                $totalPasskeyCount += $userPasskeyCount;
            }
        }

        $actorPasskeyCount = $passkeyCountsByUserId[$actor->getIdString()] ?? 0;
        $retentionPreview = $this->processAccountRetentionHandler->handle(new ProcessAccountRetentionCommand(
            dryRun: true,
            source: 'admin_ui_preview',
            actor: $actor,
        ));
        $cronTokenConfigured = $this->cronTokenPolicy->isConfigured($this->configuredCronToken ?? '');

        return $this->render('identity/system_maintenance.html.twig', [
            'phpVersion' => PHP_VERSION,
            'appEnv' => $this->appEnv,
            'detection' => $detection,
            'migrationStatus' => $migrationStatus,
            'usesDedicatedEncryptionKey' => $this->secretCipher->usesDedicatedEncryptionKey(),
            'encryptionDryRun' => $encryptionDryRun,
            'encryptionDryRunError' => $encryptionDryRunError,
            'totalUserCount' => count($allUsers),
            'totpEnabledUserCount' => $totpEnabledUserCount,
            'passkeyUserCount' => $passkeyUserCount,
            'totalPasskeyCount' => $totalPasskeyCount,
            'setupTokenStillConfigured' => $this->setupTokenPolicy->hasConfiguredToken(),
            'cronTokenConfigured' => $cronTokenConfigured,
            'retentionPreview' => $retentionPreview,
            'actorHasTotp' => $actor->isTotpEnabled(),
            'actorTotpDigits' => $actor->getTotpDigits(),
            'actorHasPasskeys' => $actorPasskeyCount > 0,
            'stepUpPasskeyCsrfToken' => $this->csrfTokenManager->getToken(self::STEP_UP_PASSKEY_CSRF_TOKEN_ID)->getValue(),
            'actionRunMigrations' => MaintenanceAction::RunMigrations->value,
            'actionClearCache' => MaintenanceAction::ClearCache->value,
            'actionRotateKey' => MaintenanceAction::RotateEncryptionKey->value,
            'actionEncryptLegacy' => MaintenanceAction::EncryptLegacyFields->value,
            'actionBreachReset' => MaintenanceAction::EmergencyBreachReset->value,
            'actionRunRetention' => MaintenanceAction::RunAccountRetention->value,
        ]);
    }

    #[Route('/admin/system/step-up/passkey/options', name: 'app_admin_system_step_up_passkey_options', methods: ['POST'])]
    public function stepUpPasskeyOptions(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidHeaderCsrf($request, self::STEP_UP_PASSKEY_CSRF_TOKEN_ID);

        $payload = $this->decodeJsonBody($request);
        $action = $this->parseMaintenanceAction($payload['action'] ?? null);
        if ($action === null) {
            return new JsonResponse(['error' => 'Ungueltige Wartungsaktion fuer Step-Up-Bestaetigung.'], Response::HTTP_BAD_REQUEST);
        }

        if ($this->passkeyRepository->countByUserId($actor->getId()) === 0) {
            return new JsonResponse(['error' => 'Fuer Ihr Konto ist kein Passkey registriert. Bitte verwenden Sie einen TOTP-Code.'], Response::HTTP_BAD_REQUEST);
        }

        $options = $this->passkeyService->createAuthenticationOptions(
            forUser: $actor,
            request: $request,
            purpose: $this->passkeyPurposeForAction($action),
        );

        return new JsonResponse($options, Response::HTTP_OK);
    }

    #[Route('/admin/system/step-up/passkey/verify', name: 'app_admin_system_step_up_passkey_verify', methods: ['POST'])]
    public function stepUpPasskeyVerify(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidHeaderCsrf($request, self::STEP_UP_PASSKEY_CSRF_TOKEN_ID);

        $payload = $this->decodeJsonBody($request);
        $action = $this->parseMaintenanceAction($payload['action'] ?? null);
        if ($action === null) {
            return new JsonResponse(['error' => 'Ungueltige Wartungsaktion fuer Step-Up-Bestaetigung.'], Response::HTTP_BAD_REQUEST);
        }

        $credential = $payload['credential'] ?? null;
        if (!is_array($credential)) {
            return new JsonResponse(['error' => 'Fehlende Passkey-Daten.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $credentialJson = json_encode($credential, JSON_THROW_ON_ERROR);
            $result = $this->passkeyService->verifyAuthentication(
                credentialJson: $credentialJson,
                request: $request,
                purpose: $this->passkeyPurposeForAction($action),
                expectedUser: $actor,
            );
        } catch (CustomUserMessageAccountStatusException $exception) {
            $this->recordPasskeyStepUpFailure($actor, $action, 'inactive_account');

            return new JsonResponse(['error' => $exception->getMessageKey()], Response::HTTP_FORBIDDEN);
        } catch (PasskeyVerificationException $exception) {
            $this->recordPasskeyStepUpFailure($actor, $action, 'passkey_verification_failed');

            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNAUTHORIZED);
        }

        if (!$result->userVerified) {
            $this->recordPasskeyStepUpFailure($actor, $action, 'passkey_user_not_verified');

            return new JsonResponse([
                'error' => 'Fuer die Step-Up-Bestaetigung ist eine biometrische oder PIN-Verifikation am Passkey erforderlich.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $proofToken = $this->stepUpProofStore->issueProof(
            userId: $actor->getId(),
            action: $action,
            ttlSeconds: StepUpProofStoreInterface::DEFAULT_TTL_SECONDS,
        );

        return new JsonResponse([
            'ok' => true,
            'proofToken' => $proofToken,
            'action' => $action->value,
            'expiresInSeconds' => StepUpProofStoreInterface::DEFAULT_TTL_SECONDS,
        ], Response::HTTP_OK);
    }

    #[Route('/admin/system/migrations/run', name: 'app_admin_system_migrations_run', methods: ['POST'])]
    public function runMigrations(Request $request): Response
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidFormCsrf($request, 'admin_system_migrations_run');

        if (!$this->verifyStepUpOrFlash($actor, MaintenanceAction::RunMigrations, $request)) {
            return $this->redirectToRoute('app_admin_system_index');
        }

        try {
            $result = $this->runPendingMigrationsHandler->handle($actor, recordAudit: true);

            if ($result->alreadyUpToDate) {
                $this->addFlash('success', 'Datenbank ist bereits aktuell - es standen keine offenen Migrationen aus.');
            } else {
                $this->addFlash(
                    'success',
                    sprintf('%d ausstehende Datenbank-Migration(en) wurden erfolgreich ausgefuehrt.', $result->executedCount),
                );
            }
        } catch (\Throwable) {
            $this->addFlash('error', 'Beim Ausfuehren der Datenbank-Migrationen ist ein Fehler aufgetreten.');
        }

        return $this->redirectToRoute('app_admin_system_index');
    }

    #[Route('/admin/system/cache/clear', name: 'app_admin_system_cache_clear', methods: ['POST'])]
    public function clearCache(Request $request): Response
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidFormCsrf($request, 'admin_system_cache_clear');

        if (!$this->verifyStepUpOrFlash($actor, MaintenanceAction::ClearCache, $request)) {
            return $this->redirectToRoute('app_admin_system_index');
        }

        try {
            $result = $this->clearApplicationCacheHandler->handle($actor);

            $this->addFlash(
                'success',
                sprintf(
                    'Anwendungs-Cache wurde erfolgreich geleert (%d Cache-Pools, %d zwischengespeicherte Template-Dateien entfernt).',
                    count($result->clearedPools),
                    $result->removedFilesCount,
                ),
            );
        } catch (\Throwable) {
            $this->addFlash('error', 'Der Anwendungs-Cache konnte nicht vollstaendig geleert werden.');
        }

        return $this->redirectToRoute('app_admin_system_index');
    }

    #[Route('/admin/system/encryption-key/rotate', name: 'app_admin_system_encryption_key_rotate', methods: ['POST'])]
    public function rotateEncryptionKey(Request $request): Response
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidFormCsrf($request, 'admin_system_encryption_key_rotate');

        if (!$this->verifyStepUpOrFlash($actor, MaintenanceAction::RotateEncryptionKey, $request)) {
            return $this->redirectToRoute('app_admin_system_index');
        }

        $oldKeyInput = trim($request->request->getString('old_key'));
        $dryRun = $request->request->getBoolean('dry_run', false);

        try {
            $result = $this->rotateEncryptionKeyHandler->handle(new RotateEncryptionKeyCommand(
                actor: $actor,
                oldKey: $oldKeyInput !== '' ? $oldKeyInput : null,
                dryRun: $dryRun,
                source: 'browser',
            ));

            if ($result->totalInspected === 0) {
                $this->addFlash('success', 'Keine verschluesselten Geheimnisse oder sensiblen Datenbankfelder gefunden.');
            } elseif ($result->dryRun) {
                $this->addFlash(
                    'success',
                    sprintf(
                        'Dry-Run abgeschlossen: %d Secret(s)/Feld(er) wuerden neu verschluesselt, %d bereits aktuell (gesamt %d).',
                        $result->rotatedCount,
                        $result->alreadyCurrentCount,
                        $result->totalInspected,
                    ),
                );
            } else {
                $this->addFlash(
                    'success',
                    sprintf(
                        'Schluesselrotation erfolgreich: %d Secret(s)/Feld(er) neu verschluesselt, %d bereits aktuell (gesamt %d).',
                        $result->rotatedCount,
                        $result->alreadyCurrentCount,
                        $result->totalInspected,
                    ),
                );
            }
        } catch (SecretEncryptionException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_system_index');
    }

    #[Route('/admin/system/encryption/encrypt-legacy', name: 'app_admin_system_encrypt_legacy_fields', methods: ['POST'])]
    public function encryptLegacyFields(Request $request): Response
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidFormCsrf($request, 'admin_system_encrypt_legacy_fields');

        if (!$this->verifyStepUpOrFlash($actor, MaintenanceAction::EncryptLegacyFields, $request)) {
            return $this->redirectToRoute('app_admin_system_index');
        }

        try {
            $result = $this->encryptLegacyDatabaseFieldsHandler->handle(new EncryptLegacyDatabaseFieldsCommand(
                actor: $actor,
                dryRun: false,
                source: 'browser',
            ));

            if ($result->encryptedCount === 0) {
                $this->addFlash('success', 'Alle sensiblen Datenbankfelder vollstaendig v2-verschluesselt.');
            } else {
                $this->addFlash(
                    'success',
                    sprintf(
                        'Nachverschluesselung erfolgreich: %d Feld(er) in v2-Format verschluesselt (davon %d Klartext-Alt-Felder, %d bereits aktuell).',
                        $result->encryptedCount,
                        $result->legacyPlaintextCount,
                        $result->alreadyEncryptedCount,
                    ),
                );
            }
        } catch (SecretEncryptionException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_system_index');
    }

    #[Route('/admin/system/breach-reset', name: 'app_admin_system_breach_reset', methods: ['POST'])]
    public function breachReset(Request $request): Response
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidFormCsrf($request, 'admin_system_breach_reset');

        if (!$this->verifyStepUpOrFlash($actor, MaintenanceAction::EmergencyBreachReset, $request)) {
            return $this->redirectToRoute('app_admin_system_index');
        }

        if (!$request->request->getBoolean('confirm_breach_reset', false)) {
            $this->addFlash('error', 'Bitte bestaetigen Sie das Sicherheits-Kontrollkaestchen fuer den Notfall-MFA-Reset.');

            return $this->redirectToRoute('app_admin_system_index');
        }

        $scope = $request->request->getString('scope', 'only_admins');
        if (!in_array($scope, ['only_admins', 'all_users'], true)) {
            $this->addFlash('error', 'Ungueltiger Geltungsbereich fuer den Notfall-MFA-Reset.');

            return $this->redirectToRoute('app_admin_system_index');
        }

        $onlyAdmins = $scope === 'only_admins';
        $includePasskeys = $request->request->getBoolean('include_passkeys', false);

        $result = $this->emergencyBreachResetHandler->handle(new EmergencyBreachResetCommand(
            actor: $actor,
            onlyAdmins: $onlyAdmins,
            includePasskeys: $includePasskeys,
            source: 'browser',
        ));

        $this->addFlash(
            'success',
            sprintf(
                'Notfall-MFA-Reset ausgefuehrt (%s): %d TOTP-Konfiguration(en) geloescht, %d Passkey(s) geloescht.',
                $onlyAdmins ? 'nur globale Admins' : 'alle Benutzer',
                $result->totpResetCount,
                $result->deletedPasskeysCount,
            ),
        );

        return $this->redirectToRoute('app_admin_system_index');
    }

    #[Route('/admin/system/account-retention/run', name: 'app_admin_system_account_retention_run', methods: ['POST'])]
    public function runAccountRetention(Request $request): Response
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidFormCsrf($request, 'admin_system_account_retention_run');

        if (!$this->verifyStepUpOrFlash($actor, MaintenanceAction::RunAccountRetention, $request)) {
            return $this->redirectToRoute('app_admin_system_index');
        }

        $result = $this->processAccountRetentionHandler->handle(new ProcessAccountRetentionCommand(
            dryRun: false,
            source: 'admin_ui',
            actor: $actor,
            clientIp: $request->getClientIp(),
        ));

        if ($result->lockedCount === 0 && $result->anonymizedCount === 0) {
            $this->addFlash(
                'success',
                sprintf('Aufbewahrungspruefung (%s) abgeschlossen: Aktuell waren keine Konten faellig.', $result->evaluatedDate),
            );
        } else {
            $this->addFlash(
                'success',
                sprintf(
                    'Aufbewahrungspruefung (%s) ausgefuehrt: %d Konto/Konten nach Austrittsdatum gesperrt, %d Konto/Konten DSGVO-konform anonymisiert.',
                    $result->evaluatedDate,
                    $result->lockedCount,
                    $result->anonymizedCount,
                ),
            );
        }

        return $this->redirectToRoute('app_admin_system_index');
    }

    private function requireSuperAdmin(): UserEntity
    {
        $this->denyAccessUnlessGranted(Permission::SystemManageSuperAdmins->value);

        $user = $this->getUser();
        if (!$user instanceof UserEntity) {
            throw new AccessDeniedHttpException('Anmeldung als Superadmin erforderlich.');
        }

        return $user;
    }

    private function verifyStepUpOrFlash(UserEntity $actor, MaintenanceAction $action, Request $request): bool
    {
        try {
            $this->stepUpAuthenticator->verify(
                actor: $actor,
                action: $action,
                currentPassword: $request->request->getString('current_password'),
                totpCode: $request->request->getString('totp_code'),
                passkeyProofToken: $request->request->getString('step_up_passkey_token'),
            );

            return true;
        } catch (StepUpAuthenticationException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return false;
        }
    }

    private function assertValidFormCsrf(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }

    private function assertValidHeaderCsrf(Request $request, string $tokenId): void
    {
        $token = (string) $request->headers->get('X-CSRF-Token', '');
        if ($token === '' || !$this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonBody(Request $request): array
    {
        try {
            $decoded = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new BadRequestHttpException('Ungueltiger JSON-Request.', previous: $e);
        }

        if (!is_array($decoded)) {
            throw new BadRequestHttpException('Ungueltiger JSON-Request.');
        }

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function parseMaintenanceAction(mixed $rawAction): ?MaintenanceAction
    {
        if (!is_string($rawAction)) {
            return null;
        }

        return MaintenanceAction::tryFrom(trim($rawAction));
    }

    private function passkeyPurposeForAction(MaintenanceAction $action): string
    {
        return 'step_up:'.$action->value;
    }

    private function recordPasskeyStepUpFailure(UserEntity $actor, MaintenanceAction $action, string $reason): void
    {
        $this->auditLogger->record(
            actor: $actor,
            action: SecurityAuditAction::SystemMaintenanceStepUpFailed,
            targetType: 'system',
            targetId: null,
            metadata: [
                'maintenance_action' => $action->value,
                'reason' => $reason,
            ],
        );
    }
}
