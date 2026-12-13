<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Domain\SecurityAuditAction;
use Doctrine\ORM\EntityManagerInterface;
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
        private readonly UserRepositoryInterface $userRepository,
        private readonly SecretCipherInterface $secretCipher,
        private readonly EntityManagerInterface $entityManager,
        private readonly SecurityAuditLogger $auditLogger,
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

        if (!$this->secretCipher->usesDedicatedEncryptionKey()) {
            $io->note('APP_ENCRYPTION_KEY ist derzeit leer; der aktive Schluessel faellt auf APP_SECRET zurueck. Fuer den Produktivbetrieb sollte ein eigener APP_ENCRYPTION_KEY gesetzt werden.');
        }

        $oldKeyOption = $input->getOption('old-key');
        $cipher = is_string($oldKeyOption) && trim($oldKeyOption) !== ''
            ? $this->secretCipher->withPreviousKey(trim($oldKeyOption))
            : $this->secretCipher;

        $dryRun = (bool) $input->getOption('dry-run');
        $users = $this->userRepository->findAllWithEncryptedTotpSecret();
        $totalInspected = count($users);

        if ($totalInspected === 0) {
            $io->info('Keine gespeicherten TOTP-Secrets in der Datenbank gefunden.');

            return Command::SUCCESS;
        }

        /** @var list<array{user: \App\Identity\Infrastructure\Persistence\Entity\UserEntity, newCiphertext: string}> $pendingUpdates */
        $pendingUpdates = [];
        $alreadyCurrentCount = 0;

        foreach ($users as $user) {
            $encryptedSecret = $user->getTotpSecretEncrypted();
            if ($encryptedSecret === null) {
                continue;
            }

            try {
                $decrypted = $cipher->decryptWithKeyStatus($encryptedSecret);
            } catch (SecretCipherException $exception) {
                $io->error(sprintf(
                    'Entschluesselung fuer Benutzer-ID %s fehlgeschlagen: %s. Abbruch ohne Datenbankaenderung.',
                    $user->getIdString(),
                    $exception->getMessage(),
                ));

                return Command::FAILURE;
            }

            if (!$decrypted->needsReEncryption) {
                ++$alreadyCurrentCount;
                continue;
            }

            $pendingUpdates[] = [
                'user' => $user,
                'newCiphertext' => $cipher->encrypt($decrypted->plaintext),
            ];
        }

        $rotatedCount = count($pendingUpdates);

        if ($dryRun) {
            $io->success(sprintf(
                'Dry-Run abgeschlossen: %d Secret(s) wuerden neu verschluesselt, %d bereits aktuell (gesamt %d).',
                $rotatedCount,
                $alreadyCurrentCount,
                $totalInspected,
            ));

            return Command::SUCCESS;
        }

        $this->entityManager->wrapInTransaction(function () use ($pendingUpdates, $rotatedCount, $alreadyCurrentCount, $totalInspected): void {
            foreach ($pendingUpdates as $update) {
                $update['user']->replaceTotpSecretEncrypted($update['newCiphertext']);
            }

            $this->entityManager->flush();

            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::EncryptionKeyRotated,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'rotated_count' => $rotatedCount,
                    'already_current_count' => $alreadyCurrentCount,
                    'total_inspected' => $totalInspected,
                    'source' => 'cli',
                ],
            );
        });

        $io->success(sprintf(
            'Schluesselrotation erfolgreich: %d Secret(s) neu verschluesselt, %d bereits aktuell (gesamt %d).',
            $rotatedCount,
            $alreadyCurrentCount,
            $totalInspected,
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
