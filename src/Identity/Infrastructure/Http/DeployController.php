<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\SystemOperations\DeployMaintenanceCommand;
use App\Identity\Application\SystemOperations\DeployMaintenanceMode;
use App\Identity\Application\SystemOperations\DeployMaintenanceResult;
use App\Identity\Application\SystemOperations\DeployMaintenanceSource;
use App\Identity\Application\SystemOperations\DeployRateLimiterInterface;
use App\Identity\Application\SystemOperations\ExecuteDeployMaintenanceHandler;
use App\Identity\Domain\SystemOperations\DeployTokenPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class DeployController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'deploy_maintenance';

    private readonly string $configuredToken;

    public function __construct(
        private readonly DeployTokenPolicy $deployTokenPolicy,
        private readonly DeployRateLimiterInterface $rateLimiter,
        private readonly ExecuteDeployMaintenanceHandler $maintenanceHandler,
        #[Autowire(param: 'kernel.environment')]
        private readonly string $appEnv,
        #[Autowire('%env(default::APP_DEPLOY_TOKEN)%')]
        ?string $configuredToken = null,
    ) {
        $this->configuredToken = $configuredToken ?? '';
    }

    #[Route('/deploy/migrate', name: 'app_deploy_migrate', methods: ['POST'])]
    public function migrateApi(Request $request): JsonResponse
    {
        $this->assertDeployEnabled();

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimit = $this->rateLimiter->check($clientIp);
        if (!$rateLimit->allowed) {
            return $this->jsonNoStore(
                [
                    'ok' => false,
                    'error' => 'Too Many Requests',
                    'retry_after' => $rateLimit->retryAfterSeconds,
                ],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $rateLimit->retryAfterSeconds],
            );
        }

        $submittedToken = $this->extractApiToken($request);
        if (!$this->deployTokenPolicy->matches($this->configuredToken, $submittedToken, $this->appEnv)) {
            $this->rateLimiter->recordFailure($clientIp);
            $this->maintenanceHandler->recordRejectedToken(DeployMaintenanceSource::Api, $clientIp);

            return $this->jsonNoStore(
                [
                    'ok' => false,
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
                    'ok' => false,
                    'error' => 'Invalid JSON payload',
                ],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $dryRun = $this->extractBoolFlag($request, $jsonPayload, 'dry_run');
        $skipCacheClear = $this->extractBoolFlag($request, $jsonPayload, 'skip_cache_clear');

        try {
            $mode = $dryRun
                ? DeployMaintenanceMode::StatusPreview
                : DeployMaintenanceMode::MigrateAndClearCache;

            $result = $this->maintenanceHandler->handle(new DeployMaintenanceCommand(
                mode: $mode,
                source: DeployMaintenanceSource::Api,
                skipCacheClear: $skipCacheClear,
                clientIp: $clientIp,
            ));

            if (!$result->databaseReachable) {
                return $this->jsonNoStore(
                    [
                        'ok' => false,
                        'error' => 'Database connection failed',
                    ],
                    Response::HTTP_INTERNAL_SERVER_ERROR,
                );
            }

            return $this->jsonNoStore([
                'ok' => true,
                'dry_run' => $dryRun,
                'executed_migrations' => $result->executedMigrations,
                'executed_count' => $result->executedCount,
                'pending_migrations' => $result->pendingVersionsAfter,
                'pending_count_after' => $result->pendingCountAfter,
                'cache_cleared' => $result->cacheCleared,
                'timestamp' => $result->timestamp->format(\DateTimeInterface::ATOM),
            ]);
        } catch (\Throwable) {
            return $this->jsonNoStore(
                [
                    'ok' => false,
                    'error' => 'Deploy maintenance failed. Please check server logs and database configuration.',
                ],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    #[Route('/deploy', name: 'app_deploy_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->assertDeployEnabled();

        return $this->renderDeployPage();
    }

    #[Route('/deploy', name: 'app_deploy_execute', methods: ['POST'])]
    public function execute(Request $request): Response
    {
        $this->assertDeployEnabled();

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            return $this->renderDeployPage(
                errorMessage: 'Ungueltiges Sicherheits-Token (CSRF). Bitte laden Sie die Seite neu und versuchen Sie es erneut.',
                statusCode: Response::HTTP_BAD_REQUEST,
            );
        }

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimit = $this->rateLimiter->check($clientIp);
        if (!$rateLimit->allowed) {
            return $this->renderDeployPage(
                errorMessage: sprintf(
                    'Zu viele fehlgeschlagene Versuche. Bitte warten Sie %d Sekunden und versuchen Sie es erneut.',
                    $rateLimit->retryAfterSeconds,
                ),
                statusCode: Response::HTTP_TOO_MANY_REQUESTS,
                headers: ['Retry-After' => (string) $rateLimit->retryAfterSeconds],
            );
        }

        $submittedToken = trim($request->request->getString('deploy_token'));
        if (!$this->deployTokenPolicy->matches($this->configuredToken, $submittedToken, $this->appEnv)) {
            $this->rateLimiter->recordFailure($clientIp);
            $this->maintenanceHandler->recordRejectedToken(DeployMaintenanceSource::Browser, $clientIp);

            return $this->renderDeployPage(
                errorMessage: 'Das angegebene Deploy-Token ist ungueltig.',
                statusCode: Response::HTTP_UNAUTHORIZED,
            );
        }

        $this->rateLimiter->reset($clientIp);

        $mode = DeployMaintenanceMode::tryFrom($request->request->getString('action'));
        if ($mode === null) {
            return $this->renderDeployPage(
                errorMessage: 'Unbekannte Wartungsaktion ausgewaehlt.',
                statusCode: Response::HTTP_BAD_REQUEST,
            );
        }

        try {
            $result = $this->maintenanceHandler->handle(new DeployMaintenanceCommand(
                mode: $mode,
                source: DeployMaintenanceSource::Browser,
                skipCacheClear: false,
                clientIp: $clientIp,
            ));

            return $this->renderDeployPage(
                result: $result,
                successMessage: $this->buildSuccessMessage($result),
            );
        } catch (\Throwable) {
            return $this->renderDeployPage(
                errorMessage: 'Bei der Ausfuehrung der Wartungsaktion ist ein Fehler aufgetreten. Bitte pruefen Sie die Datenbankverbindung und Server-Logs.',
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    private function assertDeployEnabled(): void
    {
        if (!$this->deployTokenPolicy->isEnabled($this->configuredToken, $this->appEnv)) {
            throw new NotFoundHttpException('Not Found');
        }
    }

    private function extractApiToken(Request $request): string
    {
        $headerToken = $request->headers->get('X-Deploy-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        $authHeader = $request->headers->get('Authorization');
        if (is_string($authHeader) && preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authHeader, $matches) === 1) {
            return trim($matches[1]);
        }

        return '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeOptionalJsonBody(Request $request): ?array
    {
        $rawBody = trim($request->getContent());
        if ($rawBody === '') {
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
    private function extractBoolFlag(Request $request, array $jsonPayload, string $key): bool
    {
        if ($request->query->has($key)) {
            $queryValue = $request->query->get($key);

            return filter_var($queryValue, FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists($key, $jsonPayload)) {
            $bodyValue = $jsonPayload[$key];
            if (is_bool($bodyValue)) {
                return $bodyValue;
            }

            return filter_var($bodyValue, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    private function buildSuccessMessage(DeployMaintenanceResult $result): string
    {
        if ($result->mode === DeployMaintenanceMode::StatusPreview) {
            return $result->databaseReachable
                ? 'Status-Vorschau erfolgreich geladen. Es wurden keine Aenderungen vorgenommen.'
                : 'Status-Vorschau geladen, aber die Datenbank ist derzeit nicht erreichbar.';
        }

        if ($result->mode === DeployMaintenanceMode::ClearCacheOnly) {
            return 'Der Anwendungs-Cache wurde erfolgreich geleert.';
        }

        if ($result->executedCount === 0) {
            return 'Datenbank ist bereits auf dem neuesten Migrationsstand. Der Anwendungs-Cache wurde geleert.';
        }

        return sprintf(
            '%d Datenbank-Migration(en) erfolgreich ausgefuehrt und Anwendungs-Cache geleert.',
            $result->executedCount,
        );
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    private function jsonNoStore(array $data, int $status = Response::HTTP_OK, array $headers = []): JsonResponse
    {
        $response = new JsonResponse($data, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    private function renderDeployPage(
        ?DeployMaintenanceResult $result = null,
        ?string $successMessage = null,
        ?string $errorMessage = null,
        int $statusCode = Response::HTTP_OK,
        array $headers = [],
    ): Response {
        $response = $this->render(
            'identity/deploy.html.twig',
            [
                'csrfTokenId' => self::CSRF_TOKEN_ID,
                'result' => $result,
                'successMessage' => $successMessage,
                'errorMessage' => $errorMessage,
            ],
            new Response(status: $statusCode, headers: $headers),
        );
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
