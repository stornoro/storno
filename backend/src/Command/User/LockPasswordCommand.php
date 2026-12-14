<?php

namespace App\Command\User;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:user:lock-password',
    description: 'Stop a user from changing their own password, passkeys and MFA (shared demo accounts). Use --unlock to undo.',
)]
class LockPasswordCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Email of the user')
            ->addOption('unlock', null, InputOption::VALUE_NONE, 'Clear the lock instead of setting it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = trim((string) $input->getArgument('email'));
        $unlock = (bool) $input->getOption('unlock');

        $user = $this->entityManager->getRepository(User::class)->createQueryBuilder('u')
            ->where('LOWER(u.email) = LOWER(:email)')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$user instanceof User) {
            $io->error(sprintf('No user with email "%s".', $email));

            return Command::FAILURE;
        }

        if ($user->isPasswordLocked() === !$unlock) {
            $io->note(sprintf('%s is already %s. Nothing changed.', $user->getEmail(), $unlock ? 'unlocked' : 'locked'));

            return Command::SUCCESS;
        }

        $user->setPasswordLocked(!$unlock);
        $this->entityManager->flush();

        $io->success($unlock
            ? sprintf('%s can change their password again.', $user->getEmail())
            : sprintf('%s can no longer change or reset their password, or enrol a passkey or MFA. app:user:change-password still works.', $user->getEmail()));

        return Command::SUCCESS;
    }
}
