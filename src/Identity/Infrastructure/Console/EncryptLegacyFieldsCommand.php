<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Contracts\Security\SecretEncryptionException;
use App\Identity\Application\SystemOperations\EncryptLegacyDatabaseFieldsCommand;
use App\Identity\Application\SystemOperations\EncryptLegacyDatabaseFieldsHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:security:encrypt-legacy-fields',
    description: 'Encrypt remaining pre-14F plaintext database fields into AES-256-GCM v2 format using the active APP_ENCRYPTION_KEY.',
)]
final class EncryptLegacyFieldsCommand extends Command
{
    public function __construct(
        private readonly EncryptLegacyDatabaseFieldsHandler $handler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Inspect sensitive database fields and report how many legacy plaintext fields remain without modifying the database',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Selective Database Field Encryption (Legacy Plaintext Backfill)');

        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $result = $this->handler->handle(new EncryptLegacyDatabaseFieldsCommand(
                actor: null,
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

        if ($result->encryptedCount === 0) {
            $io->success(sprintf(
                'Alle sensiblen Datenbankfelder vollstaendig v2-verschluesselt (%d geprueft).',
                $result->totalInspected,
            ));

            return Command::SUCCESS;
        }

        if ($result->dryRun) {
            $io->success(sprintf(
                'Dry-Run abgeschlossen: %d Alt-Felder im Klartext gefunden (%d Feld(er) insgesamt wuerden verschluesselt, %d bereits aktuell, gesamt %d).',
                $result->legacyPlaintextCount,
                $result->encryptedCount,
                $result->alreadyEncryptedCount,
                $result->totalInspected,
            ));

            return Command::SUCCESS;
        }

        $io->success(sprintf(
            'Nachverschluesselung erfolgreich: %d Feld(er) in v2-Format verschluesselt (davon %d Klartext-Alt-Felder, %d bereits aktuell, gesamt %d).',
            $result->encryptedCount,
            $result->legacyPlaintextCount,
            $result->alreadyEncryptedCount,
            $result->totalInspected,
        ));

        return Command::SUCCESS;
    }
}
