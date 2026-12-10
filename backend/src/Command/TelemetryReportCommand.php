<?php

namespace App\Command;

use App\Service\Telemetry\InstanceTelemetry;
use App\Service\Telemetry\TelemetryReporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:telemetry:report',
    description: 'Send the daily usage counts of this self-hosted install to the Storno.ro SaaS (counts only, no personal data)',
)]
class TelemetryReportCommand extends Command
{
    public function __construct(
        private readonly InstanceTelemetry $instance,
        private readonly TelemetryReporter $reporter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the report as JSON and send nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->instance->isEnabled()) {
            $output->writeln('Telemetry is disabled (TELEMETRY_ENABLED=false). Nothing sent.');

            return Command::SUCCESS;
        }

        if ($this->instance->isCollector()) {
            $output->writeln('This instance is the SaaS that collects reports. Nothing sent.');

            return Command::SUCCESS;
        }

        $payload = $this->reporter->buildPayload();

        if ($input->getOption('dry-run')) {
            $output->writeln(json_encode($this->reporter->withToken($payload, '<hidden>'), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $output->writeln(sprintf('Dry run: report for %s not sent to %s.', $payload['day'], $this->instance->getUrl()));

            return Command::SUCCESS;
        }

        // A failed request is logged by the reporter and never fails the command, so the scheduler keeps going.
        if ($this->reporter->send($payload)) {
            $output->writeln(sprintf('Sent the report for %s to %s.', $payload['day'], $this->instance->getUrl()));
        } else {
            $output->writeln(sprintf('Could not send the report for %s to %s. It will be built again on the next run.', $payload['day'], $this->instance->getUrl()));
        }

        return Command::SUCCESS;
    }
}
