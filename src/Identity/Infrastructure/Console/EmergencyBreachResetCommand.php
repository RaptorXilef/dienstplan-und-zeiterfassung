<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:security:emergency-breach-reset',
    description: 'Emergency breach response: clear TOTP secrets and recovery codes (and optionally passkeys) for affected users.',
)]
final class EmergencyBreachResetCommand extends Command
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserPasskeyRepositoryInterface $passkeyRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly SecurityAuditLogger $auditLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'confirm-breach-reset',
                null,
                InputOption::VALUE_NONE,
                'Required confirmation flag to execute the destructive emergency MFA reset',
            )
            ->addOption(
                'only-admins',
                null,
                InputOption::VALUE_NONE,
                'Restrict the reset to global admins (ROLE_SUPER_ADMIN and ROLE_ADMIN) instead of all users',
            )
            ->addOption(
                'include-passkeys',
                null,
                InputOption::VALUE_NONE,
                'Also delete stored WebAuthn passkey public keys (preserved by default)',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Emergency Breach MFA Reset');

        if (!(bool) $input->getOption('confirm-breach-reset')) {
            $io->error('Sicherheitsabfrage: Dieser Befehl loescht gespeicherte TOTP-Secrets und Wiederherstellungscodes. Bitte explizit mit --confirm-breach-reset bestaetigen.');

            return Command::FAILURE;
        }

        $onlyAdmins = (bool) $input->getOption('only-admins');
        $includePasskeys = (bool) $input->getOption('include-passkeys');

        $allUsers = $this->userRepository->findAllOrdered();
        $targetUsers = array_values(array_filter(
            $allUsers,
            static fn ($user): bool => !$onlyAdmins || $user->isSystemAdmin(),
        ));

        $totpResetCount = 0;
        $deletedPasskeysCount = 0;

        $this->entityManager->wrapInTransaction(function () use (
            $targetUsers,
            $onlyAdmins,
            $includePasskeys,
            &$totpResetCount,
            &$deletedPasskeysCount,
        ): void {
            foreach ($targetUsers as $user) {
                if ($user->isTotpEnabled() || $user->getTotpSecretEncrypted() !== null || $user->remainingRecoveryCodeCount() > 0) {
                    $user->resetMfaState();
                    ++$totpResetCount;
                }

                if ($includePasskeys) {
                    $deletedPasskeysCount += $this->passkeyRepository->deleteAllForUser($user->getId());
                }
            }

            $this->entityManager->flush();

            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::EmergencyBreachMfaReset,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'scope' => $onlyAdmins ? 'admins_only' : 'all_users',
                    'targeted_users' => count($targetUsers),
                    'totp_reset_count' => $totpResetCount,
                    'include_passkeys' => $includePasskeys,
                    'deleted_passkeys_count' => $deletedPasskeysCount,
                    'source' => 'cli',
                ],
            );
        });

        $io->success(sprintf(
            'Notfall-MFA-Reset ausgefuehrt (%s): %d TOTP-Konfiguration(en) geloescht, %d Passkey(s) geloescht.',
            $onlyAdmins ? 'nur globale Admins' : 'alle Benutzer',
            $totpResetCount,
            $deletedPasskeysCount,
        ));

        $io->section('Erforderliche Nacharbeiten nach Sicherheitsvorfall');
        $io->listing([
            '1. APP_SECRET in .env.prod.local sofort neu erzeugen (beendet alle aktiven Sitzungen und CSRF-Tokens): php -r "echo bin2hex(random_bytes(16));"',
            '2. APP_ENCRYPTION_KEY in .env.prod.local neu erzeugen und APP_ENCRYPTION_KEY_PREVIOUS entfernen: php -r "echo bin2hex(random_bytes(32));"',
            '3. Produktions-Cache leeren: php bin/console cache:clear --env=prod',
            '4. Betroffene Nutzer informieren, ihre Authenticator-App beim naechsten Login neu einzurichten (Pflicht-MFA-Rollen werden automatisch zur Neueinrichtung geleitet).',
        ]);

        return Command::SUCCESS;
    }
}
