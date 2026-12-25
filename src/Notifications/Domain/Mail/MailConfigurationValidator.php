<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\SharedKernel\Domain\Security\CronTokenHeaderMatcher;

final readonly class MailConfigurationValidator
{
    public const int MIN_RATE_LIMIT_PER_RUN = 1;
    public const int MAX_RATE_LIMIT_PER_RUN = 500;
    public const int MAX_RATE_LIMIT_PER_HOUR = 100000;
    public const int MAX_RATE_LIMIT_PER_DAY = 500000;
    private const array ALLOWED_ENCRYPTIONS = [
        MailTransportSettings::ENCRYPTION_TLS,
        MailTransportSettings::ENCRYPTION_SSL,
        MailTransportSettings::ENCRYPTION_NONE,
    ];

    public function validate(
        MailDriverType $driver,
        string $fromEmail,
        string $fromName,
        ?string $replyToEmail,
        MailTransportSettings $settings,
        MailSecretCredentials $secrets,
    ): MailConfigurationValidationResult {
        $errors = [];

        $trimmedFromEmail = trim($fromEmail);
        if (!$this->isValidEmail($trimmedFromEmail) || mb_strlen($trimmedFromEmail) > 180) {
            $errors[] = 'Bitte geben Sie eine gueltige Absender-E-Mail-Adresse (From) an.';
        }

        $trimmedFromName = trim($fromName);
        if ($trimmedFromName === '' || mb_strlen($trimmedFromName) > 120 || $this->containsControlChars($trimmedFromName)) {
            $errors[] = 'Bitte geben Sie einen gueltigen Absendernamen (max. 120 Zeichen) an.';
        }

        if ($replyToEmail !== null && trim($replyToEmail) !== '') {
            $trimmedReplyTo = trim($replyToEmail);
            if (!$this->isValidEmail($trimmedReplyTo) || mb_strlen($trimmedReplyTo) > 180) {
                $errors[] = 'Die optionale Reply-To-Adresse ist ungueltig.';
            }
        }

        match ($driver) {
            MailDriverType::Smtp => $this->validateSmtp($settings, $secrets, $errors),
            MailDriverType::SmtpOauth2 => $this->validateSmtpOauth2($settings, $secrets, $errors),
            MailDriverType::MicrosoftGraph => $this->validateMicrosoftGraph($settings, $secrets, $errors),
            MailDriverType::BrevoApi, MailDriverType::ResendApi => $this->validateApiKeyDriver($secrets, $errors),
            MailDriverType::Sendmail => null,
        };

        return new MailConfigurationValidationResult($errors);
    }

    /**
     * @return list<string>
     */
    public function validateRateLimitsAndCustomCron(
        MailScopeType $scopeType,
        int $rateLimitPerRun,
        int $rateLimitPerHour,
        int $rateLimitPerDay,
        bool $customCronEnabled,
        ?string $newCustomCronSecret,
        bool $hasEffectiveCustomCronSecret,
    ): array {
        $errors = [];

        if ($rateLimitPerRun < self::MIN_RATE_LIMIT_PER_RUN || $rateLimitPerRun > self::MAX_RATE_LIMIT_PER_RUN) {
            $errors[] = sprintf(
                'Das Versand-Limit pro Cron-Lauf muss zwischen %d und %d liegen.',
                self::MIN_RATE_LIMIT_PER_RUN,
                self::MAX_RATE_LIMIT_PER_RUN,
            );
        }

        if ($rateLimitPerHour < 0 || $rateLimitPerHour > self::MAX_RATE_LIMIT_PER_HOUR) {
            $errors[] = sprintf(
                'Das Stundenlimit muss zwischen 0 (unbegrenzt) und %d liegen.',
                self::MAX_RATE_LIMIT_PER_HOUR,
            );
        }

        if ($rateLimitPerDay < 0 || $rateLimitPerDay > self::MAX_RATE_LIMIT_PER_DAY) {
            $errors[] = sprintf(
                'Das Tageslimit muss zwischen 0 (unbegrenzt) und %d liegen.',
                self::MAX_RATE_LIMIT_PER_DAY,
            );
        }

        if ($rateLimitPerHour > 0 && $rateLimitPerDay > 0 && $rateLimitPerDay < $rateLimitPerHour) {
            $errors[] = 'Das Tageslimit darf nicht kleiner als das Stundenlimit sein.';
        }

        if ($scopeType !== MailScopeType::GlobalFallback) {
            if ($newCustomCronSecret !== null && trim($newCustomCronSecret) !== '') {
                $trimmedSecret = trim($newCustomCronSecret);
                if (
                    strlen($trimmedSecret) < CronTokenHeaderMatcher::MIN_TOKEN_LENGTH
                    || $this->containsControlChars($trimmedSecret)
                    || preg_match('/\s/', $trimmedSecret) === 1
                ) {
                    $errors[] = sprintf(
                        'Das Cron-Geheimnis muss mindestens %d Zeichen lang sein und darf keine Leer- oder Steuerzeichen enthalten.',
                        CronTokenHeaderMatcher::MIN_TOKEN_LENGTH,
                    );
                }
            }

            if ($customCronEnabled && !$hasEffectiveCustomCronSecret) {
                $errors[] = sprintf(
                    'Fuer einen eigenen Mail-Cronjob muss ein Cron-Geheimnis mit mindestens %d Zeichen hinterlegt werden.',
                    CronTokenHeaderMatcher::MIN_TOKEN_LENGTH,
                );
            }
        }

        return $errors;
    }

    public function isSafeHttpsEndpointUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || mb_strlen($trimmed) > 500 || $this->containsControlChars($trimmed)) {
            return false;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        return str_contains($host, '.');
    }

    /**
     * @param list<string> $errors
     */
    private function validateSmtp(
        MailTransportSettings $settings,
        MailSecretCredentials $secrets,
        array &$errors,
    ): void {
        $this->validateSmtpHostPortEncryption($settings, $errors);

        $hasUser = $settings->smtpUsername !== null && trim($settings->smtpUsername) !== '';
        $hasPass = $secrets->smtpPassword !== null && $secrets->smtpPassword !== '';

        if ($hasUser && !$hasPass) {
            $errors[] = 'Fuer SMTP mit Benutzername muss ein SMTP-Passwort hinterlegt werden.';
        }

        if ($hasPass && !$hasUser) {
            $errors[] = 'Fuer ein hinterlegtes SMTP-Passwort muss ein SMTP-Benutzername angegeben werden.';
        }
    }

    /**
     * @param list<string> $errors
     */
    private function validateSmtpOauth2(
        MailTransportSettings $settings,
        MailSecretCredentials $secrets,
        array &$errors,
    ): void {
        $this->validateSmtpHostPortEncryption($settings, $errors);

        if ($settings->smtpUsername === null || trim($settings->smtpUsername) === '' || $this->containsControlChars($settings->smtpUsername)) {
            $errors[] = 'Fuer SMTP mit OAuth2 (XOAUTH2) ist ein SMTP-Benutzername (Postfach) erforderlich.';
        }

        if ($settings->oauthTokenUrl === null || !$this->isSafeHttpsEndpointUrl($settings->oauthTokenUrl)) {
            $errors[] = 'Bitte geben Sie eine gueltige oeffentliche HTTPS-OAuth2-Token-URL an (keine localhost- oder privaten IP-Adressen).';
        }

        if ($settings->oauthClientId === null || trim($settings->oauthClientId) === '' || $this->containsControlChars($settings->oauthClientId)) {
            $errors[] = 'Fuer SMTP mit OAuth2 ist eine OAuth2 Client-ID erforderlich.';
        }

        if ($secrets->oauthClientSecret === null || $secrets->oauthClientSecret === '') {
            $errors[] = 'Fuer SMTP mit OAuth2 muss ein OAuth2 Client-Secret hinterlegt werden.';
        }

        $hasRefreshToken = $secrets->oauthRefreshToken !== null && $secrets->oauthRefreshToken !== '';
        $hasScope = $settings->oauthScope !== null && trim($settings->oauthScope) !== '';
        if (!$hasRefreshToken && !$hasScope) {
            $errors[] = 'Fuer SMTP mit OAuth2 muss entweder ein OAuth2 Refresh-Token oder ein OAuth2 Scope (Client-Credentials-Flow) angegeben werden.';
        }
    }

    /**
     * @param list<string> $errors
     */
    private function validateMicrosoftGraph(
        MailTransportSettings $settings,
        MailSecretCredentials $secrets,
        array &$errors,
    ): void {
        $hasTenantId = $settings->oauthTenantId !== null && trim($settings->oauthTenantId) !== '';
        $hasTokenUrl = $settings->oauthTokenUrl !== null && trim($settings->oauthTokenUrl) !== '';

        if (!$hasTenantId && !$hasTokenUrl) {
            $errors[] = 'Fuer Microsoft Graph ist entweder eine Azure/Entra Tenant-ID oder eine sichere HTTPS-Token-URL erforderlich.';
        }

        if ($hasTenantId && preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{1,120}$/', trim((string) $settings->oauthTenantId)) !== 1) {
            $errors[] = 'Die Azure/Entra Tenant-ID enthaelt ungueltige Zeichen.';
        }

        if ($hasTokenUrl && !$this->isSafeHttpsEndpointUrl((string) $settings->oauthTokenUrl)) {
            $errors[] = 'Die optionale OAuth2-Token-URL fuer Microsoft Graph muss eine sichere oeffentliche HTTPS-URL sein.';
        }

        if ($settings->oauthClientId === null || trim($settings->oauthClientId) === '' || $this->containsControlChars($settings->oauthClientId)) {
            $errors[] = 'Fuer Microsoft Graph ist eine Azure App Client-ID erforderlich.';
        }

        if ($secrets->oauthClientSecret === null || $secrets->oauthClientSecret === '') {
            $errors[] = 'Fuer Microsoft Graph muss ein Azure App Client-Secret hinterlegt werden.';
        }

        if ($settings->graphSenderUser !== null && trim($settings->graphSenderUser) !== '') {
            $sender = trim($settings->graphSenderUser);
            if (!$this->isValidEmail($sender) || mb_strlen($sender) > 180) {
                $errors[] = 'Das optionale Graph-Absenderpostfach (UPN / E-Mail) ist ungueltig.';
            }
        }
    }

    /**
     * @param list<string> $errors
     */
    private function validateApiKeyDriver(
        MailSecretCredentials $secrets,
        array &$errors,
    ): void {
        if ($secrets->apiKey === null || $secrets->apiKey === '') {
            $errors[] = 'Fuer den ausgewaehlten API-Provider muss ein API-Schluessel hinterlegt werden.';
        }
    }

    /**
     * @param list<string> $errors
     */
    private function validateSmtpHostPortEncryption(
        MailTransportSettings $settings,
        array &$errors,
    ): void {
        $host = trim((string) $settings->smtpHost);
        if ($host === '' || mb_strlen($host) > 255 || preg_match('/\s/', $host) === 1 || $this->containsControlChars($host)) {
            $errors[] = 'Bitte geben Sie einen gueltigen SMTP-Hostnamen an.';
        }

        if ($settings->smtpPort === null || $settings->smtpPort < 1 || $settings->smtpPort > 65535) {
            $errors[] = 'Bitte geben Sie einen gueltigen SMTP-Port (1 bis 65535) an.';
        }

        if (!in_array($settings->smtpEncryption, self::ALLOWED_ENCRYPTIONS, true)) {
            $errors[] = 'Die SMTP-Verschluesselung muss "tls" (STARTTLS), "ssl" (SMTPS) oder "none" sein.';
        }
    }

    private function isValidEmail(string $email): bool
    {
        if ($email === '' || $this->containsControlChars($email)) {
            return false;
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function containsControlChars(string $value): bool
    {
        return preg_match('/[\r\n\x00]/', $value) === 1;
    }
}
