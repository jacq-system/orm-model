<?php

declare(strict_types=1);

namespace JACQ\Entity\Jacq\GbifPilot;

use Doctrine\ORM\Mapping as ORM;
use JACQ\Entity\Jacq\Herbarinput\Specimens;

#[ORM\Entity]
#[ORM\Table(name: 'europeana_images', schema: 'gbif_pilot')]
class EuropeanaImages
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Specimens::class)]
    #[ORM\JoinColumn(name: 'specimen_ID', referencedColumnName: 'specimen_ID')]
    public protected(set) Specimens $specimen;

    #[ORM\Column(name: 'filesize')]
    public protected(set) int $filesize;

    #[ORM\Column(name: 'url', nullable: true)]
    public protected(set) ?string $url;
}
