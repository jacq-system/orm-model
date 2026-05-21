<?php

declare(strict_types=1);

namespace JACQ\Service;

use Doctrine\ORM\EntityManagerInterface;
use JACQ\Entity\Jacq\Herbarinput\Species;

readonly class SpeciesService
{
    public function __construct(protected EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return mixed[]
     */
    public function fulltextSearch(string $term, bool $onlyIds = false): array
    {
        $words = preg_split('/\s+/', $term);
        if (empty($words)) {
            return [];
        }
        $searchTerm = str_replace(' ', '% ', $term) . '%';

        if (count($words) <= 2) {
            $sql = <<<SQL
                    SELECT
                        scientific_name_id AS taxonID,
                        scientific_name AS scientificName,
                        scientific_name_no_author AS taxonName
                    FROM herbar_view.view_scientificName_mtrlzd
                    WHERE
                        LOWER(scientific_name_no_author) LIKE :searchTerm
                    ORDER BY scientificName
                SQL;
        } else {
            $sql = <<<SQL
                    SELECT
                        scientific_name_id AS taxonID,
                        scientific_name AS scientificName,
                        scientific_name_no_author AS taxonName
                    FROM herbar_view.view_scientificName_mtrlzd
                    WHERE
                        LOWER(scientific_name) LIKE :searchTerm
                    ORDER BY scientificName
                SQL;
        }

        if ($onlyIds) {
            return $this->entityManager
                ->getConnection()
                ->executeQuery($sql, ['searchTerm' => $searchTerm])
                ->fetchFirstColumn();
        }

        return $this->entityManager->getConnection()->executeQuery($sql, ['searchTerm' => $searchTerm])->fetchAllAssociative();
    }

    /**
     * check if the accepted taxon is part of a classification
     * only select entries which are part of a classification, so either tc.tax_syn_ID or has_children_syn.tax_syn_ID must not be NULL
     */
    public function isAcceptedTaxonPartOfClassification(int $referenceId, int $acceptedId): bool
    {
        $sqlQuerySynonym = "SELECT count(ts.source_citationID AS referenceId)
                                    FROM tbl_tax_synonymy ts
                                     LEFT JOIN tbl_tax_classification tc ON ts.tax_syn_ID = tc.tax_syn_ID
                                     LEFT JOIN tbl_tax_classification has_children ON has_children.parent_taxonID = ts.taxonID
                                     LEFT JOIN tbl_tax_synonymy has_children_syn ON (    has_children_syn.tax_syn_ID = has_children.tax_syn_ID
                                                                                     AND has_children_syn.source_citationID = ts.source_citationID)
                                    WHERE ts.source_citationID = :reference
                                     AND ts.acc_taxon_ID IS NULL
                                     AND ts.taxonID = :acceptedId
                                     AND (tc.tax_syn_ID IS NOT NULL OR has_children_syn.tax_syn_ID IS NOT NULL)";
        $rowCount = $this->entityManager->getConnection()->executeQuery($sqlQuerySynonym, ['reference' => $referenceId, 'acceptedId' => $acceptedId])->fetchOne();
        if ($rowCount > 0) {
            return true;
        }
        return false;
    }

    /**
     * Are there any type records of a given taxonID?
     *
     * @param int $taxonID ID of taxon
     */
    public function hasType(int $taxonID): bool
    {
        $sql = "SELECT s.specimen_ID
                FROM tbl_specimens s
                 LEFT JOIN tbl_specimens_types tst ON tst.specimenID = s.specimen_ID
                WHERE tst.typusID IS NOT NULL
                 AND tst.taxonID = :taxonID";
        return (bool)$this->entityManager->getConnection()->executeQuery($sql, ['taxonID' => $taxonID])->fetchAssociative();
    }

    /**
     * @return mixed[]
     */
    public function findSynonyms(int $taxonID, int $referenceID): array
    {
        $sql = "SELECT mtrlzdName.scientific_name AS scientificName, ts.taxonID, (tsp.basID = tsp_source.basID) AS homotype
                    FROM tbl_tax_synonymy ts
                          JOIN herbar_view.view_scientificName_mtrlzd mtrlzdName ON mtrlzdName.scientific_name_id = ts.taxonID
                     LEFT JOIN tbl_tax_species tsp ON tsp.taxonID = ts.taxonID
                     LEFT JOIN tbl_tax_species tsp_source ON tsp_source.taxonID = ts.acc_taxon_ID
                    WHERE ts.acc_taxon_ID = :taxonID
                     AND source_citationID = :referenceID";
        return $this->entityManager->getConnection()->executeQuery($sql, ['taxonID' => $taxonID, 'referenceID' => $referenceID])->fetchAllAssociative();
    }

    public function taxonNameWithHybrids(Species $species, bool $html = false): string
    {
        if ($species->isHybrid()) {
            $sql = "SELECT parent_1_ID as parent1, parent_2_ID as parent2
                        FROM tbl_tax_hybrids
                        WHERE taxon_ID_fk = :taxon";
            $rowHybrids = $this->entityManager->getConnection()->executeQuery($sql, ['taxon' => $species->id])->fetchAssociative();
            if ($rowHybrids === false) {
                return $species->getFullName($html);
            }
            $parent1 = $this->entityManager->getRepository(Species::class)->find($rowHybrids['parent1']);
            $parent2 = $this->entityManager->getRepository(Species::class)->find($rowHybrids['parent2']);
            return $parent1->getFullName($html) . " x " . $parent2->getFullName($html);
        }

        return $species->getFullName($html);

    }

}
