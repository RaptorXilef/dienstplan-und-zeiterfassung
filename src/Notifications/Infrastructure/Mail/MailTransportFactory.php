<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Notifications\MailDriverType;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class MailTransportFactory
{
    /**
     * @var list<MailDriverSenderInterface>
     */
    private array $senders;

    /**
     * @param iterable<MailDriverSenderInterface> $senders
     */
    public function __construct(
        #[AutowireIterator('app.mail_driver_sender')]
        iterable $senders,
    ) {
        $list = [];
        foreach ($senders as $sender) {
            $list[] = $sender;
        }
        $this->senders = $list;
    }

    public function getSender(MailDriverType $driver): MailDriverSenderInterface
    {
        foreach ($this->senders as $sender) {
            if ($sender->supports($driver)) {
                return $sender;
            }
        }

        throw new \RuntimeException(sprintf('Kein Versand-Adapter fuer Treiber "%s" registriert.', $driver->value));
    }
}
