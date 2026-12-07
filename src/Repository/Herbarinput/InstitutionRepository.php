<?php

declare(strict_types=1);

namespace JACQ\Repository\Herbarinput;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use JACQ\Entity\Jacq\Herbarinput\Institution;

/**
 * @extends ServiceEntityRepository<Institution>
 */
class InstitutionRepository extends ServiceEntityRepository
{
    use PublicApiProjection;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Institution::class);
    }

    /**
     * @return mixed[]
     */
    public function getAllPairsCodeName(): array
    {

        $qb = $this->createQueryBuilder('i')
            ->select('DISTINCT i.id AS id, CONCAT(i.code, \' - \', i.name2) AS name')
            ->join('i.collections', 'c')
            ->join('c.specimens', 's')
            ->orderBy('name');
        $results = $qb->getQuery()->getArrayResult();
        return array_column($results, 'name', 'id');

    }


    /**
     * All institutions published through the public API, ordered by name, the ID
     * breaks ties. The collation of the column defines how names compare, so it
     * should be a Unicode aware one such as `utf8mb4_uca1400_ai_ci` or
     * `utf8mb4_unicode_ci`.
     *
     * Note: `id` is the ID of the institution (`metadata.MetadataID`, exposed as
     * `source_id_fk` by the underlying view) and therefore the same value which
     * `tbl_management_collections.source_id` refers to.
     *
     * @return list<array{id:int,name:?string,code:?string}>
     */
    public function getPublicAll(): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->publicProjection()
            ->getQuery()
            ->getArrayResult();

        return array_map([$this, 'normalizePublicRow'], $rows);
    }

    /**
     * One institution published through the public API, null if it does not exist.
     *
     * @return array{id:int,name:?string,code:?string}|null
     */
    public function getPublicById(int $id): ?array
    {
        $row = $this->publicProjection()
            ->andWhere('i.id = :publicId')
            ->setParameter('publicId', $id)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return is_array($row) ? $this->normalizePublicRow($row) : null;
    }

    private function publicProjection(): QueryBuilder
    {
        return $this->createQueryBuilder('i')
            ->select('i.id AS id, i.datasetTitle AS name, i.supplierOrganisationCode AS code')
            ->orderBy('i.datasetTitle', 'ASC')
            ->addOrderBy('i.id', 'ASC');
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{id:int,name:?string,code:?string}
     */
    private function normalizePublicRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => self::optionalText($row['name']),
            'code' => self::optionalText($row['code']),
        ];
    }

    /**
     * @return mixed[]
     */
    public function getWithCoords(): array
    {
        $sql = "SELECT i.*, ST_X(i.coords) AS lon, ST_Y(i.coords) AS lat
        FROM herbarinput.metadata i
        WHERE i.coords IS NOT NULL";

        $stmt = $this->getEntityManager()->getConnection()->executeQuery($sql);
        return  $stmt->fetchAllAssociative();

    }
}
