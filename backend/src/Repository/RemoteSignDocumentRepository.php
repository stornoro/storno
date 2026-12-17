<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RemoteSignDocument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RemoteSignDocument> */
class RemoteSignDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RemoteSignDocument::class);
    }
}
