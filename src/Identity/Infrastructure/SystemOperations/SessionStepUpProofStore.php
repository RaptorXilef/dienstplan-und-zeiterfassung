<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\SystemOperations;

use App\Identity\Application\SystemOperations\MaintenanceAction;
use App\Identity\Application\SystemOperations\StepUpProofStoreInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\UserId;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class SessionStepUpProofStore implements StepUpProofStoreInterface
{
    private const string SESSION_KEY = '_identity_step_up.proof';

    public function __construct(
        private RequestStack $requestStack,
        private ClockInterface $clock,
    ) {
    }

    public function issueProof(
        UserId $userId,
        MaintenanceAction $action,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): string {
        return $this->issueActionProof($userId, $action->value, $ttlSeconds);
    }

    public function consumeValidProof(
        UserId $userId,
        MaintenanceAction $action,
        string $proofToken,
    ): bool {
        return $this->consumeValidActionProof($userId, $action->value, $proofToken);
    }

    public function issueActionProof(
        UserId $userId,
        string $actionKey,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): string {
        $session = $this->session();
        if ($session === null) {
            throw new \RuntimeException('Keine aktive Sitzung fuer Step-Up-Bestaetigung verfuegbar.');
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = $this->clock->now()->getTimestamp() + max(1, $ttlSeconds);

        $session->set(self::SESSION_KEY, [
            'token_hash' => hash('sha256', $token),
            'user_id' => $userId->toString(),
            'action' => $actionKey,
            'expires_at' => $expiresAt,
        ]);

        return $token;
    }

    public function consumeValidActionProof(
        UserId $userId,
        string $actionKey,
        string $proofToken,
    ): bool {
        $trimmed = trim($proofToken);
        if ($trimmed === '') {
            return false;
        }

        $session = $this->session();
        if ($session === null) {
            return false;
        }

        $raw = $session->remove(self::SESSION_KEY);
        if (!is_array($raw)) {
            return false;
        }

        $tokenHash = $raw['token_hash'] ?? null;
        $storedUserId = $raw['user_id'] ?? null;
        $storedAction = $raw['action'] ?? null;
        $expiresAt = $raw['expires_at'] ?? null;

        if (
            !is_string($tokenHash)
            || !is_string($storedUserId)
            || !is_string($storedAction)
            || !is_int($expiresAt)
        ) {
            return false;
        }

        if ($expiresAt < $this->clock->now()->getTimestamp()) {
            return false;
        }

        if (!hash_equals($storedUserId, $userId->toString())) {
            return false;
        }

        if ($storedAction !== $actionKey) {
            return false;
        }

        return hash_equals($tokenHash, hash('sha256', $trimmed));
    }

    private function session(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();
        if ($request === null || !$request->hasSession()) {
            return null;
        }

        return $request->getSession();
    }
}
