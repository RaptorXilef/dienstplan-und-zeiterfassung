<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Domain\SecurityAuditAction;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:user:create-superadmin',
    description: 'Create an initial global ROLE_SUPER_ADMIN user account safely.',
)]
final class CreateSuperAdminUserCommand extends Command
{
    public function __construct(
        private readonly CreateUserHandler $createUserHandler,
        private readonly SecurityAuditLogger $auditLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Superadmin email address')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Initial password (min. 10 characters; prompted hidden if omitted)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $emailOption = $input->getOption('email');
        $email = is_string($emailOption) && trim($emailOption) !== ''
            ? trim($emailOption)
            : (string) $io->ask('E-Mail-Adresse fuer Superadmin');

        $nameOption = $input->getOption('name');
        $displayName = is_string($nameOption) && trim($nameOption) !== ''
            ? trim($nameOption)
            : (string) $io->ask('Anzeigename', 'Superadmin');

        $passwordOption = $input->getOption('password');
        if (is_string($passwordOption) && $passwordOption !== '') {
            $password = $passwordOption;
        } else {
            if (!$input->isInteractive()) {
                $io->error('In non-interactive mode, --password must be provided explicitly.');

                return Command::FAILURE;
            }

            $password = (string) $io->askHidden('Passwort (mindestens 10 Zeichen)');
            $confirmation = (string) $io->askHidden('Passwort bestaetigen');

            if ($password !== $confirmation) {
                $io->error('Die eingegebenen Passwoerter stimmen nicht ueberein.');

                return Command::FAILURE;
            }
        }

        try {
            $superAdmin = $this->createUserHandler->handle(new CreateUserCommand(
                email: $email,
                displayName: $displayName,
                plainPassword: $password,
                role: UserRole::SuperAdmin,
                facilityId: null,
            ));

            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::CliSuperAdminCreated,
                targetType: 'user',
                targetId: $superAdmin->getIdString(),
                metadata: [
                    'email' => $superAdmin->getEmail(),
                    'role' => $superAdmin->highestRole()->value,
                    'source' => 'cli',
                ],
            );
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Superadmin "%s" (%s) wurde mit ID %s angelegt.', $superAdmin->getDisplayName(), $superAdmin->getEmail(), $superAdmin->getIdString()));

        return Command::SUCCESS;
    }
}
