<?php

namespace App\Command\Security;

use App\Security\ColumnSecret;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:security:encrypt-secrets',
    description: 'Encrypt the ANAF tokens and TOTP secrets already stored in plain text (or decrypt them with --decrypt)',
)]
class EncryptSecretsCommand extends Command
{
    /** table => [column => context]. The context must match the one the entity seals with. */
    private const COLUMNS = [
        'anaf_token' => [
            'token' => 'anaf_token.token',
            'refresh_token' => 'anaf_token.refresh_token',
        ],
        'user_totp_secret' => [
            'secret' => 'user_totp_secret.secret',
        ],
    ];

    /** Sealed values longer than this do not fit user_totp_secret.secret and are left plain. */
    private const MAX_LENGTH = ['user_totp_secret.secret' => 255];

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('decrypt', null, InputOption::VALUE_NONE, 'Write the values back as plain text (before changing STORAGE_ENCRYPTION_KEY or rolling back to an older release)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would change, write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $decrypt = (bool) $input->getOption('decrypt');
        $dryRun = (bool) $input->getOption('dry-run');

        if (!ColumnSecret::isEnabled()) {
            $err->writeln('<error>STORAGE_ENCRYPTION_KEY is not set. Set it first; without a key the columns stay plain text.</error>');

            return Command::FAILURE;
        }

        $rows = [];
        foreach (self::COLUMNS as $table => $columns) {
            $select = implode(', ', array_keys($columns));
            foreach ($this->connection->iterateAssociative("SELECT id, $select FROM $table") as $row) {
                $rows[] = [$table, $row];
            }
        }

        $err->writeln(sprintf(
            '%s %d rows in %s%s. Rows already in the target state are skipped, so an interrupted run can be started again.',
            $decrypt ? 'Decrypting' : 'Encrypting',
            \count($rows),
            implode(', ', array_keys(self::COLUMNS)),
            $dryRun ? ' (dry run)' : '',
        ));

        $changed = $skipped = $failed = 0;
        $bar = new ProgressBar($err, \count($rows));
        $bar->setFormat($err->isDecorated()
            ? ' %current%/%max% [%bar%] %percent:3s%% ETA %estimated:-6s% %message%'
            : ' %current%/%max% %message%');
        $bar->setMessage('');
        if (!$err->isDecorated()) {
            $bar->setRedrawFrequency(max(1, intdiv(\count($rows), 10)));
        }
        $bar->start();

        foreach ($rows as [$table, $row]) {
            $update = [];
            foreach (self::COLUMNS[$table] as $column => $context) {
                $stored = $row[$column];
                if ($stored === null || $stored === '' || ColumnSecret::isSealed($stored) !== $decrypt) {
                    continue;
                }

                try {
                    if ($decrypt) {
                        $next = ColumnSecret::open($stored, $context);
                    } else {
                        $next = ColumnSecret::seal($stored, $context);
                        // Never write a value this key cannot read back.
                        if (ColumnSecret::open($next, $context) !== $stored) {
                            throw new \RuntimeException('round trip mismatch');
                        }
                        if (isset(self::MAX_LENGTH[$context]) && \strlen((string) $next) > self::MAX_LENGTH[$context]) {
                            continue;
                        }
                    }
                } catch (\RuntimeException $e) {
                    ++$failed;
                    $bar->clear();
                    $err->writeln(sprintf('<comment>%s row %s, %s: %s</comment>', $table, self::printableId($row['id']), $column, $e->getMessage()));
                    $bar->display();
                    continue;
                }

                $update[$column] = $next;
            }

            if ($update === []) {
                ++$skipped;
            } else {
                ++$changed;
                if (!$dryRun) {
                    $this->connection->update($table, $update, ['id' => $row['id']]);
                }
            }

            $bar->setMessage(sprintf('changed %d, skipped %d, failed %d', $changed, $skipped, $failed));
            $bar->advance();
        }

        $bar->finish();
        $err->writeln('');
        $output->writeln(sprintf('%s: %d rows changed, %d skipped, %d values failed.', $dryRun ? 'Dry run' : 'Done', $changed, $skipped, $failed));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private static function printableId(mixed $id): string
    {
        return \is_string($id) && !mb_check_encoding($id, 'UTF-8') ? bin2hex($id) : (string) $id;
    }
}
