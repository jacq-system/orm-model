<?php

declare(strict_types=1);

namespace JACQ\Repository\Herbarinput;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use JACQ\Entity\Jacq\Herbarinput\Province;

/**
 * @extends ServiceEntityRepository<Province>
 */
class ProvinceRepository extends ServiceEntityRepository
{
    use PublicApiProjection;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Province::class);
    }

    /**
     * All provinces published through the public API, those without a usable
     * reference to a country included (`countryId` is null for them).
     *
     * Ordered by name, the ID breaks ties; the collation of the column defines
     * how names compare, so it should be a Unicode aware one such as
     * `utf8mb4_uca1400_ai_ci` or `utf8mb4_unicode_ci`.
     *
     * @return list<array{id:int,countryId:?int,name:?string,localName:?string,code:?string}>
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
     * All provinces of one country published through the public API.
     *
     * @return list<array{id:int,countryId:?int,name:?string,localName:?string,code:?string}>
     */
    public function getPublicByCountry(int $countryId): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->publicProjection()
            ->join('p.country', 'c')
            ->where('c.id = :publicCountryId')
            ->setParameter('publicCountryId', $countryId)
            ->getQuery()
            ->getArrayResult();

        return array_map([$this, 'normalizePublicRow'], $rows);
    }

    /**
     * One province published through the public API, null if it does not exist.
     *
     * @return array{id:int,countryId:?int,name:?string,localName:?string,code:?string}|null
     */
    public function getPublicById(int $provinceId): ?array
    {
        $row = $this->publicProjection()
            ->andWhere('p.id = :publicId')
            ->setParameter('publicId', $provinceId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return is_array($row) ? $this->normalizePublicRow($row) : null;
    }

    private function publicProjection(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->select('p.id AS id, IDENTITY(p.country) AS countryId, p.name AS name, p.nameLocal AS localName, p.code AS code')
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC');
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{id:int,countryId:?int,name:?string,localName:?string,code:?string}
     */
    private function normalizePublicRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'countryId' => isset($row['countryId']) ? (int) $row['countryId'] : null,
            'name' => self::optionalText($row['name']),
            'localName' => self::optionalText($row['localName']),
            'code' => self::optionalText($row['code']),
        ];
    }
}
