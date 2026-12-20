<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Infrastructure\Mail\MailDriverSenderInterface;

final class CapturingMailSender implements MailDriverSenderInterface
{
    private static bool $enabled = false;
    private static ?string $failureMessage = null;

    /**
     * @var list<array{config: MailConfigurationSnapshot, message: OutboundEmailMessage}>
     */
    private static array $captured = [];

    public static function enable(): void
    {
        self::$enabled = true;
        self::$failureMessage = null;
        self::$captured = [];
    }

    public static function resetAndDisable(): void
    {
        self::$enabled = false;
        self::$failureMessage = null;
        self::$captured = [];
    }

    public static function clearCaptured(): void
    {
        self::$captured = [];
    }

    public static function failWith(?string $errorMessage): void
    {
        self::$failureMessage = $errorMessage;
    }

    /**
     * @phpstan-impure
     *
     * @return list<array{config: MailConfigurationSnapshot, message: OutboundEmailMessage}>
     */
    public static function captured(): array
    {
        return self::$captured;
    }

    /**
     * @phpstan-impure
     *
     * @return list<OutboundEmailMessage>
     */
    public static function capturedMessages(): array
    {
        return array_map(
            static fn (array $entry): OutboundEmailMessage => $entry['message'],
            self::$captured,
        );
    }

    public function supports(MailDriverType $driver): bool
    {
        return self::$enabled;
    }

    public function send(
        MailConfigurationSnapshot $config,
        MailSecretCredentials $secrets,
        OutboundEmailMessage $message,
    ): void {
        if (self::$failureMessage !== null) {
            throw new \RuntimeException(self::$failureMessage);
        }

        self::$captured[] = [
            'config' => $config,
            'message' => $message,
        ];
    }
}
