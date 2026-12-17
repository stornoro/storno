<?php

declare(strict_types=1);

namespace App\Command\RemoteSigning;

use App\Service\RemoteSigning\RemoteSigningService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:remote-signing:cleanup',
    description: 'Close remote sign requests that ran out of time and purge signed copies past retention',
)]
class CleanupRemoteSigningCommand extends Command
{
    public function __construct(private readonly RemoteSigningService $remoteSigning)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Keep finished requests and their signed copies this many days', (string) RemoteSigningService::SIGNED_RETENTION_DAYS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = max(1, (int) $input->getOption('days'));

        $closed = 0;
        // Each pass closes at most 100; a backlog larger than that only exists after an outage.
        do {
            $batch = $this->remoteSigning->expireStale();
            $closed += $batch;
        } while ($batch === 100);

        $purged = 0;
        do {
            $batch = $this->remoteSigning->purge(new \DateTimeImmutable("-{$days} days"));
            $purged += $batch;
        } while ($batch === 500);

        $output->writeln(sprintf('Remote signing: %d stale request(s) closed, %d request(s) older than %d days purged.', $closed, $purged, $days));

        return Command::SUCCESS;
    }
}
