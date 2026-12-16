<?php

declare(strict_types=1);

namespace App\Command\Product;

use App\Command\Support\CommandProgress;
use App\Entity\Company;
use App\Service\Product\Ai\ProductAiApplier;
use App\Service\Product\Ai\ProductAiContract;
use App\Service\Product\Ai\ProductAiExporter;
use App\Service\Product\Ai\ProductAiRunStore;
use App\Service\Product\Ai\Provider\ProductAiProviderException;
use App\Service\Product\Ai\Provider\ProductAiProviderFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Export, model call and apply in one command, for installs that set a provider in the
 * environment (ProductAiProviderFactory). One request per batch of at most
 * ProductAiContract::BATCH_SIZE products; products that share a supplier stay in one batch.
 *
 * A company whose batches all went through gets its run time recorded (the time its export
 * started), unless it is a dry run. A failed batch stops that company and the run moves on to the
 * next one; the exit code is then 1. Not on the schedule.
 */
#[AsCommand(
    name: 'app:products:ai-group',
    description: 'Ask the configured AI provider which products are the same and which category they go in, then store the groups as suggestions and set the categories',
)]
final class AiGroupCommand extends Command implements SignalableCommandInterface
{
    private bool $stop = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductAiProviderFactory $providers,
        private readonly ProductAiExporter $exporter,
        private readonly ProductAiContract $contract,
        private readonly ProductAiApplier $applier,
        private readonly ProductAiRunStore $runs,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Only this company (uuid)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every company with products changed since its last AI run')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Only products changed after this ISO date or time, plus the products sharing a supplier with them; "last" = the last AI run of the company')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Call the model, print what would be done, write nothing');
    }

    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Finish the batch in hand, then stop.
        $this->stop = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $only = $input->getOption('company');
        $all = (bool) $input->getOption('all');
        if (($only === null) === !$all) {
            $err->writeln('<error>Give either --company=<uuid> or --all.</error>');

            return Command::INVALID;
        }
        if ($only !== null && !Uuid::isValid((string) $only)) {
            $err->writeln('<error>--company must be a uuid.</error>');

            return Command::INVALID;
        }

        try {
            $provider = $this->providers->create();
        } catch (ProductAiProviderException $e) {
            $err->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        if ($provider === null) {
            $output->writeln(ProductAiProviderFactory::NONE_SET);

            return Command::SUCCESS;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $companies = $all ? $this->runs->pendingCompanies() : [strtolower((string) $only)];
        $prompt = $this->contract->prompt();

        $progress = new CommandProgress($output, 'products:ai-group', count($companies));
        $progress->start(sprintf(
            '%s %d companies with %s, at most %d products per request',
            $dryRun ? 'Dry run, nothing is written. Ask about' : 'Find suggestions and categories for the products of',
            count($companies),
            $provider->name(),
            ProductAiContract::BATCH_SIZE,
        ));
        foreach (['suggested', 'rejected', 'categorised', 'batches'] as $counter) {
            $progress->count($counter, 0);
        }

        $failed = 0;
        $done = 0;
        foreach ($companies as $companyId) {
            if ($this->stop) {
                break;
            }
            $company = $this->entityManager->getRepository(Company::class)->find(Uuid::fromString($companyId));
            if ($company === null || $company->getDeletedAt() !== null) {
                $err->writeln(sprintf('<error>No company %s.</error>', $companyId));
                ++$failed;
                $progress->advance();
                continue;
            }
            $started = new \DateTimeImmutable();
            try {
                $since = AiExportCommand::since($input->getOption('since') ?? ($all ? 'last' : null), $companyId, $this->runs);
            } catch (\InvalidArgumentException $e) {
                $err->writeln('<error>' . $e->getMessage() . '</error>');

                return Command::INVALID;
            }

            $batches = $this->exporter->batches($companyId, $since, ProductAiContract::BATCH_SIZE);
            $output->writeln(sprintf('Company %s %s: %d products in %d batches', $companyId, $company->getName(), array_sum(array_map('count', $batches)), count($batches)));
            $ok = true;
            foreach ($batches as $i => $products) {
                if ($this->stop) {
                    $ok = false;
                    break;
                }
                try {
                    $user = json_encode($this->exporter->payload($companyId, $products, $i + 1, count($batches)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $answer = $this->contract->parse($provider->complete($prompt, $user));
                    $counts = $this->applier->apply($company, $answer, $dryRun, static fn (string $line) => $output->writeln('  ' . $line));
                    foreach ($counts as $key => $value) {
                        $progress->count($key, $value);
                    }
                    $progress->count('batches');
                    if ($counts['failed'] > 0) {
                        $ok = false;
                    }
                } catch (\Throwable $e) {
                    $output->writeln(sprintf('  <error>batch %d of %d failed: %s</error>', $i + 1, count($batches), $e->getMessage()));
                    $ok = false;
                    break;
                }
                $this->entityManager->clear();
                $company = $this->entityManager->getRepository(Company::class)->find(Uuid::fromString($companyId));
            }
            if ($ok && !$dryRun) {
                $this->runs->markRun($companyId, $started);
            }
            if (!$ok) {
                ++$failed;
            }
            ++$done;
            $progress->advance();
        }
        $progress->finish();

        $output->writeln(AiApplyCommand::summary($progress->counters(), $dryRun) . sprintf(' %d companies failed.', $failed));
        if ($this->stop) {
            $output->writeln(sprintf(
                '<comment>Stopped after %d of %d companies.</comment> %s',
                $done, count($companies),
                $all ? 'Finished companies have their run recorded, so run the same command again to continue.' : 'Run the same command again; groups already stored are skipped.',
            ));

            return Command::FAILURE;
        }

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
