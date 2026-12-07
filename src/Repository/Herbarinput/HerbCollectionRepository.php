<?php

declare(strict_types=1);

namespace JACQ\Repository\Herbarinput;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use JACQ\Entity\Jacq\Herbarinput\HerbCollection;

/**
 * @extends ServiceEntityRepository<HerbCollection>
 */
class HerbCollectionRepository extends ServiceEntityRepository
{
    use PublicApiProjection;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HerbCollection::class);
    }

    /**
     * @return mixed[]
     */
    public function getAllAsPairs(?int $herbariumAbbreviation = null): array
    {

        return array_column($this->queryByHerbarium($herbariumAbbreviation)->getArrayResult(), 'name', 'id');

    }

    /**
 * @return Query<null, mixed[]>
 */
    private function queryByHerbarium(?int $herbariumAbbreviation = null): Query
    {
        $qb = $this->createQueryBuilder('h')->select('h.id, h.name')->join('h.specimens', 's')->groupBy('h.id')->orderBy('h.name');

        if ($herbariumAbbreviation !== null) {
            $qb->join('h.institution', 'i')->where('i.id = :herbarium')->setParameter(':herbarium', $herbariumAbbreviation);
        }
        return $qb->getQuery();
    }


    /**
     * All subcollections of one institution published through the public API,
     * ordered by name, the ID breaks ties (`coll_short` is not unique, not even
     * within an institution). The collation of the column defines how names
     * compare, so it should be a Unicode aware one such as
     * `utf8mb4_uca1400_ai_ci` or `utf8mb4_unicode_ci`.
     *
     * @return list<array{id:int,name:string,shortName:string,description:?string}>
     */
    public function getPublicByInstitution(int $institutionId): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->publicProjection($institutionId)
            ->getQuery()
            ->getArrayResult();

        return array_map([$this, 'normalizePublicRow'], $rows);
    }

    /**
     * One subcollection of one institution published through the public API,
     * null if the subcollection does not exist or belongs to another institution.
     *
     * @return array{id:int,name:string,shortName:string,description:?string}|null
     */
    public function getPublicByInstitutionAndId(int $institutionId, int $collectionId): ?array
    {
        $row = $this->publicProjection($institutionId)
            ->andWhere('h.id = :publicId')
            ->setParameter('publicId', $collectionId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return is_array($row) ? $this->normalizePublicRow($row) : null;
    }

    private function publicProjection(int $institutionId): QueryBuilder
    {
        return $this->createQueryBuilder('h')
            ->select('h.id AS id, h.name AS name, h.collShort AS shortName, h.description AS description')
            ->join('h.institution', 'i')
            ->where('i.id = :institutionId')
            ->setParameter('institutionId', $institutionId)
            ->orderBy('h.name', 'ASC')
            ->addOrderBy('h.id', 'ASC');
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{id:int,name:string,shortName:string,description:?string}
     */
    private function normalizePublicRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'shortName' => (string) $row['shortName'],
            'description' => self::optionalText($row['description']),
        ];
    }

    /**
     * @return mixed[]
     */
    public function getAllAsObjectPairs(?int $herbariumAbbreviation = null): array
    {
        return $this->queryByHerbarium($herbariumAbbreviation)->getResult();
    }

}
