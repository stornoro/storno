<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Support\CommandProgress;
use App\Service\Insights\InsightsAggregator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rewrites the insights summary tables from the invoices.
 *
 * Used three ways: once after deploying the feature (every month of every company), every night
 * for the last two months (catches writes that bypassed the ORM), and by hand for one company
 * after its data was repaired. Each month is rewritten whole, so the command can be stopped and
 * run again at any point.
 */
#[AsCommand(
    name: 'app:insights:rebuild',
    description: 'Rebuild the per-partner and per-item monthly summaries behind the insights pages',
)]
class RebuildInsightsCommand extends Command implements SignalableCommandInterface
{
    private const INVOICE_BATCH = 500;

    private bool $stop = false;

    public function __construct(
        private readonly Connection $conn,
        private readonly InsightsAggregator $aggregator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Only this company (uuid)')
            ->addOption('months', null, InputOption::VALUE_REQUIRED, 'Only the last N months by issue date, the current one included. Default: every month')
            ->addOption('retag', null, InputOption::VALUE_NONE, 'Recompute the item of every line, not only of lines that have none. Needed after the grouping rule changes')
            ->addOption('after-invoice', null, InputOption::VALUE_REQUIRED, 'Continue giving lines their item after this invoice id (printed when a run is interrupted)');
    }

    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Finish the batch in hand, then stop; the loops below check the flag.
        $this->stop = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $company = $input->getOption('company');
        $months = $input->getOption('months') !== null ? max(1, (int) $input->getOption('months')) : null;
        $since = $months !== null ? (new \DateTimeImmutable('first day of this month'))->modify('-' . ($months - 1) . ' months')->format('Y-m-d') : null;
        $retag = (bool) $input->getOption('retag');

        $where = ['1 = 1'];
        $params = [];
        if ($company) {
            $where[] = 'i.company_id = :company';
            $params['company'] = $company;
        }
        if ($since) {
            $where[] = 'i.issue_date >= :since';
            $params['since'] = $since;
        }
        $scope = implode(' AND ', $where);

        if (!$this->tagLines($output, $scope, $params, $retag, $input->getOption('after-invoice'))) {
            return Command::FAILURE;
        }

        $buckets = $this->conn->fetchAllAssociative(
            "SELECT i.company_id, i.direction, DATE_FORMAT(i.issue_date, '%Y-%m-01') AS month
             FROM invoice i WHERE $scope AND i.direction IS NOT NULL AND i.issue_date IS NOT NULL
             GROUP BY i.company_id, i.direction, DATE_FORMAT(i.issue_date, '%Y-%m-01') ORDER BY i.company_id, month",
            $params,
        );
        $progress = new CommandProgress($output, 'insights:rebuild', count($buckets));
        $progress->start(sprintf('%d company-months to rewrite%s%s', count($buckets), $company ? ' for company ' . $company : '', $since ? ' since ' . $since : ''));

        foreach ($buckets as $bucket) {
            if ($this->stop) {
                $progress->finish();
                $output->writeln('<comment>Interrupted.</comment> Every month is rewritten whole, so run the same command again to finish.');

                return Command::FAILURE;
            }
            $type = $bucket['direction'] === 'incoming' ? InsightsAggregator::SUPPLIER : InsightsAggregator::CLIENT;
            try {
                $this->aggregator->refreshMonth($bucket['company_id'], $type, $bucket['month']);
                $progress->count('ok');
            } catch (\Throwable $e) {
                $progress->count('failed');
                $output->writeln(sprintf('<error>%s %s %s: %s</error>', $bucket['company_id'], $type, $bucket['month'], $e->getMessage()));
            }
            $progress->advance();
        }
        $progress->finish();

        $failed = $progress->counters()['failed'] ?? 0;
        $output->writeln(sprintf('Rewrote <comment>%d</comment> company-months, %d failed.', $progress->counters()['ok'] ?? 0, $failed));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Gives every line in scope its item. Invoices are walked in id order and their lines read
     * through the invoice index, so the cost per batch does not grow with the table. A run can
     * continue from the invoice id printed when it was interrupted; without --retag the lines
     * that already have an item are skipped anyway.
     *
     * @param array<string, mixed> $params
     */
    private function tagLines(OutputInterface $output, string $scope, array $params, bool $retag, ?string $afterInvoice): bool
    {
        $after = $afterInvoice ?? '';
        $total = (int) $this->conn->fetchOne("SELECT COUNT(*) FROM invoice i WHERE $scope AND i.id > :after", $params + ['after' => $after]);
        $progress = new CommandProgress($output, 'insights:items', $total);
        $progress->start(sprintf(
            '%d invoices whose lines get an item%s%s',
            $total,
            $retag ? ' (every line, --retag)' : ' (only lines without one)',
            $after !== '' ? ', after invoice ' . $after : '',
        ));
        $pending = $retag ? '' : ' AND il.item_hash IS NULL';

        while (true) {
            $invoices = $this->conn->fetchAllAssociativeIndexed(
                "SELECT i.id, i.company_id, i.direction, i.sender_cif, i.supplier_id FROM invoice i WHERE $scope AND i.id > :after ORDER BY i.id LIMIT " . self::INVOICE_BATCH,
                $params + ['after' => $after],
            );
            if ($invoices === []) {
                break;
            }
            $lines = $this->conn->fetchAllAssociative(
                "SELECT il.id, il.invoice_id, il.description, il.unit_of_measure FROM invoice_line il WHERE il.invoice_id IN (:ids)$pending",
                ['ids' => array_keys($invoices)],
                ['ids' => ArrayParameterType::STRING],
            );
            $rows = array_map(static fn (array $line): array => $line + $invoices[$line['invoice_id']], $lines);
            $this->conn->transactional(fn () => $this->aggregator->tagRows($rows));

            $after = (string) array_key_last($invoices);
            $progress->count('lines', count($rows));
            $progress->advance(count($invoices));

            if ($this->stop) {
                $progress->finish();
                $output->writeln(sprintf(
                    '<comment>Interrupted.</comment> To continue: <info>php bin/console app:insights:rebuild --after-invoice=%s</info> with the same options.',
                    $after,
                ));

                return false;
            }
        }
        $progress->finish();

        return true;
    }
}
