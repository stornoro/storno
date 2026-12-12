<?php

declare(strict_types=1);

namespace App\Command\Marketing;

use App\Service\Marketing\RegistrationAttribution;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sign-ups per channel (AI assistants, search, social, ads, OAuth apps such as the hosted MCP
 * server, referral, direct). With --backfill it first writes channel / channel_group on the
 * accounts made before the sign-up started recording them.
 */
#[AsCommand(name: 'app:attribution:channels', description: 'Sign-ups per acquisition channel; --backfill fills the channel on older accounts')]
class AttributionChannelCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('backfill', null, InputOption::VALUE_NONE, 'Write channel and channel_group on accounts that lack them')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Count sign-ups from this date (YYYY-MM-DD)', '2026-01-01');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('backfill')) {
            $rows = $this->connection->fetchAllAssociative('SELECT id, signup_attribution FROM user WHERE signup_attribution IS NOT NULL');
            $io->text(sprintf('Backfilling the channel on %d accounts with an attribution...', count($rows)));
            $updated = 0;
            foreach ($rows as $row) {
                $stored = json_decode((string) $row['signup_attribution'], true);
                if (!is_array($stored) || isset($stored['channel'])) {
                    continue;
                }
                [$stored['channel'], $stored['channel_group']] = RegistrationAttribution::channel($stored);
                $this->connection->update('user', ['signup_attribution' => json_encode($stored, JSON_UNESCAPED_SLASHES)], ['id' => $row['id']]);
                ++$updated;
            }
            $io->text(sprintf('Updated %d accounts.', $updated));
        }

        $since = (string) $input->getOption('since');
        $rows = $this->connection->fetchAllAssociative(
            "SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(signup_attribution, '$.channel_group')), IF(signup_attribution IS NULL, 'direct', 'unknown')) AS grp,
                    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(signup_attribution, '$.channel')), IF(signup_attribution IS NULL, 'direct', 'unknown')) AS channel,
                    COUNT(*) AS n
             FROM user WHERE created_at >= :since GROUP BY grp, channel ORDER BY n DESC",
            ['since' => $since],
        );
        $io->table(['Group', 'Channel', 'Sign-ups'], array_map(static fn (array $r): array => [$r['grp'], $r['channel'], $r['n']], $rows));

        return Command::SUCCESS;
    }
}
