<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Http;

use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Security\CronFailureRateLimiterInterface;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Notifications\Application\Mail\MailOutboxProcessor;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\Security\CronTokenHeaderMatcher;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CronMailOutboxController extends AbstractController
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private readonly string $configuredGlobalToken;

    public function __construct(
        private readonly MailOutboxProcessor $processor,
        private readonly MailConfigurationRepositoryInterface $configRepository,
        private readonly SecretEncryptorInterface $secretEncryptor,
        private readonly CronFailureRateLimiterInterface $rateLimiter,
        private readonly SecurityAuditRecorderInterface $auditRecorder,
        private readonly ClockInterface $clock,
        private readonly CronTokenHeaderMatcher $tokenMatcher = new CronTokenHeaderMatcher(),
        #[Autowire('%env(default::APP_CRON_TOKEN)%')]
        ?string $configuredGlobalToken = null,
    ) {
        $this->configuredGlobalToken = $configuredGlobalToken ?? '';
    }

    #[Route('/cron/mail-outbox', name: 'app_cron_mail_outbox', methods: ['POST'])]
    public function processGlobal(Request $request): JsonResponse
    {
        if (!$this->tokenMatcher->isConfigured($this->configuredGlobalToken)) {
            return $this->jsonNoStore(
                [
                    'status' => 'unavailable',
                    'error' => 'Mail cron endpoint is not configured.',
                ],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimitKey = 'mail_cron_global:'.$clientIp;
        $rateLimit = $this->rateLimiter->checkRateLimit($rateLimitKey);
        if (!$rateLimit->allowed) {
            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Too Many Requests',
                    'retryAfter' => $rateLimit->retryAfterSeconds,
                ],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $rateLimit->retryAfterSeconds],
            );
        }

        $authorized = $this->tokenMatcher->authorizeHeaders(
            $this->configuredGlobalToken,
            $request->headers->get('Authorization'),
            $request->headers->get('X-Mail-Cron-Token'),
            $request->headers->get('X-Cron-Token'),
        );

        if (!$authorized) {
            $this->rateLimiter->recordFailedAttempt($rateLimitKey);
            $this->auditRecorder->recordAuditEvent(
                actor: null,
                action: 'cron.token_rejected',
                targetType: 'system',
                targetId: null,
                metadata: [
                    'endpoint' => '/cron/mail-outbox',
                    'client_ip' => $clientIp,
                    'query_token_ignored' => $request->query->has('token'),
                ],
            );

            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Unauthorized',
                ],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        $this->rateLimiter->clearFailures($rateLimitKey);

        $summary = $this->processor->processGlobal();

        return $this->jsonNoStore([
            'status' => 'ok',
            ...$summary->toArray(),
        ]);
    }

    #[Route('/cron/mail-outbox/{configId}', name: 'app_cron_mail_outbox_config', methods: ['POST'])]
    public function processSingleConfig(string $configId, Request $request): JsonResponse
    {
        $normalizedId = trim($configId);
        if (preg_match(self::UUID_PATTERN, $normalizedId) !== 1) {
            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Not Found',
                ],
                Response::HTTP_NOT_FOUND,
            );
        }

        $config = $this->configRepository->findById($normalizedId);
        if ($config === null) {
            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Not Found',
                ],
                Response::HTTP_NOT_FOUND,
            );
        }

        $encryptedSecret = $config->getCustomCronSecretEncrypted();
        if (
            $config->getScopeType() === MailScopeType::GlobalFallback
            || !$config->isCustomCronEnabled()
            || $encryptedSecret === null
            || $encryptedSecret === ''
        ) {
            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Custom mail cron is disabled for this configuration.',
                ],
                Response::HTTP_FORBIDDEN,
            );
        }

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimitKey = sprintf('mail_cron_config:%s:%s', $config->getId(), $clientIp);
        $rateLimit = $this->rateLimiter->checkRateLimit($rateLimitKey);
        if (!$rateLimit->allowed) {
            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Too Many Requests',
                    'retryAfter' => $rateLimit->retryAfterSeconds,
                ],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $rateLimit->retryAfterSeconds],
            );
        }

        try {
            $expectedSecret = $this->secretEncryptor->decrypt($encryptedSecret);
        } catch (\Throwable) {
            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Custom mail cron secret cannot be verified.',
                ],
                Response::HTTP_FORBIDDEN,
            );
        }

        $authorized = $this->tokenMatcher->authorizeHeaders(
            $expectedSecret,
            $request->headers->get('Authorization'),
            $request->headers->get('X-Mail-Cron-Token'),
        );

        if (!$authorized) {
            $this->rateLimiter->recordFailedAttempt($rateLimitKey);
            $this->auditRecorder->recordAuditEvent(
                actor: null,
                action: 'mail.custom_cron_token_rejected',
                targetType: 'mail_configuration',
                targetId: $config->getScopeKey(),
                metadata: [
                    'scope_type' => $config->getScopeType()->value,
                    'client_ip' => $clientIp,
                    'query_token_ignored' => $request->query->has('token'),
                ],
            );

            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Unauthorized',
                ],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        $this->rateLimiter->clearFailures($rateLimitKey);

        $summary = $this->processor->processConfig($config->getId());
        $config->recordCustomCronRun($this->clock->now());
        $this->configRepository->save($config);

        return $this->jsonNoStore([
            'status' => 'ok',
            'configId' => $config->getId(),
            ...$summary->toArray(),
        ]);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    private function jsonNoStore(array $data, int $status = Response::HTTP_OK, array $headers = []): JsonResponse
    {
        $response = new JsonResponse($data, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
