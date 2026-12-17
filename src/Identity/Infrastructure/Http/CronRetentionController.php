<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Retention\ProcessAccountRetentionCommand;
use App\Identity\Application\Retention\ProcessAccountRetentionHandler;
use App\Identity\Application\SystemOperations\CronRateLimiterInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\SystemOperations\CronTokenPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CronRetentionController extends AbstractController
{
    private readonly string $configuredToken;

    public function __construct(
        private readonly CronTokenPolicy $cronTokenPolicy,
        private readonly CronRateLimiterInterface $rateLimiter,
        private readonly ProcessAccountRetentionHandler $retentionHandler,
        private readonly SecurityAuditLogger $auditLogger,
        #[Autowire('%env(default::APP_CRON_TOKEN)%')]
        ?string $configuredToken = null,
    ) {
        $this->configuredToken = $configuredToken ?? '';
    }

    #[Route('/cron/account-retention', name: 'app_cron_account_retention', methods: ['POST'])]
    public function accountRetention(Request $request): JsonResponse
    {
        if (!$this->cronTokenPolicy->isConfigured($this->configuredToken)) {
            return $this->jsonNoStore(
                [
                    'status' => 'unavailable',
                    'error' => 'Cron endpoint is not configured.',
                ],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimit = $this->rateLimiter->check($clientIp);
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

        $authorized = $this->cronTokenPolicy->authorizeHeaders(
            configuredToken: $this->configuredToken,
            authorizationHeader: $request->headers->get('Authorization'),
            cronTokenHeader: $request->headers->get('X-Cron-Token'),
        );

        if (!$authorized) {
            $this->rateLimiter->recordFailure($clientIp);
            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::CronTokenRejected,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'endpoint' => '/cron/account-retention',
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

        $this->rateLimiter->reset($clientIp);

        $jsonPayload = $this->decodeOptionalJsonBody($request);
        if ($jsonPayload === null) {
            return $this->jsonNoStore(
                [
                    'status' => 'error',
                    'error' => 'Invalid JSON payload',
                ],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $dryRun = $this->extractDryRunFlag($request, $jsonPayload);

        $result = $this->retentionHandler->handle(new ProcessAccountRetentionCommand(
            dryRun: $dryRun,
            source: 'cron_api',
            actor: null,
            clientIp: $clientIp,
        ));

        return $this->jsonNoStore([
            'status' => 'ok',
            'dryRun' => $result->dryRun,
            'evaluatedDate' => $result->evaluatedDate,
            'lockedCount' => $result->lockedCount,
            'anonymizedCount' => $result->anonymizedCount,
            'alreadyProcessedCount' => $result->alreadyProcessedCount,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeOptionalJsonBody(Request $request): ?array
    {
        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
        $rawBody = trim($request->getContent());
        if ($rawBody === '' || !str_contains($contentType, 'application/json')) {
            return [];
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $jsonPayload
     */
    private function extractDryRunFlag(Request $request, array $jsonPayload): bool
    {
        $headerDryRun = $request->headers->get('X-Cron-Dry-Run');
        if (is_string($headerDryRun) && trim($headerDryRun) !== '') {
            return filter_var($headerDryRun, FILTER_VALIDATE_BOOLEAN);
        }

        if ($request->request->has('dry_run')) {
            return filter_var($request->request->get('dry_run'), FILTER_VALIDATE_BOOLEAN);
        }

        if ($request->query->has('dry_run')) {
            return filter_var($request->query->get('dry_run'), FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('dry_run', $jsonPayload)) {
            $bodyValue = $jsonPayload['dry_run'];

            return is_bool($bodyValue) ? $bodyValue : filter_var($bodyValue, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    private function jsonNoStore(array $data, int $status = Response::HTTP_OK, array $headers = []): JsonResponse
    {
        $response = new JsonResponse($data, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
