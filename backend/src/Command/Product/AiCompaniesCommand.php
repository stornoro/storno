<?php

declare(strict_types=1);

namespace App\Command\Product;

use App\Service\Product\Ai\ProductAiRunStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints, one per line and ordered by id, the companies with products created or changed after
 * their last AI run (or never run). deploy/product-ai-group.sh reads it.
 */
#[AsCommand(
    name: 'app:products:ai-companies',
    description: 'List the companies with products for the AI product pass, one id per line',
)]
final class AiCompaniesCommand extends Command
{
    public function __construct(private readonly ProductAiRunStore $runs)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach ($this->runs->pendingCompanies() as $id) {
            $output->writeln($id, OutputInterface::OUTPUT_RAW);
        }

        return Command::SUCCESS;
    }
}
