<?php

declare(strict_types=1);

namespace App\Command\Product;

use App\Service\Product\Ai\ProductAiExporter;
use App\Service\Product\Ai\ProductAiRunStore;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Prints on stdout the JSON a model reads for one company: one batch of its products and its
 * category names (ProductAiExporter says what is in it). The startup line goes to stderr so
 * stdout stays plain JSON.
 */
#[AsCommand(
    name: 'app:products:ai-export',
    description: 'Print as JSON the products of one company for the AI product pass',
)]
final class AiExportCommand extends Command
{
    public function __construct(
        private readonly Connection $conn,
        private readonly ProductAiExporter $exporter,
        private readonly ProductAiRunStore $runs,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'The company (uuid)')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Only products changed after this ISO date or time, plus the products sharing a supplier with them; "last" = the last AI run of the company (everything when there was none)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Products per batch', '300')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Which batch to print, from 1', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $company = (string) $input->getOption('company');
        if (!Uuid::isValid($company)) {
            $err->writeln('<error>--company=<uuid> is required.</error>');

            return Command::INVALID;
        }
        $company = strtolower($company);
        if ($this->conn->fetchOne('SELECT 1 FROM company WHERE id = :c AND deleted_at IS NULL', ['c' => $company]) === false) {
            $err->writeln(sprintf('<error>No company %s.</error>', $company));

            return Command::FAILURE;
        }
        $limit = (int) $input->getOption('limit');
        $batch = (int) $input->getOption('batch');
        if ($limit < 1 || $batch < 1) {
            $err->writeln('<error>--limit and --batch must be 1 or more.</error>');

            return Command::INVALID;
        }
        try {
            $since = self::since($input->getOption('since'), $company, $this->runs);
        } catch (\InvalidArgumentException $e) {
            $err->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }

        $batches = $this->exporter->batches($company, $since, $limit);
        $products = $batches[$batch - 1] ?? [];
        $err->writeln(sprintf(
            '[products:ai-export] company %s: batch %d of %d, %d products%s',
            $company, $batch, count($batches), count($products), $since ? ', changed since ' . $since->format('Y-m-d H:i:s') : '',
        ));
        $output->writeln(json_encode(
            $this->exporter->payload($company, $products, $batch, count($batches)),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        ), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    /** --since as a time: an ISO date or time, "last" for the last AI run, or null. */
    public static function since(mixed $value, string $companyId, ProductAiRunStore $runs): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value === 'last') {
            return $runs->lastRun($companyId);
        }
        try {
            // The database holds times in the app's time zone; a time given with an offset is moved to it.
            return (new \DateTimeImmutable((string) $value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (\Exception) {
            throw new \InvalidArgumentException(sprintf('--since "%s" is not an ISO date or time.', $value));
        }
    }
}
