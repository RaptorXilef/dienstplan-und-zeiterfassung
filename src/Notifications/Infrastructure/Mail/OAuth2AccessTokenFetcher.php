<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Notifications\Domain\Mail\MailConfigurationValidator;
use App\Notifications\Domain\Mail\SecretSanitizer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OAuth2AccessTokenFetcher
{
    private const float TIMEOUT_SECONDS = 10.0;

    public function __construct(
        private HttpClientInterface $httpClient,
        private MailConfigurationValidator $validator,
        private SecretSanitizer $sanitizer,
    ) {
    }

    public function fetchAccessToken(
        string $tokenUrl,
        string $clientId,
        #[\SensitiveParameter]
        string $clientSecret,
        #[\SensitiveParameter]
        ?string $refreshToken = null,
        ?string $scope = null,
    ): string {
        $trimmedUrl = trim($tokenUrl);
        if (!$this->validator->isSafeHttpsEndpointUrl($trimmedUrl)) {
            throw new \RuntimeException('OAuth2-Token-URL wurde aus Sicherheitsgruenden abgelehnt (nur oeffentliche HTTPS-Endpunkte erlaubt).');
        }

        $body = [
            'client_id' => trim($clientId),
            'client_secret' => $clientSecret,
        ];

        $hasRefreshToken = $refreshToken !== null && $refreshToken !== '';
        if ($hasRefreshToken) {
            $body['grant_type'] = 'refresh_token';
            $body['refresh_token'] = $refreshToken;
            if ($scope !== null && trim($scope) !== '') {
                $body['scope'] = trim($scope);
            }
        } else {
            $body['grant_type'] = 'client_credentials';
            if ($scope !== null && trim($scope) !== '') {
                $body['scope'] = trim($scope);
            }
        }

        $secretsToScrub = array_values(array_filter(
            [$clientSecret, $refreshToken ?? ''],
            static fn (string $value): bool => $value !== '',
        ));

        try {
            $response = $this->httpClient->request('POST', $trimmedUrl, [
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'body' => $body,
                'timeout' => self::TIMEOUT_SECONDS,
            ]);

            $statusCode = $response->getStatusCode();
            $rawContent = $response->getContent(false);
        } catch (\Throwable $exception) {
            $safeMessage = $this->sanitizer->sanitizeErrorMessage($exception->getMessage(), $secretsToScrub);

            throw new \RuntimeException(sprintf('OAuth2-Token-Abruf fehlgeschlagen: %s', $safeMessage), 0, $exception);
        }

        $decoded = json_decode($rawContent, true);
        if ($statusCode < 200 || $statusCode >= 300) {
            $errorDetail = '';
            if (is_array($decoded)) {
                $errorCode = is_string($decoded['error'] ?? null) ? $decoded['error'] : '';
                $errorDesc = is_string($decoded['error_description'] ?? null) ? $decoded['error_description'] : '';
                $errorDetail = trim($errorCode.' '.$errorDesc);
            }
            $safeDetail = $this->sanitizer->sanitizeErrorMessage(
                $errorDetail !== '' ? $errorDetail : sprintf('HTTP-Status %d', $statusCode),
                $secretsToScrub,
            );

            throw new \RuntimeException(sprintf('OAuth2-Token-Endpunkt antwortete mit HTTP %d: %s', $statusCode, $safeDetail));
        }

        if (!is_array($decoded) || !is_string($decoded['access_token'] ?? null) || trim($decoded['access_token']) === '') {
            throw new \RuntimeException('OAuth2-Token-Antwort enthielt kein gueltiges access_token.');
        }

        return trim($decoded['access_token']);
    }
}
