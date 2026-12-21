<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Contracts\Security\SecretEncryptionException;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyCommand as RotateEncryptionKeyRequest;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:security:rotate-encryption-key',
    description: 'Re-encrypt stored TOTP secrets from the previous encryption key (or legacy APP_SECRET) to the active APP_ENCRYPTION_KEY.',
)]
final class RotateEncryptionKeyCommand extends Command
{
    public function __construct(
        private readonly RotateEncryptionKeyHandler $handler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'old-key',
                null,
                InputOption::VALUE_REQUIRED,
                'Explicit previous encryption key (optional; falls back to APP_ENCRYPTION_KEY_PREVIOUS / APP_SECRET)',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Inspect secrets and report how many would be re-encrypted without modifying the database',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('TOTP Encryption Key Rotation');

        $oldKeyOption = $input->getOption('old-key');
        $oldKey = is_string($oldKeyOption) && trim($oldKeyOption) !== '' ? trim($oldKeyOption) : null;
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $result = $this->handler->handle(new RotateEncryptionKeyRequest(
                actor: null,
                oldKey: $oldKey,
                dryRun: $dryRun,
                source: 'cli',
            ));
        } catch (SecretEncryptionException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if (!$result->usesDedicatedEncryptionKey) {
            $io->note('APP_ENCRYPTION_KEY ist derzeit leer; der aktive Schluessel faellt auf APP_SECRET zurueck. Fuer den Produktivbetrieb sollte ein eigener APP_ENCRYPTION_KEY gesetzt werden.');
        }

        if ($result->totalInspected === 0) {
            $io->info('Keine gespeicherten TOTP-Secrets in der Datenbank gefunden.');

            return Command::SUCCESS;
        }

        if ($result->dryRun) {
            $io->success(sprintf(
                'Dry-Run abgeschlossen: %d Secret(s) wuerden neu verschluesselt, %d bereits aktuell (gesamt %d).',
                $result->rotatedCount,
                $result->alreadyCurrentCount,
                $result->totalInspected,
            ));

            return Command::SUCCESS;
        }

        $io->success(sprintf(
            'Schluesselrotation erfolgreich: %d Secret(s) neu verschluesselt, %d bereits aktuell (gesamt %d).',
            $result->rotatedCount,
            $result->alreadyCurrentCount,
            $result->totalInspected,
        ));

        $io->section('Naechste Schritte');
        $io->listing([
            '1. Pruefen Sie die Anmeldung mit einem bestehenden Authenticator-Code.',
            '2. Entfernen oder leeren Sie anschliessend APP_ENCRYPTION_KEY_PREVIOUS in .env.prod.local.',
            '3. Leeren Sie den Produktions-Cache (php bin/console cache:clear --env=prod).',
        ]);

        return Command::SUCCESS;
    }
}
