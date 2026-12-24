<?php

namespace App\Command;

use App\Service\ApiUsage\ApiUsageRecorder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:api-usage:purge',
    description: 'Delete hourly API usage counters older than the retention period',
)]
class ApiUsagePurgeCommand extends Command
{
    public const DEFAULT_DAYS = 90;

    public function __construct(
        private readonly ApiUsageRecorder $recorder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Keep this many days of counters', (string) self::DEFAULT_DAYS)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the rows, delete nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = (int) $input->getOption('days');
        if ($days < 1) {
            $io->error('--days must be at least 1.');

            return Command::INVALID;
        }

        $cutoff = new \DateTimeImmutable('-' . $days . ' days', new \DateTimeZone('UTC'));

        if ($input->getOption('dry-run')) {
            $io->info(sprintf('%d counter rows are older than %s UTC. Nothing deleted (dry run).', $this->recorder->countBefore($cutoff), $cutoff->format('Y-m-d H:00')));

            return Command::SUCCESS;
        }

        $io->info(sprintf('Deleted %d counter rows older than %s UTC.', $this->recorder->purgeBefore($cutoff), $cutoff->format('Y-m-d H:00')));

        return Command::SUCCESS;
    }
}
