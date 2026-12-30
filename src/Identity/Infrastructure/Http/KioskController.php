<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\IdleTimeoutClockInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\Permission;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Kiosk\KioskPinRateLimiterInterface;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Security\AuthRateLimiterInterface;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\Kiosk\KioskCardItem;
use App\Identity\Domain\Kiosk\KioskCardSorter;
use App\Identity\Domain\Kiosk\KioskPinPolicy;
use App\Identity\Domain\Kiosk\KioskRetentionPolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\KioskDeviceEnrollmentEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\Identity\Infrastructure\Security\KioskSessionRestrictionSubscriber;
use App\Identity\Infrastructure\Security\LoginRateLimitSubscriber;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\UserId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class KioskController extends AbstractController
{
    private const string KIOSK_SESSION_REFRESHED_NOTICE = 'Die Kiosk-Sitzung ist abgelaufen und wurde automatisch aktualisiert. Bitte melden Sie sich erneut an.';

    public function __construct(
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly CarrierDirectoryInterface $carrierDirectory,
        private readonly UserRepositoryInterface $userRepository,
        private readonly KioskDeviceEnrollmentRepositoryInterface $enrollmentRepository,
        private readonly KioskPinRateLimiterInterface $pinRateLimiter,
        private readonly AuthRateLimiterInterface $authRateLimiter,
        private readonly KioskDeviceCookieManager $cookieManager,
        private readonly AvatarStorageService $avatarStorage,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly Security $security,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SecurityAuditLogger $auditLogger,
        private readonly ClockInterface $clock,
        private readonly IdGeneratorInterface $idGenerator,
        private readonly IdleTimeoutClockInterface $idleTimeoutClock,
        private readonly SystemIdleTimeoutSettingsProviderInterface $idleTimeoutSettingsProvider,
        private readonly KioskPinPolicy $pinPolicy = new KioskPinPolicy(),
        private readonly KioskRetentionPolicy $retentionPolicy = new KioskRetentionPolicy(),
        private readonly KioskCardSorter $cardSorter = new KioskCardSorter(),
        private readonly AccountLifecyclePolicy $lifecyclePolicy = new AccountLifecyclePolicy(),
    ) {
    }

    private const string KIOSK_ENTRY_RATE_LIMIT_BUCKET = 'kiosk_entry_code';
    private const int MAX_KIOSK_CODE_ATTEMPTS_PER_IP = 10;

    #[Route('/kiosk', name: 'app_kiosk_entry', methods: ['GET', 'POST'])]
    public function entry(Request $request): Response
    {
        $now = $this->clock->now();
        $enrolledFacilities = $this->resolveEnrolledActiveFacilities($request, $now);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('kiosk_entry_code', $request->request->getString('_token'))) {
                $this->addFlash('warning', self::KIOSK_SESSION_REFRESHED_NOTICE);

                return $this->redirectToRoute('app_kiosk_entry', [], Response::HTTP_SEE_OTHER);
            }

            $clientIp = $request->getClientIp() ?? 'unknown';
            $rateStatus = $this->authRateLimiter->checkIpAction(
                self::KIOSK_ENTRY_RATE_LIMIT_BUCKET,
                $clientIp,
                self::MAX_KIOSK_CODE_ATTEMPTS_PER_IP,
            );
            $enteredCode = strtolower(trim($request->request->getString('kiosk_code')));

            if (!$rateStatus->allowed) {
                return $this->render(
                    'identity/kiosk_entry.html.twig',
                    [
                        'enrolledFacilities' => $enrolledFacilities,
                        'enteredCode' => $enteredCode,
                        'errorMessage' => 'Zu viele fehlgeschlagene Versuche. Bitte warten Sie einen Moment und versuchen Sie es erneut.',
                    ],
                    new Response('', Response::HTTP_TOO_MANY_REQUESTS, [
                        'Retry-After' => (string) $rateStatus->retryAfterSeconds,
                    ]),
                );
            }

            if ($enteredCode !== '') {
                $matched = $this->facilityDirectory->findByKioskCode($enteredCode);
                if ($matched !== null && $matched->timeTrackingEnabled) {
                    $this->authRateLimiter->resetIpAction(self::KIOSK_ENTRY_RATE_LIMIT_BUCKET, $clientIp);

                    return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $matched->id->toString()]);
                }
            }

            $afterFailure = $this->authRateLimiter->recordIpActionFailure(
                self::KIOSK_ENTRY_RATE_LIMIT_BUCKET,
                $clientIp,
                self::MAX_KIOSK_CODE_ATTEMPTS_PER_IP,
            );
            if (!$afterFailure->allowed) {
                return $this->render(
                    'identity/kiosk_entry.html.twig',
                    [
                        'enrolledFacilities' => $enrolledFacilities,
                        'enteredCode' => $enteredCode,
                        'errorMessage' => 'Zu viele fehlgeschlagene Versuche. Bitte warten Sie einen Moment und versuchen Sie es erneut.',
                    ],
                    new Response('', Response::HTTP_TOO_MANY_REQUESTS, [
                        'Retry-After' => (string) $afterFailure->retryAfterSeconds,
                    ]),
                );
            }

            return $this->render('identity/kiosk_entry.html.twig', [
                'enrolledFacilities' => $enrolledFacilities,
                'enteredCode' => $enteredCode,
                'errorMessage' => 'Kein aktiver Stempeluhr-Kiosk fuer diesen Code gefunden. Bitte pruefen Sie den Code bei Ihrer Einrichtungsleitung.',
            ]);
        }

        if (count($enrolledFacilities) === 1) {
            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $enrolledFacilities[0]->id->toString()]);
        }

        if ($enrolledFacilities === []) {
            $user = $this->getUser();
            if ($user instanceof UserEntity && $user->getFacilityId() !== null) {
                $userFacility = $this->facilityDirectory->findSummaryById($user->getFacilityId());
                if ($userFacility !== null && $userFacility->timeTrackingEnabled) {
                    return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $userFacility->id->toString()]);
                }
            }
        }

        return $this->render('identity/kiosk_entry.html.twig', [
            'enrolledFacilities' => $enrolledFacilities,
            'enteredCode' => '',
            'errorMessage' => null,
        ]);
    }

    #[Route('/kiosk/{facilityId}/manifest.webmanifest', name: 'app_kiosk_manifest', methods: ['GET'], stateless: true)]
    public function manifest(string $facilityId): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        if (!$facility->timeTrackingEnabled) {
            throw new NotFoundHttpException('Kiosk-Manifest nicht verfuegbar.');
        }

        $startUrl = $this->generateUrl('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        $payload = [
            'id' => $startUrl,
            'name' => sprintf('Stempeluhr - %s', $facility->name),
            'short_name' => 'Stempeluhr',
            'description' => 'Einrichtungs-Kiosk fuer die Live-Stempeluhr',
            'start_url' => $startUrl,
            'scope' => $startUrl,
            'display' => 'standalone',
            'background_color' => '#f4f6f8',
            'theme_color' => '#2b5b84',
            'icons' => [
                [
                    'src' => '/brand-icons/kiosk-android-chrome-192x192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/brand-icons/kiosk-android-chrome-512x512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any maskable',
                ],
            ],
        ];

        $json = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return new Response($json, Response::HTTP_OK, [
            'Content-Type' => 'application/manifest+json; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }

    #[Route('/kiosk/{facilityId}/sw.js', name: 'app_kiosk_service_worker', methods: ['GET'], stateless: true)]
    public function serviceWorker(string $facilityId): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        if (!$facility->timeTrackingEnabled) {
            throw new NotFoundHttpException('Kiosk Service Worker nicht verfuegbar.');
        }

        $scopeUrl = $this->generateUrl('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        $script = <<<'JS'
self.addEventListener('install', () => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
  if (event.request.mode !== 'navigate' || event.request.method !== 'GET') {
    return;
  }

  event.respondWith(
    fetch(event.request).catch(() => new Response(
      '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>Keine Verbindung - Stempeluhr-Kiosk</title></head><body><main><h1>Keine Serververbindung</h1><p>Der Stempeluhr-Kiosk benoetigt eine aktive Verbindung zum Server. Aus Datenschutz- und Sicherheitsgruenden werden keine Anmelde- oder Stempeldaten lokal zwischengespeichert.</p><p>Bitte pruefen Sie das Netzwerk und laden Sie die Seite neu.</p></main></body></html>',
      {
        status: 503,
        headers: {
          'Content-Type': 'text/html; charset=utf-8',
          'Cache-Control': 'no-store'
        }
      }
    ))
  );
});
JS;

        return new Response($script, Response::HTTP_OK, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => $scopeUrl,
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }

    #[Route('/kiosk/{facilityId}', name: 'app_kiosk_login', methods: ['GET'])]
    public function loginPage(string $facilityId, Request $request): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        $disabledResponse = $this->renderDisabledIfUnavailable($facility);
        if ($disabledResponse !== null) {
            return $disabledResponse;
        }

        return $this->renderKioskLoginView($facility, $request);
    }

    #[Route('/kiosk/{facilityId}/pin-login', name: 'app_kiosk_pin_login', methods: ['POST'])]
    public function pinLogin(string $facilityId, Request $request): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        $disabledResponse = $this->renderDisabledIfUnavailable($facility);
        if ($disabledResponse !== null) {
            return $disabledResponse;
        }

        if (!$this->isCsrfTokenValid('kiosk_pin_login_'.$facility->id->toString(), $request->request->getString('_token'))) {
            return $this->redirectToKioskWithSessionRefreshedNotice($facility);
        }

        $deviceTokenHash = $this->cookieManager->readTokenHash($request);
        $rawUserId = trim($request->request->getString('user_id'));
        $pin = $request->request->getString('pin');

        if ($deviceTokenHash === null || $rawUserId === '') {
            $this->addFlash('error', 'Diese Karte ist auf diesem Geraet nicht (mehr) freigeschaltet. Bitte melden Sie sich mit E-Mail und Passwort an.');

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        try {
            $userId = UserId::fromString($rawUserId);
        } catch (\InvalidArgumentException) {
            $this->addFlash('error', 'Ungueltige Benutzer-Karte.');

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        $now = $this->clock->now();
        $enrollment = $this->enrollmentRepository->findOne($deviceTokenHash, $facility->id, $userId);
        if ($enrollment === null || !$this->retentionPolicy->isEnrollmentValid($enrollment->getExpiresAt(), $now)) {
            if ($enrollment !== null) {
                $this->enrollmentRepository->delete($enrollment);
            }
            $this->addFlash('error', 'Die Freischaltung dieser Karte auf diesem Geraet ist abgelaufen. Bitte melden Sie sich erneut mit E-Mail und Passwort an.');

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        $user = $this->userRepository->findById($userId);
        if ($user === null || !$user->isEffectivelyActive($now)) {
            $message = $user !== null
                ? $this->lifecyclePolicy->inactiveBlockMessage($user->getAccessEndDate(), $user->getAnonymizedAt(), $now)
                : 'Fuer dieses Konto ist aktuell kein Kiosk-PIN-Login verfuegbar.';
            $this->addFlash('error', $message);

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        if (!$this->isEligibleForKioskPin($user, $facility, $now) || !$user->hasKioskPin()) {
            $this->enrollmentRepository->delete($enrollment);
            $this->addFlash('error', 'Fuer dieses Konto ist aktuell kein Kiosk-PIN-Login verfuegbar.');

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimitCheck = $this->pinRateLimiter->check($facility->id, $user->getId(), $clientIp);
        if (!$rateLimitCheck->allowed) {
            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::KioskPinLoginFailed,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'facility_id' => $facility->id->toString(),
                    'reason' => 'rate_limited',
                    'retry_after_seconds' => $rateLimitCheck->retryAfterSeconds,
                ],
            );

            $lockoutMessage = $this->formatLockoutMessage($rateLimitCheck->retryAfterSeconds);
            $response = $this->renderKioskLoginView($facility, $request, $lockoutMessage, Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) $rateLimitCheck->retryAfterSeconds);

            return $response;
        }

        $pinHash = $user->getKioskPinHash();
        if ($pin === '' || $pinHash === null || !password_verify($pin, $pinHash)) {
            $failureStatus = $this->pinRateLimiter->recordFailure($facility->id, $user->getId(), $clientIp);
            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::KioskPinLoginFailed,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'facility_id' => $facility->id->toString(),
                    'reason' => 'invalid_pin',
                    'remaining_attempts' => $failureStatus->remainingAttempts,
                ],
            );

            if (!$failureStatus->allowed) {
                $this->addFlash('error', $this->formatLockoutMessage($failureStatus->retryAfterSeconds));
            } else {
                $this->addFlash('error', 'Die eingegebene PIN ist nicht korrekt. Bitte versuchen Sie es erneut.');
            }

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        $this->pinRateLimiter->reset($facility->id, $user->getId(), $clientIp);

        $retentionDays = $this->resolveEffectiveRetentionDays($facility);
        $newExpiresAt = $this->retentionPolicy->expiresAt($now, $retentionDays);
        $enrollment->touchLastUsedAt($now, $newExpiresAt);
        $this->enrollmentRepository->save($enrollment);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::KioskPinLoginSucceeded,
            targetType: 'facility',
            targetId: $facility->id->toString(),
            metadata: [
                'facility_id' => $facility->id->toString(),
            ],
        );

        $this->security->login($user, 'form_login', 'main');

        if ($request->hasSession()) {
            $session = $request->getSession();
            $idleNow = $this->idleTimeoutClock->nowTimestamp();
            $kioskTimeout = IdleTimeoutPolicy::resolveEffectiveKioskTimeout(
                $facility->kioskIdleTimeoutSecondsOverride,
                $this->idleTimeoutSettingsProvider->getSettings(),
            );
            $session->remove(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT);
            $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facility->id->toString());
            $session->set(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID, $facility->id->toString());
            $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $idleNow);
            $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, $idleNow + $kioskTimeout);
        }

        $response = $this->redirectToRoute('app_kiosk_punch', ['facilityId' => $facility->id->toString()]);
        $rawToken = $this->cookieManager->readRawToken($request);
        if ($rawToken !== null) {
            $this->cookieManager->attachCookie($response, $request, $rawToken, $now, $newExpiresAt);
        }

        return $response;
    }

    #[Route('/kiosk/{facilityId}/password-login', name: 'app_kiosk_password_login', methods: ['POST'])]
    public function passwordLogin(string $facilityId, Request $request): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        $disabledResponse = $this->renderDisabledIfUnavailable($facility);
        if ($disabledResponse !== null) {
            return $disabledResponse;
        }

        if (!$this->isCsrfTokenValid('kiosk_password_login_'.$facility->id->toString(), $request->request->getString('_token'))) {
            return $this->redirectToKioskWithSessionRefreshedNotice($facility);
        }

        $email = trim($request->request->getString('email'));
        $password = $request->request->getString('password');

        if ($email === '' || $password === '') {
            $this->addFlash('error', 'Bitte geben Sie E-Mail-Adresse und Passwort ein.');

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimitCheck = $this->authRateLimiter->checkLogin($email, $clientIp);
        if (!$rateLimitCheck->allowed) {
            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::LoginRateLimited,
                targetType: 'facility',
                targetId: $facility->id->toString(),
                metadata: [
                    'endpoint' => 'kiosk_password_login',
                    'facility_id' => $facility->id->toString(),
                    'email_hash' => hash('sha256', strtolower($email)),
                    'retry_after_seconds' => $rateLimitCheck->retryAfterSeconds,
                ],
            );

            $lockoutMessage = LoginRateLimitSubscriber::formatLockoutMessage($rateLimitCheck->retryAfterSeconds);
            $response = $this->renderKioskLoginView($facility, $request, $lockoutMessage, Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) $rateLimitCheck->retryAfterSeconds);

            return $response;
        }

        $user = $this->userRepository->findByEmail($email);
        if ($user === null || !$this->passwordHasher->isPasswordValid($user, $password)) {
            $failureStatus = $this->authRateLimiter->recordLoginFailure($email, $clientIp);
            if (!$failureStatus->allowed) {
                $this->addFlash('error', LoginRateLimitSubscriber::formatLockoutMessage($failureStatus->retryAfterSeconds));
            } else {
                $this->addFlash('error', 'E-Mail-Adresse oder Passwort ist nicht korrekt.');
            }

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        $now = $this->clock->now();
        if (!$user->isEffectivelyActive($now)) {
            $this->authRateLimiter->recordLoginFailure($email, $clientIp);
            $this->addFlash('error', $this->lifecyclePolicy->inactiveBlockMessage($user->getAccessEndDate(), $user->getAnonymizedAt(), $now));

            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        $this->authRateLimiter->resetLogin($email, $clientIp);
        $this->security->login($user, 'form_login', 'main');

        if ($request->hasSession()) {
            $session = $request->getSession();
            $idleNow = $this->idleTimeoutClock->nowTimestamp();
            $normalTimeout = IdleTimeoutPolicy::resolveEffectiveNormalTimeout(
                $user->getIdleTimeoutSeconds(),
                $this->idleTimeoutSettingsProvider->getSettings(),
            );
            $session->remove(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
            $session->remove(KioskSessionKeys::LAST_ACTIVITY_AT);
            $session->remove(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT);
            $session->set(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID, $facility->id->toString());
            $session->set(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT, $idleNow + $normalTimeout);
        }

        if ($this->isEligibleForKioskPin($user, $facility)) {
            $now = $this->clock->now();
            $deviceTokenHash = $this->cookieManager->readTokenHash($request);
            $existingEnrollment = $deviceTokenHash !== null
                ? $this->enrollmentRepository->findOne($deviceTokenHash, $facility->id, $user->getId())
                : null;
            $hasActiveEnrollment = $existingEnrollment !== null
                && $this->retentionPolicy->isEnrollmentValid($existingEnrollment->getExpiresAt(), $now);

            if (!$hasActiveEnrollment || !$user->hasKioskPin()) {
                return $this->redirectToRoute('app_kiosk_pin_setup', ['facilityId' => $facility->id->toString()]);
            }
        }

        if ($user->getFacilityId() !== null && $user->getFacilityId()->equals($facility->id)) {
            return $this->redirectToRoute('app_facility_dashboard', ['facilityId' => $facility->id->toString()]);
        }

        return $this->redirectToRoute('app_home');
    }

    #[Route('/kiosk/{facilityId}/pin-setup', name: 'app_kiosk_pin_setup', methods: ['GET', 'POST'])]
    public function pinSetup(string $facilityId, Request $request): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        $disabledResponse = $this->renderDisabledIfUnavailable($facility);
        if ($disabledResponse !== null) {
            return $disabledResponse;
        }

        $user = $this->getUser();
        if (!$user instanceof UserEntity) {
            return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
        }

        if (!$this->isEligibleForKioskPin($user, $facility)) {
            return $this->redirectToRoute('app_home');
        }

        $retentionDays = $this->resolveEffectiveRetentionDays($facility);
        $retentionLabel = $this->retentionPolicy->formatRetentionLabel($retentionDays);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('kiosk_pin_setup_'.$facility->id->toString(), $request->request->getString('_token'))) {
                return $this->redirectToKioskWithSessionRefreshedNotice($facility);
            }

            $decision = trim($request->request->getString('decision', 'enable'));
            if ($decision === 'skip') {
                return $this->redirectToRoute('app_facility_dashboard', ['facilityId' => $facility->id->toString()]);
            }

            $now = $this->clock->now();
            $useExistingPin = $request->request->getBoolean('use_existing_pin', false) && $user->hasKioskPin();

            if (!$useExistingPin) {
                $pin = $request->request->getString('pin');
                $pinConfirm = $request->request->getString('pin_confirm');

                try {
                    $this->pinPolicy->validate($pin);
                } catch (\InvalidArgumentException $exception) {
                    $this->addFlash('error', $exception->getMessage());

                    return $this->redirectToRoute('app_kiosk_pin_setup', ['facilityId' => $facility->id->toString()]);
                }

                if ($pin !== $pinConfirm) {
                    $this->addFlash('error', 'Die beiden PIN-Eingaben stimmen nicht ueberein.');

                    return $this->redirectToRoute('app_kiosk_pin_setup', ['facilityId' => $facility->id->toString()]);
                }

                $pinHash = password_hash($pin, \PASSWORD_DEFAULT);
                $user->setKioskPinHash($pinHash, $now);
                $this->userRepository->save($user);
            }

            $tokenInfo = $this->cookieManager->resolveOrCreateToken($request);
            $expiresAt = $this->retentionPolicy->expiresAt($now, $retentionDays);

            $enrollment = $this->enrollmentRepository->findOne($tokenInfo['tokenHash'], $facility->id, $user->getId());
            if ($enrollment !== null) {
                $enrollment->refreshExpiration($expiresAt);
            } else {
                $enrollment = new KioskDeviceEnrollmentEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    deviceTokenHash: $tokenInfo['tokenHash'],
                    facilityId: $facility->id,
                    userId: $user->getId(),
                    createdAt: $now,
                    expiresAt: $expiresAt,
                );
            }
            $this->enrollmentRepository->save($enrollment);

            $this->auditLogger->record(
                actor: $user,
                action: SecurityAuditAction::KioskPinConfigured,
                targetType: 'facility',
                targetId: $facility->id->toString(),
                metadata: [
                    'retention_days' => $retentionDays,
                    'reused_existing_pin' => $useExistingPin,
                ],
            );

            $this->addFlash('success', sprintf('Kiosk-PIN-Karte fuer dieses Geraet wurde aktiviert (Speicherdauer: %s).', $retentionLabel));

            if ($request->hasSession()) {
                $session = $request->getSession();
                $idleNow = $this->idleTimeoutClock->nowTimestamp();
                $kioskTimeout = IdleTimeoutPolicy::resolveEffectiveKioskTimeout(
                    $facility->kioskIdleTimeoutSecondsOverride,
                    $this->idleTimeoutSettingsProvider->getSettings(),
                );
                $session->remove(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT);
                $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facility->id->toString());
                $session->set(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID, $facility->id->toString());
                $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $idleNow);
                $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, $idleNow + $kioskTimeout);
            }

            $response = $this->redirectToRoute('app_kiosk_punch', ['facilityId' => $facility->id->toString()]);
            $this->cookieManager->attachCookie($response, $request, $tokenInfo['rawToken'], $now, $expiresAt);

            return $response;
        }

        return $this->render('identity/kiosk_pin_setup.html.twig', [
            'facility' => $facility,
            'user' => $user,
            'hasExistingPin' => $user->hasKioskPin(),
            'retentionDays' => $retentionDays,
            'retentionLabel' => $retentionLabel,
            'pinMinLength' => KioskPinPolicy::MIN_LENGTH,
            'pinMaxLength' => KioskPinPolicy::MAX_LENGTH,
        ]);
    }

    #[Route('/kiosk/{facilityId}/forget-card', name: 'app_kiosk_forget_card', methods: ['POST'])]
    public function forgetCard(string $facilityId, Request $request): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        $disabledResponse = $this->renderDisabledIfUnavailable($facility);
        if ($disabledResponse !== null) {
            return $disabledResponse;
        }

        if (!$this->isCsrfTokenValid('kiosk_forget_card_'.$facility->id->toString(), $request->request->getString('_token'))) {
            return $this->redirectToKioskWithSessionRefreshedNotice($facility);
        }

        $deviceTokenHash = $this->cookieManager->readTokenHash($request);
        $rawUserId = trim($request->request->getString('user_id'));

        if ($deviceTokenHash !== null && $rawUserId !== '') {
            try {
                $userId = UserId::fromString($rawUserId);
                $enrollment = $this->enrollmentRepository->findOne($deviceTokenHash, $facility->id, $userId);
                if ($enrollment !== null) {
                    $this->enrollmentRepository->delete($enrollment);
                    $this->auditLogger->record(
                        actor: null,
                        action: SecurityAuditAction::KioskCardRemoved,
                        targetType: 'user',
                        targetId: $userId->toString(),
                        metadata: [
                            'facility_id' => $facility->id->toString(),
                        ],
                    );
                    $this->addFlash('success', 'Die gemerkte Karte wurde von diesem Geraet entfernt.');
                }
            } catch (\InvalidArgumentException) {
                // Ignore malformed user IDs
            }
        }

        return $this->redirectToRoute('app_kiosk_login', ['facilityId' => $facility->id->toString()]);
    }

    #[Route('/kiosk/{facilityId}/logout', name: 'app_kiosk_logout', methods: ['POST'])]
    public function logout(string $facilityId, Request $request): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        $hasValidCsrf = $this->isCsrfTokenValid('kiosk_logout_'.$facility->id->toString(), $request->request->getString('_token'));

        $wasAuthenticated = $this->getUser() !== null;
        if ($wasAuthenticated) {
            $this->tokenStorage->setToken(null);
        }

        if ($request->hasSession()) {
            try {
                $session = $request->getSession();
                if ($request->hasPreviousSession() && !$session->isStarted()) {
                    $session->start();
                }

                if (
                    $session->isStarted()
                    && (
                        $wasAuthenticated
                        || $session->has(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID)
                        || $session->has(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID)
                    )
                ) {
                    $session->invalidate();
                }
            } catch (\RuntimeException) {
                // Ignore already-terminated or missing session storage during logout
            }
        }

        if ($wasAuthenticated && !$hasValidCsrf && $request->hasSession()) {
            try {
                $this->addFlash('warning', self::KIOSK_SESSION_REFRESHED_NOTICE);
            } catch (\LogicException) {
                // Ignore flash write failure when session storage is unavailable
            }
        }

        $response = $this->redirectToRoute(
            'app_kiosk_login',
            ['facilityId' => $facility->id->toString()],
            Response::HTTP_SEE_OTHER,
        );
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/kiosk/{facilityId}/avatar/{userId}', name: 'app_kiosk_avatar', methods: ['GET'], stateless: true)]
    public function avatar(string $facilityId, string $userId, Request $request): Response
    {
        $facility = $this->requireExistingFacility($facilityId);
        if (!$facility->timeTrackingEnabled) {
            throw new NotFoundHttpException('Avatar nicht verfuegbar.');
        }

        $deviceTokenHash = $this->cookieManager->readTokenHash($request);
        if ($deviceTokenHash === null) {
            throw new NotFoundHttpException('Avatar nicht gefunden.');
        }

        try {
            $parsedUserId = UserId::fromString($userId);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Avatar nicht gefunden.', previous: $e);
        }

        $now = $this->clock->now();
        $enrollment = $this->enrollmentRepository->findOne($deviceTokenHash, $facility->id, $parsedUserId);
        if ($enrollment === null || !$this->retentionPolicy->isEnrollmentValid($enrollment->getExpiresAt(), $now)) {
            throw new NotFoundHttpException('Avatar nicht gefunden.');
        }

        $user = $this->userRepository->findById($parsedUserId);
        if ($user === null || !$this->isEligibleForKioskPin($user, $facility) || !$user->hasAvatar()) {
            throw new NotFoundHttpException('Avatar nicht gefunden.');
        }

        $resolved = $this->avatarStorage->resolvePath($user->getAvatarFilename());
        if ($resolved === null) {
            throw new NotFoundHttpException('Avatar nicht gefunden.');
        }

        $response = new BinaryFileResponse($resolved['path']);
        $response->headers->set('Content-Type', $resolved['mimeType']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    /**
     * @return list<FacilitySummary>
     */
    private function resolveEnrolledActiveFacilities(Request $request, \DateTimeImmutable $now): array
    {
        $deviceTokenHash = $this->cookieManager->readTokenHash($request);
        if ($deviceTokenHash === null) {
            return [];
        }

        $facilityIds = $this->enrollmentRepository->findActiveFacilityIdsForDevice($deviceTokenHash, $now);
        $facilities = [];
        foreach ($facilityIds as $facilityId) {
            $summary = $this->facilityDirectory->findSummaryById($facilityId);
            if ($summary !== null && $summary->timeTrackingEnabled) {
                $facilities[] = $summary;
            }
        }

        usort(
            $facilities,
            static fn (FacilitySummary $left, FacilitySummary $right): int => strcasecmp($left->name, $right->name),
        );

        return $facilities;
    }

    private function renderKioskLoginView(
        FacilitySummary $facility,
        Request $request,
        ?string $lockoutMessage = null,
        int $statusCode = Response::HTTP_OK,
    ): Response {
        $now = $this->clock->now();
        $deviceTokenHash = $this->cookieManager->readTokenHash($request);
        $cards = [];

        if ($deviceTokenHash !== null) {
            $enrollments = $this->enrollmentRepository->findActiveForDeviceAndFacility($deviceTokenHash, $facility->id, $now);
            foreach ($enrollments as $enrollment) {
                $user = $this->userRepository->findById($enrollment->getUserId());
                if ($user === null || !$this->isEligibleForKioskPin($user, $facility) || !$user->hasKioskPin()) {
                    continue;
                }

                $hasAvatar = $user->hasAvatar() && $this->avatarStorage->resolvePath($user->getAvatarFilename()) !== null;
                $cards[] = new KioskCardItem(
                    userId: $user->getIdString(),
                    displayName: $user->getDisplayName(),
                    initials: $user->getInitials(),
                    hasAvatar: $hasAvatar,
                    lastUsedAt: $enrollment->getLastUsedAt(),
                );
            }
        }

        $requestedSort = $request->query->getString('sort');
        $activeSort = $this->cardSorter->normalizeSortMode(
            $requestedSort !== '' ? $requestedSort : null,
            $facility->kioskCardSortOrder,
        );
        $sortedCards = $this->cardSorter->sort($cards, $activeSort);

        $timeoutNotice = $request->query->getString('reason') === 'timeout'
            ? KioskSessionRestrictionSubscriber::IDLE_EXPIRED_MESSAGE
            : null;

        $response = $this->render('identity/kiosk_login.html.twig', [
            'facility' => $facility,
            'cards' => $sortedCards,
            'activeSort' => $activeSort,
            'retentionLabel' => $this->retentionPolicy->formatRetentionLabel($this->resolveEffectiveRetentionDays($facility)),
            'lockoutMessage' => $lockoutMessage,
            'timeoutNotice' => $timeoutNotice,
            'pinMinLength' => KioskPinPolicy::MIN_LENGTH,
            'pinMaxLength' => KioskPinPolicy::MAX_LENGTH,
        ]);
        $response->setStatusCode($statusCode);

        return $response;
    }

    private function requireExistingFacility(string $facilityId): FacilitySummary
    {
        try {
            $parsedId = FacilityId::fromString($facilityId);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        }

        $facility = $this->facilityDirectory->findSummaryById($parsedId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        return $facility;
    }

    private function renderDisabledIfUnavailable(FacilitySummary $facility): ?Response
    {
        if ($facility->timeTrackingEnabled) {
            return null;
        }

        $response = $this->render('identity/kiosk_disabled.html.twig', [
            'facility' => $facility,
        ]);
        $response->setStatusCode(Response::HTTP_FORBIDDEN);

        return $response;
    }

    private function resolveEffectiveRetentionDays(FacilitySummary $facility): ?int
    {
        if ($facility->carrierId !== null) {
            $carrier = $this->carrierDirectory->findById($facility->carrierId);
            if ($carrier !== null) {
                return $carrier->kioskPinRetentionDays;
            }
        }

        return $facility->kioskPinRetentionDays;
    }

    private function isEligibleForKioskPin(UserEntity $user, FacilitySummary $facility, ?\DateTimeImmutable $now = null): bool
    {
        if (!$user->isEffectivelyActive($now ?? $this->clock->now())) {
            return false;
        }

        if ($user->getFacilityId() === null || !$user->getFacilityId()->equals($facility->id)) {
            return false;
        }

        if ($user->getLinkedStaffId() === null) {
            return false;
        }

        return $user->hasEffectivePermission(Permission::TimeTrackingClockOwn);
    }

    private function formatLockoutMessage(int $retryAfterSeconds): string
    {
        $minutes = max(1, (int) ceil($retryAfterSeconds / 60));

        return sprintf('Zu viele fehlerhafte PIN-Versuche. Der PIN-Login fuer diese Karte ist voruebergehend gesperrt (bitte ca. %d Min. warten oder mit E-Mail und Passwort anmelden).', $minutes);
    }

    private function redirectToKioskWithSessionRefreshedNotice(FacilitySummary $facility): Response
    {
        $this->addFlash('warning', self::KIOSK_SESSION_REFRESHED_NOTICE);

        return $this->redirectToRoute(
            'app_kiosk_login',
            ['facilityId' => $facility->id->toString()],
            Response::HTTP_SEE_OTHER,
        );
    }
}
