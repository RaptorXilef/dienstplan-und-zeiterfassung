<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Application\Retention\ProcessAccountRetentionCommand as ProcessAccountRetentionRequest;
use App\Identity\Application\Retention\ProcessAccountRetentionHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:identity:process-retention',
    description: 'Finalize expired user accounts (access_end_date) and anonymize deactivated accounts due for DSGVO retention cleanup.',
)]
final class ProcessAccountRetentionCommand extends Command
{
    public function __construct(
        private readonly ProcessAccountRetentionHandler $handler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Evaluate due accounts without writing any changes to the database',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $io->title($dryRun ? 'Account Retention Check (Dry-Run)' : 'Account Retention Processing');

        $result = $this->handler->handle(new ProcessAccountRetentionRequest(
            dryRun: $dryRun,
            source: 'cli',
            actor: null,
        ));

        $io->definitionList(
            ['Evaluated date' => $result->evaluatedDate],
            ['Mode' => $result->dryRun ? 'dry-run (read-only)' : 'live'],
            ['Expired accounts locked' => (string) $result->lockedCount],
            ['Accounts anonymized' => (string) $result->anonymizedCount],
            ['Already anonymized' => (string) $result->alreadyProcessedCount],
            ['Active accounts with future exit date' => (string) $result->scheduledExitCount],
            ['Locked accounts waiting for deletion date' => (string) $result->pendingDeletionCount],
        );

        if ($result->dryRun) {
            $io->success(sprintf(
                'Dry-Run abgeschlossen (%s): %d Konto/Konten wuerden gesperrt, %d wuerden anonymisiert.',
                $result->evaluatedDate,
                $result->lockedCount,
                $result->anonymizedCount,
            ));
        } else {
            $io->success(sprintf(
                'Aufbewahrungspruefung abgeschlossen (%s): %d Konto/Konten gesperrt, %d anonymisiert.',
                $result->evaluatedDate,
                $result->lockedCount,
                $result->anonymizedCount,
            ));
        }

        return Command::SUCCESS;
    }
}
