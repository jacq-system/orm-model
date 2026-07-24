<?php

declare(strict_types=1);

namespace JACQ\Repository\Herbarinput;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\ManagerRegistry;
use JACQ\Entity\Jacq\Herbarinput\Collector;

/**
 * @extends ServiceEntityRepository<Collector>
 */
class CollectorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Collector::class);
    }

    public function getBloodhoundId(Collector $collector): ?string
    {
        try {
            return (string) $this->createQueryBuilder('p')
                ->select('p.bloodHoundId')
                ->where('p.bloodHoundId LIKE :name')
                ->andWhere('p.id = :collector')
                ->setParameter('name', 'h%')
                ->setParameter('collector', $collector->id)
                ->getQuery()->getSingleScalarResult();
        } catch (NoResultException $e) {
            return null;
        }

    }

    /**
     * @return mixed[]
     */
    public function iterateAll(): iterable
    {
        $qb = $this->createQueryBuilder('c')
            ->select('c.id, c.name');

        $iterable = $qb->getQuery()->toIterable();

        foreach ($iterable as $row) {
            yield $row;
        }
    }

    /**
     * @return int[]
     */
    public function findIdsByNamePrefix(string $prefix): array
    {
        return $this->createQueryBuilder('c')
            ->select('c.id')
            ->andWhere('LOWER(c.name) LIKE :value')
            ->setParameter('value', strtolower($prefix) . '%')
            ->getQuery()
            ->getSingleColumnResult();
    }

}
