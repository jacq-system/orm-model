<?php

declare(strict_types=1);

namespace JACQ\Repository\Herbarinput;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use JACQ\Entity\Jacq\Herbarinput\Collector2;

/**
 * @extends ServiceEntityRepository<Collector2>
 */
class Collector2Repository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Collector2::class);
    }


    /**
     * @return int[]
     */
    public function findIdsByNamePrefix(string $prefix): array
    {
        return $this->createQueryBuilder('c')
            ->select('c.id')
            ->andWhere('LOWER(c.name) LIKE :value')
            ->setParameter('value', '%' . strtolower($prefix) . '%')
            ->getQuery()
            ->getSingleColumnResult();
    }

}
