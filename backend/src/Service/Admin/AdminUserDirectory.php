<?php

namespace App\Service\Admin;

use App\Entity\OrganizationMembership;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * The super admin user list: filters and sort shared by the paginated list and the CSV
 * export, the organizations of a page of users and the base user fields.
 */
class AdminUserDirectory
{
    public const SORTS = [
        'createdAt' => 'u.createdAt',
        'lastConnectedAt' => 'u.lastConnectedAt',
        'email' => 'u.email',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
    ) {}

    /**
     * Builds the filtered and sorted query from the list query string.
     *
     * @throws \InvalidArgumentException with a message fit for a 400 response
     */
    public function buildQuery(InputBag $query): QueryBuilder
    {
        $sort = (string) $query->get('sort', 'createdAt');
        if (!isset(self::SORTS[$sort])) {
            throw new \InvalidArgumentException('Invalid sort. Allowed: ' . implode(', ', array_keys(self::SORTS)) . '.');
        }

        $order = strtolower((string) $query->get('order', 'desc'));
        if (!\in_array($order, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Invalid order. Allowed: asc, desc.');
        }

        $qb = $this->userRepository->createQueryBuilder('u')
            ->orderBy(self::SORTS[$sort], strtoupper($order))
            ->addOrderBy('u.id', strtoupper($order));

        $search = $query->get('search');
        if ($search) {
            $qb->andWhere('u.email LIKE :search OR u.firstName LIKE :search OR u.lastName LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        $active = $this->parseFlag($query, 'active');
        if ($active !== null) {
            $qb->andWhere('u.active = :active')->setParameter('active', $active);
        }

        $verified = $this->parseFlag($query, 'verified');
        if ($verified !== null) {
            $qb->andWhere('u.emailVerified = :verified')->setParameter('verified', $verified);
        }

        $role = $query->get('role');
        if ($role !== null && $role !== '') {
            if ($role !== 'super_admin') {
                throw new \InvalidArgumentException('Invalid role. Allowed: super_admin.');
            }
            // roles is a JSON array column; the quotes keep ROLE_SUPER_ADMIN from matching a longer name.
            $qb->andWhere('u.roles LIKE :role')->setParameter('role', '%"ROLE_SUPER_ADMIN"%');
        }

        return $qb;
    }

    /**
     * Organizations of the given users in one query.
     *
     * @param list<User> $users
     * @return array<string, list<array{id: string, name: ?string, plan: string, role: string}>> keyed by user id
     */
    public function organizationsByUser(array $users): array
    {
        if ($users === []) {
            return [];
        }

        $memberships = $this->entityManager->createQueryBuilder()
            ->select('m', 'o')
            ->from(OrganizationMembership::class, 'm')
            ->join('m.organization', 'o')
            ->where('m.user IN (:users)')
            ->setParameter('users', array_map(static fn (User $u) => (string) $u->getId(), $users))
            ->orderBy('m.joinedAt', 'ASC')
            ->getQuery()
            ->getResult();

        $byUser = [];
        foreach ($users as $user) {
            $byUser[(string) $user->getId()] = [];
        }

        /** @var OrganizationMembership $m */
        foreach ($memberships as $m) {
            $org = $m->getOrganization();
            $byUser[(string) $m->getUser()->getId()][] = [
                'id' => (string) $org->getId(),
                'name' => $org->getName(),
                'plan' => $org->getPlan(),
                'role' => $m->getRole()->value,
            ];
        }

        return $byUser;
    }

    /**
     * The fields every admin view of a user starts with.
     */
    public static function baseFields(User $u): array
    {
        return [
            'id' => (string) $u->getId(),
            'email' => $u->getEmail(),
            'firstName' => $u->getFirstName(),
            'lastName' => $u->getLastName(),
            'fullName' => $u->getFullName(),
            'phone' => $u->getPhone(),
            'roles' => $u->getRoles(),
            'active' => $u->isActive(),
            'emailVerified' => $u->isEmailVerified(),
            'passwordLocked' => $u->isPasswordLocked(),
            'lastConnectedAt' => $u->getLastConnectedAt()?->format('c'),
            'createdAt' => $u->getCreatedAt()?->format('c'),
        ];
    }

    public static function isSuperAdmin(User $u): bool
    {
        return \in_array('ROLE_SUPER_ADMIN', $u->getRoles(), true);
    }

    private function parseFlag(InputBag $query, string $name): ?bool
    {
        $value = $query->get($name);
        if ($value === null || $value === '') {
            return null;
        }
        if ($value === '0' || $value === '1') {
            return $value === '1';
        }

        throw new \InvalidArgumentException(sprintf('Invalid %s. Allowed: 0, 1.', $name));
    }
}
