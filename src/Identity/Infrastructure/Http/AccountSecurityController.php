<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\FictionalEmailCheckerInterface;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\IdleTimeoutClockInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\PostLoginStartPageResolverInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Identity\Application\AccountSelfService\ChangeOwnEmailCommand;
use App\Identity\Application\AccountSelfService\ChangeOwnEmailHandler;
use App\Identity\Application\AccountSelfService\ChangeOwnPasswordCommand;
use App\Identity\Application\AccountSelfService\ChangeOwnPasswordHandler;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\SystemSecuritySettingsRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\SystemOperations\StepUpProofStoreInterface;
use App\Identity\Domain\Kiosk\KioskPinPolicy;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
use App\Identity\Domain\Security\PasskeyVerificationException;
use App\Identity\Domain\Security\RecoveryCodeGenerator;
use App\Identity\Domain\Security\TotpAlgorithm;
use App\Identity\Domain\Security\TotpConfig;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\MfaSessionState;
use App\Identity\Infrastructure\Security\WebAuthnPasskeyService;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\ThemePreference;
use App\SharedKernel\Domain\WorkLocation;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AccountSecurityController extends AbstractController
{
    public const string PASSKEY_CSRF_TOKEN_ID = 'identity_passkey_manage';
    public const string CREDENTIAL_MUTATION_STEP_UP_ACTION = 'account.credential_mutation';
    private const string PASSKEY_REG_REAUTH_SESSION_KEY = '_identity_passkey_reg_reauth';
    private const int PASSKEY_REG_REAUTH_TTL_SECONDS = 120;

    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserPasskeyRepositoryInterface $passkeyRepository,
        private readonly SystemSecuritySettingsRepositoryInterface $systemSecuritySettingsRepository,
        private readonly TotpService $totpService,
        private readonly RecoveryCodeGenerator $recoveryCodeGenerator,
        private readonly SecretCipherInterface $secretCipher,
        private readonly WebAuthnPasskeyService $passkeyService,
        private readonly MfaSessionState $mfaSessionState,
        private readonly SecurityAuditLogger $auditLogger,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ChangeOwnPasswordHandler $changeOwnPasswordHandler,
        private readonly ChangeOwnEmailHandler $changeOwnEmailHandler,
        private readonly KioskDeviceEnrollmentRepositoryInterface $kioskEnrollmentRepository,
        private readonly AvatarStorageService $avatarStorage,
        private readonly ClockInterface $clock,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly CarrierDirectoryInterface $carrierDirectory,
        private readonly FictionalEmailCheckerInterface $fictionalEmailChecker,
        private readonly PostLoginStartPageResolverInterface $startPageResolver,
        private readonly PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private readonly IdleTimeoutClockInterface $idleTimeoutClock,
        private readonly ?StepUpProofStoreInterface $stepUpProofStore = null,
        private readonly MfaEnforcementPolicy $mfaEnforcementPolicy = new MfaEnforcementPolicy(),
        private readonly KioskPinPolicy $kioskPinPolicy = new KioskPinPolicy(),
    ) {
    }

    #[Route('/account/security', name: 'identity_security_index', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->requireAuthenticatedUser();
        $passkeys = $this->passkeyRepository->findByUserId($user->getId());
        $passkeyCount = count($passkeys);
        $isMandatory = $this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole());
        $hasAnyMfa = $user->isTotpEnabled() || $passkeyCount > 0;
        $pendingSecret = $this->mfaSessionState->getPendingTotpSecret($user->getId());
        $pendingTotpConfig = $this->mfaSessionState->getPendingTotpConfig($user->getId());
        $flashedRecoveryCodes = $this->mfaSessionState->consumeFlashedRecoveryCodes();
        $systemSecuritySettings = $this->systemSecuritySettingsRepository->get();
        $idleTimeoutSettings = $systemSecuritySettings->getIdleTimeoutSettings();
        $effectiveIdleTimeoutSeconds = IdleTimeoutPolicy::resolveEffectiveNormalTimeout($user->getIdleTimeoutSeconds(), $idleTimeoutSettings);
        $effectiveIdleWarningSeconds = IdleTimeoutPolicy::resolveEffectiveWarning(
            $user->getIdleWarningSeconds(),
            $effectiveIdleTimeoutSeconds,
            $idleTimeoutSettings,
        );
        $isFictionalLoginEmail = $this->isUserEmailFictional($user);
        $workLocationContext = $this->resolveWorkLocationContext($user);

        return $this->render('identity/security.html.twig', [
            'user' => $user,
            'isMfaMandatory' => $isMandatory,
            'setupRequired' => $isMandatory && !$hasAnyMfa,
            'mustChangePassword' => $user->mustChangePassword(),
            'totpEnabled' => $user->isTotpEnabled(),
            'activeTotpConfig' => $user->getTotpConfig(),
            'systemSecuritySettings' => $systemSecuritySettings,
            'totpAlgorithms' => TotpAlgorithm::cases(),
            'allowedTotpDigits' => TotpConfig::ALLOWED_DIGITS,
            'remainingRecoveryCodes' => $user->remainingRecoveryCodeCount(),
            'passkeys' => $passkeys,
            'passkeyCount' => $passkeyCount,
            'canDisableTotp' => $this->mfaEnforcementPolicy->canDisableTotp($user->highestRole(), $passkeyCount),
            'canDeleteSinglePasskey' => $this->mfaEnforcementPolicy->canDeletePasskey(
                $user->highestRole(),
                $user->isTotpEnabled(),
                max(0, $passkeyCount - 1),
            ),
            'pendingTotpSecret' => $pendingSecret,
            'pendingTotpConfig' => $pendingTotpConfig,
            'flashedRecoveryCodes' => $flashedRecoveryCodes,
            'minPasswordLength' => ChangeOwnPasswordHandler::MIN_PASSWORD_LENGTH,
            'passkeyCsrfToken' => $this->csrfTokenManager->getToken(self::PASSKEY_CSRF_TOKEN_ID)->getValue(),
            'hasKioskPin' => $user->hasKioskPin(),
            'kioskPinUpdatedAt' => $user->getKioskPinUpdatedAt(),
            'kioskEnrollmentCount' => $this->kioskEnrollmentRepository->countByUserId($user->getId()),
            'pinMinLength' => KioskPinPolicy::MIN_LENGTH,
            'pinMaxLength' => KioskPinPolicy::MAX_LENGTH,
            'hasAvatar' => $user->hasAvatar() && $this->avatarStorage->resolvePath($user->getAvatarFilename()) !== null,
            'mailPreferences' => $user->getMailPreferences(),
            'isFictionalLoginEmail' => $isFictionalLoginEmail,
            'pendingEmail' => $user->getPendingEmail(),
            'pendingEmailExpiresAt' => $user->getPendingEmailExpiresAt(),
            'isPendingEmailExpired' => $user->getPendingEmailExpiresAt() !== null
                && $this->clock->now() >= $user->getPendingEmailExpiresAt(),
            'startPagePreference' => $user->getPreferredStartPage(),
            'availableStartPages' => $this->startPageResolver->availablePreferencesFor($user),
            'defaultStartPage' => $this->startPageResolver->resolveDefault($user)->resolvedPreference,
            'effectiveStartPage' => $this->startPageResolver->resolve($user)->resolvedPreference,
            'themePreference' => $user->getThemePreference(),
            'themeOptions' => ThemePreference::cases(),
            'workLocationFacilityId' => $workLocationContext['facilityId'],
            'workLocationTimeTrackingEnabled' => $workLocationContext['timeTrackingEnabled'],
            'hasLinkedStaffForWorkLocation' => $workLocationContext['hasLinkedStaff'],
            'remoteWorkAllowed' => $workLocationContext['remoteWorkAllowed'],
            'preferredWorkLocation' => $user->getPreferredWorkLocation(),
            'kioskAllowRemoteToggle' => $user->isKioskRemoteToggleAllowed(),
            'workLocationOptions' => WorkLocation::cases(),
            'idleTimeoutSettings' => $idleTimeoutSettings,
            'effectiveIdleTimeoutSeconds' => $effectiveIdleTimeoutSeconds,
            'effectiveIdleWarningSeconds' => $effectiveIdleWarningSeconds,
            'idleWarningMinSeconds' => IdleTimeoutPolicy::WARNING_MIN_SECONDS,
            'idleWarningMaxSeconds' => IdleTimeoutPolicy::WARNING_MAX_SECONDS,
        ]);
    }

    #[Route('/account/security/totp/start', name: 'identity_security_totp_start', methods: ['POST'])]
    public function startTotp(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_totp_start', $request->request->getString('_token'));

        if ($user->isTotpEnabled()) {
            $this->addFlash('error', 'Eine Authenticator-App ist bereits aktiviert.');

            return $this->redirectToRoute('identity_security_index');
        }

        $settings = $this->systemSecuritySettingsRepository->get();
        $defaultConfig = $settings->getDefaultTotpConfig();
        $selectedConfig = $defaultConfig;

        if ($settings->isAllowUserTotpOverride()) {
            $rawAlgorithm = $request->request->getString('totp_algorithm', $defaultConfig->algorithm->value);
            $rawDigits = $request->request->getInt('totp_digits', $defaultConfig->digits);

            try {
                $selectedConfig = TotpConfig::fromPrimitives($rawAlgorithm, $rawDigits, $defaultConfig->period);
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->redirectToRoute('identity_security_index');
            }
        }

        $secret = $this->totpService->generateSecret();
        $this->mfaSessionState->storePendingTotpSecret($user->getId(), $secret, $selectedConfig);

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/totp/cancel', name: 'identity_security_totp_cancel', methods: ['POST'])]
    public function cancelTotp(Request $request): Response
    {
        $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_totp_cancel', $request->request->getString('_token'));

        $this->mfaSessionState->clearPendingTotpSecret();

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/totp/qr', name: 'identity_security_totp_qr', methods: ['GET'])]
    public function totpQr(): Response
    {
        $user = $this->requireAuthenticatedUser();
        $pendingSecret = $this->mfaSessionState->getPendingTotpSecret($user->getId());
        if ($pendingSecret === null) {
            throw new NotFoundHttpException('Keine laufende TOTP-Einrichtung vorhanden.');
        }

        $pendingConfig = $this->mfaSessionState->getPendingTotpConfig($user->getId()) ?? TotpConfig::default();
        $uri = $this->totpService->buildProvisioningUri($pendingSecret, $user->getEmail(), config: $pendingConfig);
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'svgAddXmlHeader' => true,
            'eccLevel' => EccLevel::M,
        ]);

        $rendered = (new QRCode($options))->render($uri);
        $svg = is_string($rendered) ? $rendered : '';

        return new Response($svg, Response::HTTP_OK, [
            'Content-Type' => 'image/svg+xml; charset=utf-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('/account/security/totp/confirm', name: 'identity_security_totp_confirm', methods: ['POST'])]
    public function confirmTotp(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_totp_confirm', $request->request->getString('_token'));

        $pendingSecret = $this->mfaSessionState->getPendingTotpSecret($user->getId());
        if ($pendingSecret === null) {
            $this->addFlash('error', 'Keine laufende Authenticator-Einrichtung gefunden. Bitte starten Sie erneut.');

            return $this->redirectToRoute('identity_security_index');
        }

        $pendingConfig = $this->mfaSessionState->getPendingTotpConfig($user->getId()) ?? TotpConfig::default();
        $code = $request->request->getString('code');
        $matchedSlice = $this->totpService->verifyCode($pendingSecret, $code, config: $pendingConfig);
        if ($matchedSlice === null) {
            $this->addFlash('error', sprintf('Der eingegebene %d-stellige Code ist ungueltig. Bitte pruefen Sie Uhrzeit und Code.', $pendingConfig->digits));

            return $this->redirectToRoute('identity_security_index');
        }

        $encryptedSecret = $this->secretCipher->encrypt($pendingSecret);
        $plainRecoveryCodes = $this->recoveryCodeGenerator->generateSet();
        $hashedRecoveryCodes = $this->recoveryCodeGenerator->hashCodes($plainRecoveryCodes);

        $user->enableTotp($encryptedSecret, $hashedRecoveryCodes, $matchedSlice, $pendingConfig);
        $this->userRepository->save($user);

        $this->mfaSessionState->clearPendingTotpSecret();
        $this->mfaSessionState->markVerified($user->getId());
        $this->mfaSessionState->flashRecoveryCodes($plainRecoveryCodes);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::MfaTotpEnabled,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'recovery_codes_count' => count($plainRecoveryCodes),
                'totp_algorithm' => $pendingConfig->algorithm->value,
                'totp_digits' => $pendingConfig->digits,
                'totp_period' => $pendingConfig->period,
            ],
        );

        $this->addFlash('success', 'Authenticator-App wurde aktiviert. Bitte sichern Sie jetzt Ihre 8 Wiederherstellungscodes.');

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/recovery-codes/regenerate', name: 'identity_security_recovery_codes_regenerate', methods: ['POST'])]
    public function regenerateRecoveryCodes(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_recovery_codes_regenerate', $request->request->getString('_token'));

        if (!$user->isTotpEnabled()) {
            $this->addFlash('error', 'Wiederherstellungscodes sind nur verfuegbar, wenn die Authenticator-App aktiv ist.');

            return $this->redirectToRoute('identity_security_index');
        }

        $currentPassword = $request->request->getString('current_password');
        if (!$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
            $this->addFlash('error', 'Das eingegebene aktuelle Passwort ist nicht korrekt.');

            return $this->redirectToRoute('identity_security_index');
        }

        $plainRecoveryCodes = $this->recoveryCodeGenerator->generateSet();
        $hashedRecoveryCodes = $this->recoveryCodeGenerator->hashCodes($plainRecoveryCodes);

        $user->replaceRecoveryCodeHashes($hashedRecoveryCodes);
        $this->userRepository->save($user);

        $this->mfaSessionState->flashRecoveryCodes($plainRecoveryCodes);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::MfaRecoveryCodesRegenerated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'recovery_codes_count' => count($plainRecoveryCodes),
            ],
        );

        $this->addFlash('success', 'Neue Wiederherstellungscodes wurden erzeugt. Bisherige Codes sind ungueltig.');

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/totp/disable', name: 'identity_security_totp_disable', methods: ['POST'])]
    public function disableTotp(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_totp_disable', $request->request->getString('_token'));

        $passkeyCount = $this->passkeyRepository->countByUserId($user->getId());
        if (!$this->mfaEnforcementPolicy->canDisableTotp($user->highestRole(), $passkeyCount)) {
            throw new AccessDeniedHttpException('Fuer Ihre Rolle muss mindestens eine MFA-Methode (Authenticator-App oder Passkey) aktiv bleiben.');
        }

        if (!$user->isTotpEnabled()) {
            $this->addFlash('error', 'Die Authenticator-App ist nicht aktiviert.');

            return $this->redirectToRoute('identity_security_index');
        }

        $currentPassword = $request->request->getString('current_password');
        if (!$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
            $this->addFlash('error', 'Das eingegebene aktuelle Passwort ist nicht korrekt.');

            return $this->redirectToRoute('identity_security_index');
        }

        $user->disableTotp();
        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::MfaTotpDisabled,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'remaining_passkeys' => $passkeyCount,
            ],
        );

        $this->addFlash('success', 'Authenticator-App wurde deaktiviert.');

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/passkeys/options', name: 'identity_security_passkeys_options', methods: ['POST'])]
    public function passkeyRegistrationOptions(Request $request): JsonResponse
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidHeaderCsrf($request, self::PASSKEY_CSRF_TOKEN_ID);

        $existing = $this->passkeyRepository->findByUserId($user->getId());
        $isInitialMandatoryMfaSetup = $this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole())
            && !$user->isTotpEnabled()
            && $existing === [];

        if (!$isInitialMandatoryMfaSetup) {
            $rawBody = trim($request->getContent());
            $payload = $rawBody !== '' ? $this->decodeJsonBody($request) : [];
            $currentPassword = is_string($payload['current_password'] ?? null) ? $payload['current_password'] : null;
            $stepUpProof = is_string($payload['step_up_proof'] ?? null) ? $payload['step_up_proof'] : null;

            if (!$this->isCredentialMutationReauthenticated($user, $currentPassword, $stepUpProof)) {
                return new JsonResponse(
                    ['error' => 'Bitte bestaetigen Sie Ihre Identitaet mit Ihrem aktuellen Passwort, bevor Sie einen neuen Passkey registrieren.'],
                    Response::HTTP_FORBIDDEN,
                );
            }
        }

        if ($request->hasSession()) {
            $request->getSession()->set(self::PASSKEY_REG_REAUTH_SESSION_KEY, [
                'user_id' => $user->getIdString(),
                'expires_at' => $this->clock->now()->getTimestamp() + self::PASSKEY_REG_REAUTH_TTL_SECONDS,
            ]);
        }

        $options = $this->passkeyService->createRegistrationOptions($user, $existing, $request);

        return new JsonResponse($options, Response::HTTP_OK);
    }

    #[Route('/account/security/passkeys/verify', name: 'identity_security_passkeys_verify', methods: ['POST'])]
    public function passkeyRegistrationVerify(Request $request): JsonResponse
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidHeaderCsrf($request, self::PASSKEY_CSRF_TOKEN_ID);

        $existingCount = $this->passkeyRepository->countByUserId($user->getId());
        $isInitialMandatoryMfaSetup = $this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole())
            && !$user->isTotpEnabled()
            && $existingCount === 0;

        if (!$this->consumePasskeyRegistrationReauth($user, $request) && !$isInitialMandatoryMfaSetup) {
            return new JsonResponse(
                ['error' => 'Die Passkey-Registrierung ist abgelaufen oder nicht bestaetigt. Bitte starten Sie den Vorgang erneut.'],
                Response::HTTP_FORBIDDEN,
            );
        }

        $payload = $this->decodeJsonBody($request);
        $label = is_string($payload['label'] ?? null) ? $payload['label'] : 'Passkey';
        $credential = $payload['credential'] ?? null;

        if (!is_array($credential)) {
            return new JsonResponse(['error' => 'Fehlende Passkey-Daten.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $credentialJson = json_encode($credential, JSON_THROW_ON_ERROR);
            $passkey = $this->passkeyService->verifyAndStoreRegistration($user, $credentialJson, $label, $request);
        } catch (PasskeyVerificationException|\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse([
            'id' => $passkey->getId(),
            'label' => $passkey->getLabel(),
            'createdAt' => $passkey->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'redirect' => $this->generateUrl('identity_security_index'),
        ], Response::HTTP_CREATED);
    }

    #[Route('/account/security/passkeys/{id}/delete', name: 'identity_security_passkeys_delete', methods: ['POST'])]
    public function deletePasskey(string $id, Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_passkey_delete_'.$id, $request->request->getString('_token'));

        $currentPassword = $request->request->getString('current_password');
        $stepUpProof = $request->request->getString('step_up_proof');
        if (!$this->isCredentialMutationReauthenticated($user, $currentPassword, $stepUpProof)) {
            $this->addFlash('error', 'Das eingegebene aktuelle Passwort ist nicht korrekt. Der Passkey wurde nicht entfernt.');

            return $this->redirectToRoute('identity_security_index');
        }

        $passkey = $this->passkeyRepository->findById($id);
        if ($passkey === null || !$passkey->getUserId()->equals($user->getId())) {
            throw new NotFoundHttpException('Passkey wurde nicht gefunden.');
        }

        $currentCount = $this->passkeyRepository->countByUserId($user->getId());
        $remainingAfterDelete = max(0, $currentCount - 1);

        if (!$this->mfaEnforcementPolicy->canDeletePasskey($user->highestRole(), $user->isTotpEnabled(), $remainingAfterDelete)) {
            throw new AccessDeniedHttpException('Der letzte Passkey kann nicht geloescht werden, solange keine Authenticator-App aktiv ist.');
        }

        $label = $passkey->getLabel();
        $passkeyId = $passkey->getId();
        $this->passkeyRepository->delete($passkey);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::PasskeyDeleted,
            targetType: 'user_passkey',
            targetId: $passkeyId,
            metadata: [
                'user_id' => $user->getIdString(),
                'label' => $label,
            ],
        );

        $this->addFlash('success', sprintf('Passkey "%s" wurde entfernt.', $label));

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/password', name: 'identity_security_password_change', methods: ['POST'])]
    public function changePassword(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_password_change', $request->request->getString('_token'));

        try {
            $this->changeOwnPasswordHandler->handle(new ChangeOwnPasswordCommand(
                user: $user,
                currentPassword: $request->request->getString('current_password'),
                newPassword: $request->request->getString('new_password'),
                confirmNewPassword: $request->request->getString('confirm_new_password'),
            ));

            $this->refreshSecuritySession($user, $request);
            $this->addFlash('success', 'Ihr Passwort wurde erfolgreich geaendert.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/email', name: 'identity_security_email_change', methods: ['POST'])]
    public function changeEmail(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_email_change', $request->request->getString('_token'));

        try {
            $pendingEmail = $this->changeOwnEmailHandler->handle(new ChangeOwnEmailCommand(
                user: $user,
                currentPassword: $request->request->getString('current_password'),
                newEmail: $request->request->getString('new_email'),
                confirmUrlBuilder: fn (string $rawToken): string => $this->generateUrl(
                    'identity_email_confirm',
                    ['token' => $rawToken],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                ),
            ));

            $this->addFlash(
                'success',
                sprintf(
                    'Ein Bestaetigungslink wurde an "%s" gesendet (gueltig 24 Stunden). Ihre bisherige Anmelde-Adresse "%s" bleibt bis zur Bestaetigung unveraendert aktiv.',
                    $pendingEmail,
                    $user->getEmail(),
                ),
            );
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/email/resend', name: 'identity_security_email_change_resend', methods: ['POST'])]
    public function resendEmailChange(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_email_change_resend', $request->request->getString('_token'));

        try {
            $pendingEmail = $this->changeOwnEmailHandler->resend(
                user: $user,
                confirmUrlBuilder: fn (string $rawToken): string => $this->generateUrl(
                    'identity_email_confirm',
                    ['token' => $rawToken],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                ),
            );

            $this->addFlash(
                'success',
                sprintf(
                    'Ein neuer Bestaetigungslink wurde an "%s" gesendet (gueltig 24 Stunden). Vorherige Links sind nicht mehr gueltig.',
                    $pendingEmail,
                ),
            );
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/email/cancel', name: 'identity_security_email_change_cancel', methods: ['POST'])]
    public function cancelEmailChange(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_email_change_cancel', $request->request->getString('_token'));

        if ($this->changeOwnEmailHandler->cancel($user)) {
            $this->addFlash('success', 'Die ausstehende E-Mail-Aenderung wurde abgebrochen.');
        } else {
            $this->addFlash('error', 'Es liegt aktuell keine ausstehende E-Mail-Aenderung vor.');
        }

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/email-confirm/{token}', name: 'identity_email_confirm', methods: ['GET'])]
    public function confirmEmailPage(string $token): Response
    {
        $pendingUser = $this->changeOwnEmailHandler->findValidPendingUser($token);
        $currentUser = $this->getUser();

        $response = $this->render('identity/confirm_email.html.twig', [
            'tokenValid' => $pendingUser !== null,
            'token' => $token,
            'pendingEmail' => $pendingUser?->getPendingEmail(),
            'currentEmail' => $pendingUser?->getEmail(),
            'expiresAt' => $pendingUser?->getPendingEmailExpiresAt(),
            'isFictionalUpgrade' => $pendingUser?->isFictionalEmail() ?? false,
            'isLoggedIn' => $currentUser instanceof UserEntity,
            'errorMessage' => null,
        ]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    #[Route('/account/email-confirm/{token}', name: 'identity_email_confirm_submit', methods: ['POST'])]
    public function confirmEmailSubmit(string $token, Request $request): Response
    {
        $currentUser = $this->getUser();

        if (!$this->isCsrfTokenValid('identity_email_confirm', $request->request->getString('_token'))) {
            $pendingUser = $this->changeOwnEmailHandler->findValidPendingUser($token);

            $response = $this->render('identity/confirm_email.html.twig', [
                'tokenValid' => $pendingUser !== null,
                'token' => $token,
                'pendingEmail' => $pendingUser?->getPendingEmail(),
                'currentEmail' => $pendingUser?->getEmail(),
                'expiresAt' => $pendingUser?->getPendingEmailExpiresAt(),
                'isFictionalUpgrade' => $pendingUser?->isFictionalEmail() ?? false,
                'isLoggedIn' => $currentUser instanceof UserEntity,
                'errorMessage' => 'Sicherheitspruefung (CSRF) fehlgeschlagen. Bitte laden Sie die Seite neu und bestaetigen Sie erneut.',
            ], new Response('', Response::HTTP_BAD_REQUEST));
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        }

        try {
            $confirmedUser = $this->changeOwnEmailHandler->confirm($token);
        } catch (\InvalidArgumentException $exception) {
            $response = $this->render('identity/confirm_email.html.twig', [
                'tokenValid' => false,
                'token' => $token,
                'pendingEmail' => null,
                'currentEmail' => null,
                'expiresAt' => null,
                'isFictionalUpgrade' => false,
                'isLoggedIn' => $currentUser instanceof UserEntity,
                'errorMessage' => $exception->getMessage(),
            ]);
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        }

        if ($currentUser instanceof UserEntity && $currentUser->getId()->equals($confirmedUser->getId())) {
            $this->refreshSecuritySession($confirmedUser, $request);
            $this->addFlash(
                'success',
                sprintf(
                    'Ihre neue E-Mail-Adresse "%s" wurde bestaetigt und ist ab sofort als Anmeldename aktiv.',
                    $confirmedUser->getEmail(),
                ),
            );

            return $this->redirectToRoute('identity_security_index');
        }

        $this->addFlash(
            'success',
            sprintf(
                'Die E-Mail-Adresse "%s" wurde erfolgreich bestaetigt. Sie koennen sich ab sofort damit anmelden.',
                $confirmedUser->getEmail(),
            ),
        );

        return $this->redirectToRoute('app_login');
    }

    #[Route('/account/security/kiosk-pin', name: 'identity_security_kiosk_pin_save', methods: ['POST'])]
    public function saveKioskPin(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_kiosk_pin_save', $request->request->getString('_token'));

        if ($user->hasKioskPin()) {
            $currentPassword = $request->request->getString('current_password');
            $stepUpProof = $request->request->getString('step_up_proof');
            if (!$this->isCredentialMutationReauthenticated($user, $currentPassword, $stepUpProof)) {
                $this->addFlash('error', 'Das eingegebene aktuelle Passwort ist nicht korrekt. Die bestehende Kiosk-PIN wurde nicht geaendert.');

                return $this->redirectToRoute('identity_security_index');
            }
        }

        $pin = $request->request->getString('kiosk_pin');
        $pinConfirm = $request->request->getString('kiosk_pin_confirm');

        try {
            $this->kioskPinPolicy->validate($pin);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('identity_security_index');
        }

        if ($pin !== $pinConfirm) {
            $this->addFlash('error', 'Die beiden Kiosk-PIN-Eingaben stimmen nicht ueberein.');

            return $this->redirectToRoute('identity_security_index');
        }

        $now = $this->clock->now();
        $user->setKioskPinHash(password_hash($pin, \PASSWORD_DEFAULT), $now);
        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::KioskPinConfigured,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: ['source' => 'account_security'],
        );

        $this->addFlash('success', 'Ihre Kiosk-PIN wurde gespeichert.');

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/kiosk-pin/delete', name: 'identity_security_kiosk_pin_delete', methods: ['POST'])]
    public function deleteKioskPin(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_kiosk_pin_delete', $request->request->getString('_token'));

        $user->clearKioskPin();
        $this->userRepository->save($user);
        $revokedCount = $this->kioskEnrollmentRepository->deleteAllForUser($user->getId());

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::KioskPinRemoved,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: ['revoked_enrollments' => $revokedCount],
        );

        $this->addFlash('success', 'Ihre Kiosk-PIN wurde geloescht und alle gemerkten Kiosk-Geraete wurden widerrufen.');

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/avatar', name: 'identity_security_avatar_upload', methods: ['POST'])]
    public function uploadAvatar(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_avatar_upload', $request->request->getString('_token'));

        $uploadedFile = $request->files->get('avatar');
        if (!$uploadedFile instanceof UploadedFile) {
            $this->addFlash('error', 'Bitte waehlen Sie eine Bilddatei (JPEG, PNG, GIF, WebP, BMP, AVIF, ICO oder SVG) aus.');

            return $this->redirectToRoute('identity_security_index');
        }

        try {
            $newFilename = $this->avatarStorage->store($user->getId(), $uploadedFile, $user->getAvatarFilename());
            $user->setAvatarFilename($newFilename);
            $this->userRepository->save($user);

            $this->auditLogger->record(
                actor: $user,
                action: SecurityAuditAction::AvatarUpdated,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: ['source' => 'self_service'],
            );

            $this->addFlash('success', 'Ihr Profilbild wurde aktualisiert.');
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/avatar/delete', name: 'identity_security_avatar_delete', methods: ['POST'])]
    public function deleteAvatar(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_avatar_delete', $request->request->getString('_token'));

        if ($user->hasAvatar()) {
            $previousFilename = $user->getAvatarFilename();
            $user->setAvatarFilename(null);
            $this->userRepository->save($user);
            $this->avatarStorage->delete($previousFilename);
            $this->avatarStorage->deleteAllForUser($user->getId());

            $this->auditLogger->record(
                actor: $user,
                action: SecurityAuditAction::AvatarDeleted,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: ['source' => 'self_service'],
            );

            $this->addFlash('success', 'Ihr Profilbild wurde entfernt.');
        }

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/mail-preferences', name: 'identity_security_mail_preferences', methods: ['POST'])]
    public function updateMailPreferences(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_mail_preferences', $request->request->getString('_token'));

        $existingPreferences = $user->getMailPreferences();
        $receiveSupportTicketEmails = $user->isSystemAdmin()
            ? $request->request->getBoolean('receive_support_ticket_emails')
            : $existingPreferences->receiveSupportTicketEmails;

        $preferences = new UserMailPreferences(
            receiveNotificationEmails: $request->request->getBoolean('receive_notification_emails'),
            receiveRequestDecisionEmails: $request->request->getBoolean('receive_request_decision_emails'),
            receiveOwnScheduleChangeEmails: $request->request->getBoolean('receive_own_schedule_change_emails'),
            receiveSchedulePublishEmail: $request->request->getBoolean('receive_schedule_publish_email'),
            receiveSupportTicketEmails: $receiveSupportTicketEmails,
        );

        $user->setMailPreferences($preferences);

        if ($user->isSystemAdmin()) {
            $user->setReceiveAdminFacilityNotifications(
                $request->request->getBoolean('receive_admin_facility_notifications'),
            );
        }

        $this->userRepository->save($user);
        $this->refreshSecuritySession($user, $request);

        $auditMetadata = $preferences->toArray();
        if ($user->isSystemAdmin()) {
            $auditMetadata['receive_admin_facility_notifications'] = $user->receivesAdminFacilityNotifications();
        }

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::MailPreferencesUpdated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: $auditMetadata,
        );

        $this->addFlash('success', 'Ihre persoenlichen Benachrichtigungs-Einstellungen wurden gespeichert.');

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/start-page', name: 'identity_security_start_page_save', methods: ['POST'])]
    public function updateStartPage(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_start_page_save', $request->request->getString('_token'));

        $rawPreference = trim($request->request->getString('preferred_start_page', StartPagePreference::RoleDefault->value));
        $preference = StartPagePreference::tryFrom($rawPreference);
        if ($preference === null || !$this->startPageResolver->isPreferenceAllowed($user, $preference)) {
            $this->addFlash('error', 'Die gewaehlte Startseite ist fuer Ihr Benutzerkonto derzeit nicht zulaessig.');

            return $this->redirectToRoute('identity_security_index');
        }

        $user->setPreferredStartPage($preference);
        $this->userRepository->save($user);
        $this->refreshSecuritySession($user, $request);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::StartPagePreferenceUpdated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'preferred_start_page' => $preference->value,
            ],
        );

        $this->addFlash('success', sprintf('Ihre Startseite nach dem Login wurde auf "%s" gespeichert.', $preference->label()));

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/theme', name: 'identity_security_theme_save', methods: ['POST'])]
    public function updateTheme(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $wantsJson = $this->wantsJsonResponse($request);

        $csrfToken = $request->request->getString('_token');
        if ($csrfToken === '') {
            $csrfToken = (string) $request->headers->get('X-CSRF-Token', '');
        }

        if ($csrfToken === '' || !$this->isCsrfTokenValid('identity_security_theme_save', $csrfToken)) {
            if ($wantsJson) {
                return new JsonResponse(
                    ['error' => 'Ungueltiges CSRF-Token.'],
                    Response::HTTP_FORBIDDEN,
                    ['Cache-Control' => 'no-store, private'],
                );
            }

            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }

        $rawTheme = null;
        if ($request->getContentTypeFormat() === 'json') {
            $payload = $this->decodeJsonBody($request);
            if (is_string($payload['theme'] ?? null)) {
                $rawTheme = $payload['theme'];
            }
        } else {
            $rawTheme = $request->request->getString('theme');
        }

        $preference = ThemePreference::tryFromInput($rawTheme);
        if ($preference === null) {
            if ($wantsJson) {
                return new JsonResponse(
                    ['error' => 'Ungueltiger Design-Modus. Erlaubt sind system, light oder dark.'],
                    Response::HTTP_BAD_REQUEST,
                    ['Cache-Control' => 'no-store, private'],
                );
            }

            throw new BadRequestHttpException('Ungueltiger Design-Modus.');
        }

        $user->setThemePreference($preference);
        $this->userRepository->save($user);

        $token = $this->tokenStorage->getToken();
        if ($token !== null) {
            $token->setUser($user);
            $this->tokenStorage->setToken($token);
        }

        $cookie = Cookie::create(ThemePreference::COOKIE_NAME)
            ->withValue($preference->value)
            ->withExpires($this->clock->now()->getTimestamp() + ThemePreference::COOKIE_MAX_AGE_SECONDS)
            ->withPath('/')
            ->withSecure($request->isSecure())
            ->withHttpOnly(false)
            ->withSameSite(Cookie::SAMESITE_LAX);

        if ($wantsJson) {
            $response = new JsonResponse(
                [
                    'theme' => $preference->value,
                    'label' => $preference->label(),
                    'settingsLabel' => $preference->settingsLabel(),
                ],
                Response::HTTP_OK,
                ['Cache-Control' => 'no-store, private'],
            );
            $response->headers->setCookie($cookie);

            return $response;
        }

        $this->addFlash('success', sprintf('Ihr Erscheinungsbild wurde auf "%s" gespeichert.', $preference->settingsLabel()));
        $response = $this->redirectToRoute('identity_security_index');
        $response->headers->setCookie($cookie);

        return $response;
    }

    #[Route('/account/security/work-location-preferences', name: 'identity_security_work_location_preferences', methods: ['POST'])]
    public function updateWorkLocationPreferences(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_work_location_preferences', $request->request->getString('_token'));

        $context = $this->resolveWorkLocationContext($user);
        if (!$context['remoteWorkAllowed']) {
            $this->addFlash('error', 'Homeoffice / Telearbeit ist fuer Ihr Mitarbeiterprofil noch nicht freigeschaltet.');

            return $this->redirectToRoute('identity_security_index');
        }

        $rawLocation = trim($request->request->getString('preferred_work_location', WorkLocation::OnSite->value));
        $workLocation = WorkLocation::tryFrom($rawLocation);
        if ($workLocation === null) {
            $this->addFlash('error', 'Ungueltiger Standard-Arbeitsort.');

            return $this->redirectToRoute('identity_security_index');
        }

        $kioskAllowRemoteToggle = $request->request->getBoolean('kiosk_allow_remote_toggle', false);

        $user->setPreferredWorkLocation($workLocation);
        $user->setKioskAllowRemoteToggle($kioskAllowRemoteToggle);
        $this->userRepository->save($user);
        $this->refreshSecuritySession($user, $request);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::WorkLocationPreferencesUpdated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'preferred_work_location' => $workLocation->value,
                'kiosk_allow_remote_toggle' => $kioskAllowRemoteToggle,
            ],
        );

        $this->addFlash('success', sprintf('Ihre Arbeitsort-Voreinstellung wurde auf "%s" gespeichert.', $workLocation->label()));

        return $this->redirectToRoute('identity_security_index');
    }

    #[Route('/account/security/session-timeout', name: 'identity_security_session_timeout_save', methods: ['POST'])]
    public function updateSessionTimeout(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidCsrfToken('identity_security_session_timeout', $request->request->getString('_token'));

        $idleSettings = $this->systemSecuritySettingsRepository->get()->getIdleTimeoutSettings();

        $rawTimeout = trim($request->request->getString('idle_timeout_seconds'));
        $rawWarning = trim($request->request->getString('idle_warning_seconds'));

        try {
            $parsedTimeout = $this->parseOptionalIntField($rawTimeout, 'Persoenlicher Idle-Timeout');
            $parsedWarning = $this->parseOptionalIntField($rawWarning, 'Vorwarnzeit');

            $validatedTimeout = IdleTimeoutPolicy::assertValidUserTimeoutPreference($parsedTimeout, $idleSettings);
            $validatedWarning = IdleTimeoutPolicy::assertValidUserWarningPreference($parsedWarning);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('identity_security_index');
        }

        $user->setIdleTimeoutPreferences($validatedTimeout, $validatedWarning);
        $this->userRepository->save($user);
        $this->refreshSecuritySession($user, $request);

        $effectiveTimeout = IdleTimeoutPolicy::resolveEffectiveNormalTimeout($validatedTimeout, $idleSettings);
        $effectiveWarning = IdleTimeoutPolicy::resolveEffectiveWarning($validatedWarning, $effectiveTimeout, $idleSettings);

        if ($request->hasSession()) {
            $request->getSession()->set(
                IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT,
                $this->idleTimeoutClock->nowTimestamp() + $effectiveTimeout,
            );
        }

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::IdleTimeoutPreferencesUpdated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'idle_timeout_seconds' => $validatedTimeout,
                'idle_warning_seconds' => $validatedWarning,
                'effective_timeout_seconds' => $effectiveTimeout,
                'effective_warning_seconds' => $effectiveWarning,
            ],
        );

        $this->addFlash(
            'success',
            sprintf(
                'Ihre automatische Abmeldung wurde gespeichert (effektiv: %d Sekunden, Vorwarnung: %d Sekunden vor Ablauf).',
                $effectiveTimeout,
                $effectiveWarning,
            ),
        );

        return $this->redirectToRoute('identity_security_index');
    }

    private function parseOptionalIntField(string $rawValue, string $label): ?int
    {
        if ($rawValue === '') {
            return null;
        }

        if (preg_match('/^-?\d+$/', $rawValue) !== 1) {
            throw new \InvalidArgumentException(sprintf('Bitte geben Sie fuer "%s" eine gueltige Ganzzahl in Sekunden ein oder lassen Sie das Feld leer.', $label));
        }

        return (int) $rawValue;
    }

    /**
     * @return array{facilityId: ?string, timeTrackingEnabled: bool, hasLinkedStaff: bool, remoteWorkAllowed: bool}
     */
    private function resolveWorkLocationContext(UserEntity $user): array
    {
        $facilityId = $user->getFacilityId();
        $linkedStaffId = $user->getLinkedStaffId();
        if ($facilityId === null || $linkedStaffId === null) {
            return [
                'facilityId' => $facilityId?->toString(),
                'timeTrackingEnabled' => false,
                'hasLinkedStaff' => $linkedStaffId !== null,
                'remoteWorkAllowed' => false,
            ];
        }

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return [
                'facilityId' => $facilityId->toString(),
                'timeTrackingEnabled' => false,
                'hasLinkedStaff' => true,
                'remoteWorkAllowed' => false,
            ];
        }

        $currentYear = (int) $this->clock->today()->format('Y');
        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null && $currentYear !== $facility->planningYear) {
            $snapshot = $this->workspaceRepository->load($facility->id, $currentYear);
        }

        $remoteWorkAllowed = false;
        if ($snapshot !== null) {
            foreach ($snapshot->staffMembers as $member) {
                if ($member->id->equals($linkedStaffId)) {
                    $remoteWorkAllowed = $member->remoteWorkAllowed;
                    break;
                }
            }
        }

        return [
            'facilityId' => $facility->id->toString(),
            'timeTrackingEnabled' => $facility->timeTrackingEnabled,
            'hasLinkedStaff' => true,
            'remoteWorkAllowed' => $remoteWorkAllowed,
        ];
    }

    private function isUserEmailFictional(UserEntity $user): bool
    {
        if ($user->isFictionalEmail()) {
            return true;
        }

        $carrierId = $user->carrierId();
        if ($carrierId === null && $user->getFacilityId() !== null) {
            $carrierId = $this->facilityDirectory->findSummaryById($user->getFacilityId())?->carrierId;
        }

        $carrierSummary = $carrierId !== null
            ? $this->carrierDirectory->findById($carrierId)
            : null;

        return $this->fictionalEmailChecker->isFictionalOrNonRoutable(
            email: $user->getEmail(),
            carrierShortCode: $carrierSummary?->shortCode,
            carrierLoginDomainSuffix: $carrierSummary?->loginDomainSuffix,
        );
    }

    private function refreshSecuritySession(UserEntity $user, Request $request): void
    {
        $token = $this->tokenStorage->getToken();
        if ($token !== null) {
            $token->setUser($user);
            $this->tokenStorage->setToken($token);
        }

        if ($request->hasSession()) {
            $request->getSession()->migrate(true);
        }
    }

    private function isCredentialMutationReauthenticated(
        UserEntity $user,
        ?string $currentPassword,
        ?string $stepUpProof = null,
    ): bool {
        if ($currentPassword !== null && $currentPassword !== '' && $this->passwordHasher->isPasswordValid($user, $currentPassword)) {
            return true;
        }

        return $stepUpProof !== null
        && trim($stepUpProof) !== ''
        && $this->stepUpProofStore?->consumeValidActionProof(
            $user->getId(),
            self::CREDENTIAL_MUTATION_STEP_UP_ACTION,
            $stepUpProof,
        ) === true;
    }

    private function consumePasskeyRegistrationReauth(UserEntity $user, Request $request): bool
    {
        if (!$request->hasSession()) {
            return false;
        }

        $raw = $request->getSession()->remove(self::PASSKEY_REG_REAUTH_SESSION_KEY);
        if (!is_array($raw)) {
            return false;
        }

        $storedUserId = $raw['user_id'] ?? null;
        $expiresAt = $raw['expires_at'] ?? null;
        if (!is_string($storedUserId) || !is_int($expiresAt)) {
            return false;
        }

        if ($expiresAt < $this->clock->now()->getTimestamp()) {
            return false;
        }

        return hash_equals($storedUserId, $user->getIdString());
    }

    private function requireAuthenticatedUser(): UserEntity
    {
        $user = $this->getUser();
        if (!$user instanceof UserEntity) {
            throw new AccessDeniedHttpException('Anmeldung erforderlich.');
        }

        return $user;
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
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

    private function wantsJsonResponse(Request $request): bool
    {
        $accept = strtolower((string) $request->headers->get('Accept', ''));
        $requestedWith = strtolower((string) $request->headers->get('X-Requested-With', ''));

        return str_contains($accept, 'application/json')
            || $requestedWith === 'xmlhttprequest'
            || $request->getContentTypeFormat() === 'json';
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
}
