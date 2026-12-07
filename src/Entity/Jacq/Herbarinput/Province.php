<?php

declare(strict_types=1);

namespace JACQ\Entity\Jacq\Herbarinput;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'tbl_geo_province', schema: 'herbarinput')]
class Province
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'provinceID')]
    public protected(set) ?int $id = null;

    #[ORM\Column(name: 'provinz')]
    public protected(set) string $name;

    #[ORM\Column(name: 'provinz_local')]
    public protected(set) string $nameLocal;

    /**
     * Code of the province, e.g. a legacy state code.
     */
    #[ORM\Column(name: 'provinz_code', nullable: true)]
    public protected(set) ?string $code = null;

    /**
     * Country the province belongs to. Nullable on purpose: the table contains
     * provinces without a usable reference to a country and those must not
     * disappear silently.
     * @deprecated - nullable means broken data due missing foreign keys integrity controls
     */
    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'nationID', referencedColumnName: 'NationID', nullable: true)]
    public protected(set) ?Country $country = null;
}
