<?php

namespace App\Command\User;

use App\Entity\User;
use App\Service\Auth\SessionRevoker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:user:change-password',
    description: 'Change a user\'s password',
)]
class ChangePasswordCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly SessionRevoker $sessionRevoker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'User email address')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'New password');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = $input->getOption('email') ?? $io->ask('Email');
        if (!$email) {
            $io->error('Email is required.');
            return Command::FAILURE;
        }

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        if (!$user) {
            $io->error(sprintf('User "%s" not found.', $email));
            return Command::FAILURE;
        }

        $password = $input->getOption('password') ?? $io->askHidden('New password');
        if (!$password) {
            $io->error('Password is required.');
            return Command::FAILURE;
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $revoked = $this->sessionRevoker->revoke($user);
        $this->entityManager->flush();

        $io->success(sprintf('Password changed for user "%s". Open sessions ended (%d refresh tokens deleted).', $email, $revoked));

        return Command::SUCCESS;
    }
}
