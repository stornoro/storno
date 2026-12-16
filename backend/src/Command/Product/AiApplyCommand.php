<?php

declare(strict_types=1);

namespace App\Command\Product;

use App\Command\Support\CommandProgress;
use App\Entity\Company;
use App\Service\Product\Ai\ProductAiApplier;
use App\Service\Product\Ai\ProductAiContract;
use App\Service\Product\Ai\ProductAiContractException;
use App\Service\Product\Ai\ProductAiRunStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Reads a model's answer (stdin or --file), validates it against ProductAiContract and applies
 * it to one company with ProductAiApplier: its groups become suggestions for the user, its
 * categories are set. An answer that breaks the contract is rejected whole and nothing is written.
 */
#[AsCommand(
    name: 'app:products:ai-apply',
    description: 'Check an AI answer, store its product groups as suggestions and set its categories',
)]
final class AiApplyCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductAiContract $contract,
        private readonly ProductAiApplier $applier,
        private readonly ProductAiRunStore $runs,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'The company (uuid)')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Read the answer from this file instead of stdin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print what would be done and write nothing')
            ->addOption('mark-run', null, InputOption::VALUE_REQUIRED, 'After applying, record this ISO time as the last AI run of the company (the time the export started)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $companyId = (string) $input->getOption('company');
        $company = Uuid::isValid($companyId) ? $this->entityManager->getRepository(Company::class)->find(Uuid::fromString($companyId)) : null;
        if ($company === null || $company->getDeletedAt() !== null) {
            $err->writeln('<error>--company=<uuid> must name an existing company.</error>');

            return Command::INVALID;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        $markRun = null;
        if (($at = $input->getOption('mark-run')) !== null) {
            try {
                $markRun = (new \DateTimeImmutable((string) $at))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            } catch (\Exception) {
                $err->writeln(sprintf('<error>--mark-run "%s" is not an ISO date or time.</error>', $at));

                return Command::INVALID;
            }
        }

        $file = $input->getOption('file');
        $raw = $file !== null ? @file_get_contents((string) $file) : stream_get_contents(\STDIN);
        if ($raw === false) {
            $err->writeln(sprintf('<error>Cannot read %s.</error>', $file ?? 'stdin'));

            return Command::FAILURE;
        }

        try {
            $answer = $this->contract->parse($raw);
        } catch (ProductAiContractException $e) {
            $err->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $progress = new CommandProgress($output, 'products:ai-apply', count($answer['groups']) + count($answer['categories']));
        $progress->start(sprintf(
            '%s an AI answer to company %s: %d groups, %d categories',
            $dryRun ? 'Dry run, nothing is written. Check' : 'Check and store',
            $company->getId()->toRfc4122(),
            count($answer['groups']),
            count($answer['categories']),
        ));
        foreach (['suggested', 'rejected', 'categorised'] as $counter) {
            $progress->count($counter, 0);
        }

        $counts = $this->applier->apply($company, $answer, $dryRun, static fn (string $line) => $output->writeln('  ' . $line), $progress);
        $progress->finish();

        if ($markRun !== null && !$dryRun && $counts['failed'] === 0) {
            $this->runs->markRun($company->getId()->toRfc4122(), $markRun);
        }

        $output->writeln(self::summary($counts, $dryRun));

        return $counts['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /** @param array<string, int> $c */
    public static function summary(array $c, bool $dryRun): string
    {
        return sprintf(
            '%s%d groups %s as suggestions, %d rejected, %d already seen, %d failed; %d products given a category, %d categories %s, %d skipped over the limit of %d new categories.',
            $dryRun ? 'Dry run: ' : '',
            $c['suggested'] ?? 0, $dryRun ? 'to store' : 'stored', $c['rejected'] ?? 0, $c['unchanged'] ?? 0, $c['failed'] ?? 0,
            $c['categorised'] ?? 0, $c['categoriesCreated'] ?? 0, $dryRun ? 'to create' : 'created', $c['categoriesSkipped'] ?? 0, ProductAiContract::NEW_CATEGORY_CAP,
        );
    }
}
