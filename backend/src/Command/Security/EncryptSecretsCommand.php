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
use Symfony\Component\DependencyInjection\Attribute\Autowire;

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

    /** Values the env templates ship with. A key left at one of these was never really chosen. */
    private const PLACEHOLDER_KEYS = ['change_me', 'CHANGE_ME_RUN_openssl_rand_hex_32'];

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%app.column_secret_key%')]
        private readonly ?string $masterKey = null,
    ) {
        parent::__construct();
    }

    public static function isPlaceholderKey(?string $key): bool
    {
        return $key !== null && \in_array(trim($key), self::PLACEHOLDER_KEYS, true);
    }

    protected function configure(): void
    {
        $this
            ->addOption('decrypt', null, InputOption::VALUE_NONE, 'Write the values back as plain text (before changing STORAGE_ENCRYPTION_KEY or rolling back to an older release)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would change, write nothing')
            ->addOption('on-start', null, InputOption::VALUE_NONE, 'For the container start: one summary line, and exit 0 without writing when there is no key, the key is a template placeholder or the database is not ready');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $decrypt = (bool) $input->getOption('decrypt');
        $dryRun = (bool) $input->getOption('dry-run');

        $onStart = (bool) $input->getOption('on-start');

        if ($onStart && $decrypt) {
            $err->writeln('<error>--on-start only encrypts. Run --decrypt by hand.</error>');

            return Command::INVALID;
        }

        if (!ColumnSecret::isEnabled()) {
            if ($onStart) {
                $output->writeln('Secrets at rest: STORAGE_ENCRYPTION_KEY is not set, ANAF tokens and TOTP secrets stay plain text.');

                return Command::SUCCESS;
            }
            $err->writeln('<error>STORAGE_ENCRYPTION_KEY is not set. Set it first; without a key the columns stay plain text.</error>');

            return Command::FAILURE;
        }

        // A key still at the template value would be replaced one day, and every value sealed
        // with it would stop opening. Rows written from now on are sealed either way; the
        // automatic pass does not add the old ones to that.
        if ($onStart && self::isPlaceholderKey($this->masterKey)) {
            $output->writeln('Secrets at rest: STORAGE_ENCRYPTION_KEY is still the template placeholder, existing rows were left as they are. Run app:security:encrypt-secrets --decrypt, set a real key, restart, and they are encrypted on the next start.');

            return Command::SUCCESS;
        }

        $rows = [];
        try {
            foreach (self::COLUMNS as $table => $columns) {
                $select = implode(', ', array_keys($columns));
                foreach ($this->connection->iterateAssociative("SELECT id, $select FROM $table") as $row) {
                    $rows[] = [$table, $row];
                }
            }
        } catch (\Doctrine\DBAL\Exception $e) {
            if (!$onStart) {
                throw $e;
            }
            // First start of a new install (no tables yet) or a database that is not up.
            $output->writeln('Secrets at rest: the database is not ready, nothing was encrypted. The next start tries again.');

            return Command::SUCCESS;
        }

        if ($onStart) {
            $err = new \Symfony\Component\Console\Output\NullOutput();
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
                    // Only where the column still holds what was read: a token refreshed by the
                    // application in the meantime is already sealed and must not be overwritten.
                    $criteria = ['id' => $row['id']];
                    foreach (array_keys($update) as $column) {
                        $criteria[$column] = $row[$column];
                    }
                    $this->connection->update($table, $update, $criteria);
                }
            }

            $bar->setMessage(sprintf('changed %d, skipped %d, failed %d', $changed, $skipped, $failed));
            $bar->advance();
        }

        $bar->finish();
        $err->writeln('');
        $output->writeln(sprintf('%s%s: %d rows changed, %d skipped, %d values failed.', $onStart ? 'Secrets at rest. ' : '', $dryRun ? 'Dry run' : 'Done', $changed, $skipped, $failed));

        // A value that failed stays as it was and keeps working; the container start goes on.
        return $failed > 0 && !$onStart ? Command::FAILURE : Command::SUCCESS;
    }

    private static function printableId(mixed $id): string
    {
        return \is_string($id) && !mb_check_encoding($id, 'UTF-8') ? bin2hex($id) : (string) $id;
    }
}
