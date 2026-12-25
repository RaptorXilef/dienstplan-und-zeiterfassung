<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Console;

use App\Notifications\Application\Mail\MailOutboxProcessor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:mail:process-outbox',
    description: 'Process pending emails in mail_outbox with priorities, per-config rate limits, retries, and retention cleanup.',
)]
final class ProcessMailOutboxCommand extends Command
{
    public function __construct(
        private readonly MailOutboxProcessor $processor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'config-id',
                null,
                InputOption::VALUE_REQUIRED,
                'Process ONLY rows belonging to a single mail_configurations.id (UUID).',
            )
            ->addOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Optional maximum number of messages to claim in this run.',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Inspect due messages and rate limits without sending or modifying the database.',
            )
            ->addOption(
                'no-purge',
                null,
                InputOption::VALUE_NONE,
                'Skip automatic cleanup of completed (sent/failed) rows older than 30 days.',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $rawConfigId = $input->getOption('config-id');
        $configId = is_string($rawConfigId) && trim($rawConfigId) !== '' ? trim($rawConfigId) : null;

        $rawLimit = $input->getOption('limit');
        $limit = null;
        if (is_string($rawLimit) && trim($rawLimit) !== '') {
            if (!ctype_digit(trim($rawLimit)) || (int) trim($rawLimit) < 1) {
                $io->error('Option --limit muss eine positive Ganzzahl >= 1 sein.');

                return Command::INVALID;
            }
            $limit = (int) trim($rawLimit);
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $purge = !(bool) $input->getOption('no-purge');

        $io->title($dryRun ? 'Mail Outbox Processing (Dry-Run)' : 'Mail Outbox Processing');

        $summary = $configId !== null
            ? $this->processor->processConfig($configId, limitOverride: $limit, dryRun: $dryRun, purge: false)
            : $this->processor->processGlobal(limitOverride: $limit, dryRun: $dryRun, purge: $purge);

        $io->definitionList(
            ['Mode' => $dryRun ? 'dry-run (read-only)' : 'live'],
            ['Scope' => $configId !== null ? 'single-config ('.$configId.')' : 'global (custom_cron_enabled = false)'],
            ['Reclaimed stale locks' => (string) $summary->reclaimedLocks],
            ['Claimed' => (string) $summary->claimed],
            ['Sent' => (string) $summary->sent],
            ['Scheduled for retry' => (string) $summary->retried],
            ['Permanently failed' => (string) $summary->failed],
            ['Deferred by rate limits' => (string) $summary->rateLimited],
            ['Purged (>30 days)' => (string) $summary->purged],
        );

        $io->success(sprintf(
            'Mail-Outbox-Lauf abgeschlossen: %d gesendet, %d erneut eingeplant, %d fehlgeschlagen, %d gedrosselt, %d bereinigt.',
            $summary->sent,
            $summary->retried,
            $summary->failed,
            $summary->rateLimited,
            $summary->purged,
        ));

        return Command::SUCCESS;
    }
}
