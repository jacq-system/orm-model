<?php

declare(strict_types=1);

namespace JACQ\Repository\Herbarinput;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use JACQ\Entity\Jacq\Herbarinput\Country;
use JACQ\Entity\Jacq\Herbarinput\Institution;

/**
 * @extends ServiceEntityRepository<Country>
 */
class CountryRepository extends ServiceEntityRepository
{
    use PublicApiProjection;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Country::class);
    }

    /**
     * All countries published through the public API, countries without provinces
     * included. The canonical name is the English name of the country.
     *
     * Ordered by name, the ID breaks ties; the collation of the column defines
     * how names compare, so it should be a Unicode aware one such as
     * `utf8mb4_uca1400_ai_ci` or `utf8mb4_unicode_ci`.
     *
     * @return list<array{id:int,name:?string,nameGerman:?string,isoAlpha2:?string}>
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
     * One country published through the public API, null if it does not exist.
     *
     * @return array{id:int,name:?string,nameGerman:?string,isoAlpha2:?string}|null
     */
    public function getPublicById(int $countryId): ?array
    {
        $row = $this->publicProjection()
            ->andWhere('c.id = :publicId')
            ->setParameter('publicId', $countryId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return is_array($row) ? $this->normalizePublicRow($row) : null;
    }

    private function publicProjection(): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->select('c.id AS id, c.nameEng AS name, c.nameDe AS nameGerman, c.isoCode2 AS isoAlpha2')
            ->orderBy('c.nameEng', 'ASC')
            ->addOrderBy('c.id', 'ASC');
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{id:int,name:?string,nameGerman:?string,isoAlpha2:?string}
     */
    private function normalizePublicRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => self::optionalText($row['name']),
            'nameGerman' => self::optionalText($row['nameGerman']),
            'isoAlpha2' => self::optionalText($row['isoAlpha2']),
        ];
    }

    /**
     * @return Country[]
     */
    public function findWithInstitutions(): array
    {
        return $this->createQueryBuilder('c')
            ->innerJoin(
                Institution::class,
                'i',
                Expr\Join::ON,
                'i.country = c'
            )
            ->orderBy('c.nameEng', 'ASC')
            ->getQuery()
            ->getResult();
    }


}
