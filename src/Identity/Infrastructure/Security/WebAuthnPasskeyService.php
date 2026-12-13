<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
use App\Identity\Domain\Security\PasskeyVerificationException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use Cose\Algorithms;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

final readonly class WebAuthnPasskeyService
{
    private const int DEFAULT_TIMEOUT_MS = 60000;
    private const string PURPOSE_REGISTRATION = 'registration';
    private const string PURPOSE_LOGIN = 'login';

    private SerializerInterface $serializer;

    public function __construct(
        private UserPasskeyRepositoryInterface $passkeyRepository,
        private UserRepositoryInterface $userRepository,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private ActiveUserChecker $activeUserChecker,
        private MfaSessionState $mfaSessionState,
        private SecurityAuditLogger $auditLogger,
        #[Autowire('%env(string:WEBAUTHN_RP_NAME)%')]
        private string $configuredRpName = 'Dienstplan & Zeiterfassung',
        #[Autowire('%env(string:WEBAUTHN_RP_ID)%')]
        private string $configuredRpId = '',
        private MfaEnforcementPolicy $mfaEnforcementPolicy = new MfaEnforcementPolicy(),
    ) {
        $attestationSupport = new AttestationStatementSupportManager([
            new NoneAttestationStatementSupport(),
        ]);
        $this->serializer = (new WebauthnSerializerFactory($attestationSupport))->create();
    }

    /**
     * @param list<UserPasskeyEntity> $existingPasskeys
     *
     * @return array<string, mixed>
     */
    public function createRegistrationOptions(
        UserEntity $user,
        array $existingPasskeys,
        Request $request,
    ): array {
        $rpId = $this->resolveRpId($request);
        $origin = $this->resolveOrigin($request);
        $rpName = $this->resolveRpName();

        $excludeCredentials = [];
        foreach ($existingPasskeys as $passkey) {
            $excludeCredentials[] = PublicKeyCredentialDescriptor::create(
                type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                id: self::base64UrlDecode($passkey->getCredentialId()),
                transports: $passkey->getTransports(),
            );
        }

        $userVerification = $this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole())
            ? AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED
            : AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED;

        $options = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create($rpName, $rpId),
            user: PublicKeyCredentialUserEntity::create(
                name: $user->getEmail(),
                id: $user->getIdString(),
                displayName: $user->getDisplayName(),
            ),
            challenge: random_bytes(32),
            pubKeyCredParams: [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                authenticatorAttachment: AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_NO_PREFERENCE,
                userVerification: $userVerification,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $excludeCredentials,
            timeout: self::DEFAULT_TIMEOUT_MS,
        );

        $optionsJson = $this->serializer->serialize(
            $options,
            'json',
            [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
        );

        $this->mfaSessionState->storeWebAuthnChallenge(
            purpose: self::PURPOSE_REGISTRATION,
            optionsJson: $optionsJson,
            userId: $user->getIdString(),
            rpId: $rpId,
            origin: $origin,
            expiresAt: $this->clock->now()->getTimestamp() + MfaSessionState::CHALLENGE_TTL_SECONDS,
        );

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($optionsJson, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function verifyAndStoreRegistration(
        UserEntity $user,
        string $credentialJson,
        string $label,
        Request $request,
    ): UserPasskeyEntity {
        $stored = $this->mfaSessionState->consumeWebAuthnChallenge(self::PURPOSE_REGISTRATION);
        if ($stored === null || $stored['user_id'] !== $user->getIdString()) {
            throw new PasskeyVerificationException('Die Registrierungs-Challenge ist ungueltig oder wurde bereits verwendet.');
        }

        if ($stored['expires_at'] < $this->clock->now()->getTimestamp()) {
            throw new PasskeyVerificationException('Die Registrierungs-Challenge ist abgelaufen. Bitte starten Sie erneut.');
        }

        $currentOrigin = $this->resolveOrigin($request);
        if ($currentOrigin !== $stored['origin']) {
            throw new PasskeyVerificationException('Ungueltiger Origin fuer die Passkey-Registrierung.');
        }

        try {
            $options = $this->serializer->deserialize(
                $stored['options_json'],
                PublicKeyCredentialCreationOptions::class,
                'json',
            );
            $credential = $this->serializer->deserialize(
                $credentialJson,
                PublicKeyCredential::class,
                'json',
            );
        } catch (\Throwable $exception) {
            throw new PasskeyVerificationException('Die Passkey-Antwort konnte nicht gelesen werden.', 0, $exception);
        }

        if (!$credential->response instanceof AuthenticatorAttestationResponse) {
            throw new PasskeyVerificationException('Ungueltiger Antworttyp fuer Passkey-Registrierung.');
        }

        try {
            $factory = new CeremonyStepManagerFactory();
            $factory->setAllowedOrigins([$stored['origin']]);
            $validator = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony());

            $record = $validator->check(
                $credential->response,
                $options,
                $stored['rp_id'],
            );
        } catch (\Throwable $exception) {
            throw new PasskeyVerificationException('Die Passkey-Registrierung konnte nicht verifiziert werden.', 0, $exception);
        }

        $credentialIdBase64Url = self::base64UrlEncode($record->publicKeyCredentialId);
        $credentialIdHash = UserPasskeyEntity::hashCredentialId($credentialIdBase64Url);

        if ($this->passkeyRepository->findByCredentialIdHash($credentialIdHash) !== null) {
            throw new PasskeyVerificationException('Dieser Passkey ist bereits registriert.');
        }

        $recordJson = $this->serializer->serialize($record, 'json');
        $transports = array_values(array_filter(
            $record->transports,
            static fn (string $transport): bool => trim($transport) !== '',
        ));

        $passkey = new UserPasskeyEntity(
            id: $this->idGenerator->generateUuidV7(),
            userId: $user->getId(),
            credentialId: $credentialIdBase64Url,
            publicKeyCredentialSourceJson: $recordJson,
            label: $label,
            signCount: $record->counter,
            transports: $transports,
            createdAt: $this->clock->now(),
        );

        $this->passkeyRepository->save($passkey);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::PasskeyRegistered,
            targetType: 'user_passkey',
            targetId: $passkey->getId(),
            metadata: [
                'user_id' => $user->getIdString(),
                'label' => $passkey->getLabel(),
            ],
        );

        // If this was a mandatory-MFA first enrollment, unlock the current session immediately
        if ($this->mfaSessionState->isSetupRequired() || !$this->mfaSessionState->isVerifiedFor($user->getId())) {
            $this->mfaSessionState->markVerified($user->getId());
        }

        return $passkey;
    }

    /**
     * @return array<string, mixed>
     */
    public function createAuthenticationOptions(
        ?UserEntity $forUser,
        Request $request,
        string $purpose = self::PURPOSE_LOGIN,
    ): array {
        $rpId = $this->resolveRpId($request);
        $origin = $this->resolveOrigin($request);

        $allowCredentials = [];
        $userVerification = AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED;

        if ($forUser !== null) {
            $passkeys = $this->passkeyRepository->findByUserId($forUser->getId());
            foreach ($passkeys as $passkey) {
                $allowCredentials[] = PublicKeyCredentialDescriptor::create(
                    type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                    id: self::base64UrlDecode($passkey->getCredentialId()),
                    transports: $passkey->getTransports(),
                );
            }

            if ($this->mfaEnforcementPolicy->isMfaMandatory($forUser->highestRole())) {
                $userVerification = AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED;
            }
        }

        $options = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $rpId,
            allowCredentials: $allowCredentials,
            userVerification: $userVerification,
            timeout: self::DEFAULT_TIMEOUT_MS,
        );

        $optionsJson = $this->serializer->serialize(
            $options,
            'json',
            [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
        );

        $this->mfaSessionState->storeWebAuthnChallenge(
            purpose: $purpose,
            optionsJson: $optionsJson,
            userId: $forUser?->getIdString(),
            rpId: $rpId,
            origin: $origin,
            expiresAt: $this->clock->now()->getTimestamp() + MfaSessionState::CHALLENGE_TTL_SECONDS,
        );

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($optionsJson, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function verifyAuthentication(
        string $credentialJson,
        Request $request,
        string $purpose = self::PURPOSE_LOGIN,
        ?UserEntity $expectedUser = null,
    ): PasskeyAuthenticationResult {
        $stored = $this->mfaSessionState->consumeWebAuthnChallenge($purpose);
        if ($stored === null) {
            throw new PasskeyVerificationException('Die Anmelde-Challenge ist ungueltig oder wurde bereits verwendet.');
        }

        if ($expectedUser !== null && $stored['user_id'] !== $expectedUser->getIdString()) {
            throw new PasskeyVerificationException('Die Anmelde-Challenge passt nicht zum aktuellen Benutzerkonto.');
        }

        if ($stored['expires_at'] < $this->clock->now()->getTimestamp()) {
            throw new PasskeyVerificationException('Die Anmelde-Challenge ist abgelaufen. Bitte versuchen Sie es erneut.');
        }

        $currentOrigin = $this->resolveOrigin($request);
        if ($currentOrigin !== $stored['origin']) {
            throw new PasskeyVerificationException('Ungueltiger Origin fuer die Passkey-Anmeldung.');
        }

        try {
            $options = $this->serializer->deserialize(
                $stored['options_json'],
                PublicKeyCredentialRequestOptions::class,
                'json',
            );
            $credential = $this->serializer->deserialize(
                $credentialJson,
                PublicKeyCredential::class,
                'json',
            );
        } catch (\Throwable $exception) {
            throw new PasskeyVerificationException('Die Passkey-Antwort konnte nicht gelesen werden.', 0, $exception);
        }

        if (!$credential->response instanceof AuthenticatorAssertionResponse) {
            throw new PasskeyVerificationException('Ungueltiger Antworttyp fuer Passkey-Anmeldung.');
        }

        $credentialIdBase64Url = self::base64UrlEncode($credential->rawId);
        $passkey = $this->passkeyRepository->findByCredentialIdHash(
            UserPasskeyEntity::hashCredentialId($credentialIdBase64Url),
        );

        if ($passkey === null) {
            throw new PasskeyVerificationException('Unbekannter Passkey.');
        }

        $user = $this->userRepository->findById($passkey->getUserId());
        if ($user === null) {
            throw new PasskeyVerificationException('Das zugehoerige Benutzerkonto wurde nicht gefunden.');
        }

        if ($expectedUser !== null && !$user->getId()->equals($expectedUser->getId())) {
            throw new PasskeyVerificationException('Dieser Passkey gehoert nicht zu Ihrem Benutzerkonto.');
        }

        // Enforce active account status (throws CustomUserMessageAccountStatusException when inactive)
        $this->activeUserChecker->checkPreAuth($user);

        try {
            $record = $this->serializer->deserialize(
                $passkey->getPublicKeyCredentialSourceJson(),
                CredentialRecord::class,
                'json',
            );

            $factory = new CeremonyStepManagerFactory();
            $factory->setAllowedOrigins([$stored['origin']]);
            $validator = AuthenticatorAssertionResponseValidator::create($factory->requestCeremony());

            $updatedRecord = $validator->check(
                $record,
                $credential->response,
                $options,
                $stored['rp_id'],
                $expectedUser?->getIdString(),
            );
        } catch (CustomUserMessageAccountStatusException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new PasskeyVerificationException('Die Passkey-Pruefung ist fehlgeschlagen.', 0, $exception);
        }

        $userVerified = $credential->response->authenticatorData->isUserVerified();
        if ($this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole()) && !$userVerified) {
            throw new PasskeyVerificationException('Fuer Ihre Rolle ist eine biometrische oder PIN-Bestaetigung am Passkey erforderlich.');
        }

        $updatedRecordJson = $this->serializer->serialize($updatedRecord, 'json');
        $passkey->updateUsage($updatedRecordJson, $updatedRecord->counter, $this->clock->now());
        $this->passkeyRepository->save($passkey);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::PasskeyLoginSucceeded,
            targetType: 'user_passkey',
            targetId: $passkey->getId(),
            metadata: [
                'user_id' => $user->getIdString(),
                'purpose' => $purpose,
                'user_verified' => $userVerified,
            ],
        );

        return new PasskeyAuthenticationResult(
            user: $user,
            passkey: $passkey,
            userVerified: $userVerified,
        );
    }

    public function resolveRpId(Request $request): string
    {
        $configured = strtolower(trim($this->configuredRpId));

        return $configured !== '' ? $configured : strtolower($request->getHost());
    }

    public function resolveOrigin(Request $request): string
    {
        return $request->getSchemeAndHttpHost();
    }

    public function resolveRpName(): string
    {
        $configured = trim($this->configuredRpName);

        return $configured !== '' ? $configured : 'Dienstplan & Zeiterfassung';
    }

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string
    {
        $padded = strtr($encoded, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new PasskeyVerificationException('Ungueltige Base64URL-Kodierung.');
        }

        return $decoded;
    }
}
