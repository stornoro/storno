<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RemoteSigningAgent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RemoteSigningAgent> */
class RemoteSigningAgentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RemoteSigningAgent::class);
    }
}
