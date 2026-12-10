<?php

namespace App\Command\User;

use App\Entity\User;
use App\Enum\UserRoles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:user:promote',
    description: 'Grant or revoke ROLE_SUPER_ADMIN (the platform admin area) on an existing user',
)]
class PromoteUserCommand extends Command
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
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Remove ROLE_SUPER_ADMIN instead of granting it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = trim((string) $input->getArgument('email'));
        $revoke = (bool) $input->getOption('revoke');

        $user = $this->entityManager->getRepository(User::class)->createQueryBuilder('u')
            ->where('LOWER(u.email) = LOWER(:email)')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$user instanceof User) {
            $io->error(sprintf('No user with email "%s". Create one with app:user:create --super-admin.', $email));

            return Command::FAILURE;
        }

        $before = $user->getRoles();
        $isSuperAdmin = \in_array(UserRoles::ROLE_SUPER_ADMIN, $before, true);
        $io->writeln(sprintf('Roles before: %s', implode(', ', $before)));

        if ($revoke === !$isSuperAdmin) {
            $io->writeln(sprintf('Roles after:  %s', implode(', ', $before)));
            $io->note($revoke
                ? sprintf('%s is not a super admin. Nothing changed.', $user->getEmail())
                : sprintf('%s is already a super admin. Nothing changed.', $user->getEmail()));

            return Command::SUCCESS;
        }

        if ($revoke && $this->countOtherActiveSuperAdmins($user) === 0) {
            $io->error(sprintf(
                '%s is the last active super admin. Promote another user first, then revoke this one.',
                $user->getEmail(),
            ));

            return Command::FAILURE;
        }

        // getRoles() always adds ROLE_USER, so work on it and store the result.
        $roles = $revoke
            ? array_values(array_filter($before, static fn (string $r) => $r !== UserRoles::ROLE_SUPER_ADMIN))
            : [...$before, UserRoles::ROLE_SUPER_ADMIN];
        $user->setRoles($roles);
        $this->entityManager->flush();

        $io->writeln(sprintf('Roles after:  %s', implode(', ', $user->getRoles())));
        $io->success($revoke
            ? sprintf('%s is no longer a super admin, from the next API request on.', $user->getEmail())
            : sprintf('%s is now a super admin. Reload the app, then open /admin.', $user->getEmail()));

        return Command::SUCCESS;
    }

    private function countOtherActiveSuperAdmins(User $user): int
    {
        // roles is a JSON array column; the quotes keep the match to the exact role name.
        return (int) $this->entityManager->getRepository(User::class)->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.roles LIKE :role')
            ->andWhere('u.active = true')
            ->andWhere('u.id <> :id')
            ->setParameter('role', '%"' . UserRoles::ROLE_SUPER_ADMIN . '"%')
            ->setParameter('id', (string) $user->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }
}
