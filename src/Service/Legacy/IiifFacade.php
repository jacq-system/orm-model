<?php

declare(strict_types=1);

namespace JACQ\Service\Legacy;

use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use JACQ\Entity\Jacq\Herbarinput\Specimens;
use JACQ\Enum\JacqRoutesNetwork;
use JACQ\Repository\Herbarinput\ImageDefinitionRepository;
use JACQ\Service\HerbCollectionService;
use JACQ\Service\JacqNetworkService;
use JACQ\Service\ReferenceService;
use JACQ\Service\SpeciesService;
use JACQ\Service\SpecimenService;
use Nyholm\Psr7\Request;
use Psr\Http\Client\ClientInterface;
use SimpleXMLElement;
use SplFileInfo;

readonly class IiifFacade
{
    public function __construct(protected EntityManagerInterface $entityManager, protected SpeciesService $taxonService, protected ReferenceService $referenceService, protected SpecimenService $specimenService, protected ClientInterface $client, protected JacqNetworkService $jacqNetworkService, protected HerbCollectionService $herbCollectionService, protected ImageDefinitionRepository $imageDefinitionRepository)
    {
    }

    /**
     * create image manifest as an array for a given image filename and server-ID with data from a Cantaloupe-Server extended with a Djatoka-Interface
     *
     * @param int $server_id ID of image server
     * @param string $identifier name of image file
     * @return mixed[] manifest metadata
     */
    public function createManifestFromExtendedCantaloupeImage(int $server_id, string $identifier): array
    {
        // check if this image identifier is already part of a specimen and return the correct manifest if so
        $sql = "SELECT specimen_ID
                  FROM herbar_pictures.djatoka_images
                  WHERE server_id = :server_id
                   AND filename = :identifier";
        $djatokaImage = $this->entityManager->getConnection()->executeQuery($sql, ['server_id' => $server_id, 'identifier' => $identifier])->fetchOne();

        if (!empty($djatokaImage)) {  // we've hit an already existing specimen
            return $this->getManifest($this->specimenService->findAccessibleForPublic($djatokaImage));
        } else {
            //TODO but this route is disabled as deprecated.. ?
            $urlmanifestpre = $this->jacqNetworkService->generateUrl(JacqRoutesNetwork::services_rest_iiif_createManifest, $server_id . '/' . $identifier);
            $result = $this->createManifestFromExtendedCantaloupe($server_id, $identifier, $urlmanifestpre);
            if (!empty($result)) {
                $result['@id'] = $urlmanifestpre;  // to point at ourselves
            }

            return $result;
        }
    }

    /**
     * act as a proxy and get the iiif manifest of a given specimen-ID from the backend (enriched with additional data) or the manifest server if no backend was defined
     *
     * @param Specimens $specimen
     * @return mixed[] received manifest
     */
    public function getManifest(Specimens $specimen): array
    {
        $iiifDefinition = $this->herbCollectionService->getIiifDefiniton($specimen->herbCollection);
        if ($iiifDefinition === null) {
            return [];// nothing found
        }
        $manifest_backend = $iiifDefinition->manifestBackend;

        if (empty($manifest_backend)) {  // no backend is defined, so fall back to manifest server
            $manifestBackend = $this->resolveManifestUri($specimen);
            $fallback = true;
        } else {  // get data from backend
            $manifestBackend = $this->makeURI($specimen, $manifest_backend);
            $fallback = false;
        }

        $result = [];
        if ($manifestBackend) {
            if (str_starts_with($manifestBackend, 'POST:')) {
                $result = $this->getManifestIiifServer($specimen);
            } else {
                $request = new Request('GET', $manifestBackend);
                $response = $this->client->sendRequest($request)->getBody()->getContents();
                $result = (!empty($response)) ? json_decode($response, true) : [];
            }
            if ($result && !$fallback) {  // we used a true backend, so enrich the manifest with additional data
                $result['@id'] = $this->jacqNetworkService->generateUrl(JacqRoutesNetwork::services_rest_iiif_manifest, (string)$specimen->id);  // to point at ourselves
                $result['description'] = $this->specimenService->getSpecimenDescription($specimen);
                $result['label'] = $specimen->species->materializedName->scientificName;
                if (empty($result['attribution'])) {
                    $result['attribution'] = $specimen->herbCollection->institution->licenseUri;
                }
                $result['logo'] = ['@id' => $specimen->herbCollection->institution->ownerLogoUri];
                $rdfLink = ['@id' => $this->specimenService->getStableIdentifier($specimen),
                    'label' => 'RDF',
                    'format' => 'application/rdf+xml',
                    'profile' => 'https://cetafidentifiers.biowikifarm.net/wiki/CSPP'];
                if (empty($result['seeAlso'])) {
                    $result['seeAlso'] = [$rdfLink];
                } else {
                    $result['seeAlso'][] = $rdfLink;
                }
                $result['metadata'] = $this->getMetadataWithValues($specimen, (isset($result['metadata'])) ? $result['metadata'] : []);
            }
        }
        return $result;
    }

    public function resolveManifestUri(Specimens $specimen): string
    {
        $iiifDefinition = $this->herbCollectionService->getIiifDefiniton($specimen->herbCollection);

        $manifestUri = $iiifDefinition?->manifestUri;

        if ($manifestUri === null || $manifestUri === '') {
            return '';
        }
        return $this->makeURI($specimen, $manifestUri);

    }

    /**
     * generate an uri out of several parts of a given specimen-ID. Understands tokens (specimenID, HerbNummer, fromDB, ...) and normal text
     */
    protected function makeURI(Specimens $specimen, ?string $manifestUri = ''): ?string
    {
        $uri = '';
        foreach ($this->parser($manifestUri) as $part) {
            if ($part['token']) {
                $tokenParts = explode(':', $part['text']);
                $token = $tokenParts[0];
                $subtoken = (isset($tokenParts[1])) ? $tokenParts[1] : '';
                switch ($token) {
                    case 'specimenID':
                        $uri .= $specimen->id;
                        break;
                    case 'stableIdentifier':    // use stable identifier, options are either :last or :https
                        $stableIdentifier = $this->specimenService->getStableIdentifier($specimen);

                        if (!empty($stableIdentifier)) {
                            $uri .= match ($subtoken) {
                                'last' => substr($stableIdentifier, strrpos($stableIdentifier, '/') + 1),
                                'https' => str_replace('http:', 'https:', $stableIdentifier),
                                default => $stableIdentifier,
                            };
                        }
                        break;
                    case 'herbNumber':  // use HerbNummer with removed hyphens and spaces, options are :num and/or :reformat
                        if ($specimen->herbNumber === null) { // hotfix for Marcus WU
                                break;
                            }
                        $imageDefinition = $this->imageDefinitionRepository->getImageDefiniton($specimen->herbCollection->institution);
                        $HerbNummer = str_replace(['-', ' '], '', $specimen->herbNumber); // remove hyphens and spaces
                        // first check subtoken :num
                        if (in_array('num', $tokenParts)) {                         // ignore text with digits within, only use the last number
                            if (preg_match("/\d+$/", $HerbNummer, $matches)) {  // there is a number at the tail of HerbNummer, so use it
                                $HerbNummer = $matches[0];
                            } else {                                                       // HerbNummer ends with text
                                $HerbNummer = 0;
                            }
                        }
                        // and second :reformat
                        if (in_array("reformat", $tokenParts)) {                    // correct the number of digits with leading zeros
                            $uri .= sprintf("%0" . $imageDefinition->herbNummerNrDigits . ".0f", $HerbNummer);
                        } else {                                                           // use it as it is
                            $uri .= $HerbNummer;
                        }
                        break;
                    case 'fromDB':
                        // first subtoken must be the table name in db "herbar_pictures", second subtoken must be the column name to use for the result.
                        // where-clause is always the stable identifier and its column must be named "stableIdentifier".
                        if ($subtoken && !empty($tokenParts[2])) {
                            $stableIdentifier = $this->specimenService->getStableIdentifier($specimen);

                            // SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(manifest, '/', -2), '/', 1) AS derivate_ID FROM `stblid_manifest` WHERE 1
                            $sql = "SELECT " . $tokenParts[2] . "
                                                 FROM herbar_pictures.$subtoken
                                                 WHERE stableIdentifier LIKE :stableIdentifier
                                                 LIMIT 1";
                            // TODO using variables as part of SQL !! - forcing replica at least..
                            $connection = $this->entityManager->getConnection();
                            if ($connection instanceof PrimaryReadReplicaConnection) {
                                $connection->ensureConnectedToReplica();
                            }
                            $row = $connection->executeQuery($sql, ["stableIdentifier" => $stableIdentifier])->fetchAssociative();

                            $uri .= $row[$tokenParts[2]];
                        }
                        break;
                }
            } else {
                $uri .= $part['text'];
            }
        }

        return $uri;
    }

    /**
     * parse text into parts and tokens (text within '<>')
     * @return mixed[]
     */
    public function parser(string $text): array
    {

        $parts = explode('<', $text);
        $result = [['text' => $parts[0], 'token' => false]];
        for ($i = 1; $i < count($parts); $i++) {
            $subparts = explode('>', $parts[$i]);
            $result[] = ['text' => $subparts[0], 'token' => true];
            if (!empty($subparts[1])) {
                $result[] = ['text' => $subparts[1], 'token' => false];
            }
        }
        return $result;
    }

    /**
     * get array of metadata for a given specimen from POST request
     *
     * @return mixed[] metadata from iiif server
     */

    protected function getManifestIiifServer(Specimens $specimen): array
    {
        $serverId = $this->imageDefinitionRepository->getImageDefiniton($specimen->herbCollection->institution)->id;
        $iiifDefinition = $this->herbCollectionService->getIiifDefiniton($specimen->herbCollection);

        $urlmanifestpre = $this->makeURI($specimen, $iiifDefinition?->manifestUri);
        $urlmanifestBackend = substr($this->makeURI($specimen, $iiifDefinition?->manifestBackend), 5);
        $identifier = $this->getFilename($specimen);

        return $this->createManifestFromExtendedCantaloupe($serverId, $identifier, $urlmanifestpre, $urlmanifestBackend);
    }

    /**
     * get a clean filename for a given specimen-ID
     */
    protected function getFilename(Specimens $specimen): string
    {
        $filename = '';
        $HerbNummer = str_replace('-', '', $specimen->herbNumber);

        // Construct clean filename
        if (!empty($specimen->herbCollection->pictureFilename)) {   // special treatment for this collection is necessary
            $parts = $this->parser($specimen->herbCollection->pictureFilename);

            foreach ($parts as $part) {
                if ($part['token']) {
                    $tokenParts = explode(':', $part['text']);
                    $token = $tokenParts[0];
                    switch ($token) {
                        case 'coll_short_prj':                                      // use contents of coll_short_prj
                            $filename .= $specimen->herbCollection->collShortPrj;
                            break;
                        case 'HerbNummer':                                          // use HerbNummer with removed hyphens, options are :num and :reformat
                            if (in_array('num', $tokenParts)) {                     // ignore text with digits within, only use the last number
                                if (preg_match("/\d+$/", $HerbNummer, $matches)) {  // there is a number at the tail of HerbNummer
                                    $number = $matches[0];
                                } else {                                            // HerbNummer ends with text
                                    $number = 0;
                                }
                            } else {
                                $number = $HerbNummer;                              // use the complete HerbNummer
                            }
                            if (in_array("reformat", $tokenParts)) {                // correct the number of digits with leading zeros
                                $filename .= sprintf("%0" . $this->imageDefinitionRepository->getImageDefiniton($specimen->herbCollection->institution)->herbNummerNrDigits . ".0f", $number);
                            } else {                                                // use it as it is
                                $filename .= $number;
                            }
                            break;
                    }
                } else {
                    $filename .= $part['text'];
                }
            }
        } else {    // standard filename, would be "<coll_short_prj>_<HerbNummer:reformat>"
            $filename = sprintf("%s_%0" . $this->imageDefinitionRepository->getImageDefiniton($specimen->herbCollection->institution)->herbNummerNrDigits . ".0f", $specimen->herbCollection->collShortPrj, $HerbNummer);
        }

        return $filename;
    }

    /**
     * create image manifest as an array for a given specimen with data from a Cantaloupe-Server with a djatoka-extension or another api
     * @return mixed[] manifest metadata
     */
    protected function createManifestFromExtendedCantaloupe(int $server_id, string $identifier, string $urlmanifestpre, ?string $urlmanifestBackend = ''): array
    {
        $sql = "SELECT iiif.manifest_backend, iiif.extension, img.imgserver_url, img.key
                                   FROM tbl_img_definition img
                                    LEFT JOIN herbar_pictures.iiif_definition iiif ON iiif.source_id_fk = img.source_id_fk
                                   WHERE img.img_def_ID = :server_id";
        $imgServer = $this->entityManager->getConnection()->executeQuery($sql, ['server_id' => $server_id])->fetchAssociative();

        if (empty($urlmanifestBackend)) {
            $urlmanifestBackend = substr($imgServer['manifest_backend'], 5);
        }

        // TODO example for curl request debugging
        //        curl_setopt($curl, CURLOPT_PROXY, 'http://mitmproxy:8080');

        switch ($imgServer['extension']) {
            case 'djatoka': // ask the djatoka extension for resources with metadata
                $data = [
                    'id' => '1',
                    'method' => 'listResourcesWithMetadata',
                    'params' => [
                        $imgServer['key'],
                        [
                            $identifier,
                            $identifier . "_%",
                            $identifier . "A",
                            $identifier . "B",
                            "tab_" . $identifier,
                            "obs_" . $identifier,
                            "tab_" . $identifier . "_%",
                            "obs_" . $identifier . "_%"
                        ]
                    ]
                ];

                $data_string =  (string) json_encode($data);
                $curl = curl_init();
                curl_setopt($curl, CURLOPT_URL, $urlmanifestBackend);
                curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
                curl_setopt($curl, CURLOPT_POST, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, $data_string);
                curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                curl_setopt(
                    $curl,
                    CURLOPT_HTTPHEADER,
                    ['Content-Type: application/json',
                        'Content-Length: ' . (int) strlen($data_string)]
                );

                $curl_response = curl_exec($curl);
                $obj = json_decode((string) $curl_response, true);

                break;
            case 's3proxy':  // the iiif-server uses a s3-backend via a proxy, which we can use


                try {
                    $request = new Request('GET', $urlmanifestBackend . "?prefix=$identifier");
                    $response = $this->client->sendRequest($request)->getBody()->getContents();

                    $xml = new SimpleXMLElement($response);

                    $obj['result'] = [];
                    // "Contents" gives an array of objects
                    foreach ($xml->Contents as $contents) {
                        if (!empty($contents->Key[0])) {
                            $filename = pathinfo((string)$contents->Key, PATHINFO_FILENAME);
                            // the backend only gives the filenames, to get the width and height we need to ask the iiif-server
                            $request = new Request('GET', $imgServer['imgserver_url'] . $filename . "/info.json");
                            $response = $this->client->sendRequest($request)->getBody()->getContents();
                            $data = json_decode($response, true);
                            $obj['result'][] = [
                                'identifier' => $filename,
                                'path' => '/' . $filename,
                                'width' => $data['width'],
                                'height' => $data['height']
                            ];
                        }
                    }
                } catch (Exception) {
                    return [];  //something went wrong, so consider it as "nothing found"
                }

                break;
            default:    // no extension or api present, so use the identifier as filename and ask the iiif-server for width and height
                try {
                    $request = new Request('GET', $imgServer['imgserver_url'] . $identifier . "/info.json");
                    $response = $this->client->sendRequest($request)->getBody()->getContents();
                    if (empty($response)) {
                        return [];
                    }
                    $data = json_decode($response, true);
                    $obj['result'][0] = [
                        'identifier' => $identifier,
                        'path' => '/' . $identifier,
                        'width' => $data['width'],
                        'height' => $data['height']
                    ];
                } catch (GuzzleException) {
                    return [];  //something went wrong, so consider it as "nothing found"
                }
        }

        if (empty($obj['result'])) {
            return [];  // nothing found
        }

        $result['@context'] = ['http://iiif.io/api/presentation/2/context.json',
            'http://www.w3.org/ns/anno.jsonld'];
        //$result['@id']      = $urlmanifestpre.$urlmanifestpost;
        $result['@type'] = 'sc:Manifest';
        //$result['label']      = $specimenID;
        $canvases = [];
        for ($i = 0; $i < count($obj['result']); $i++) {
            $canvases[] = [
                '@id' => $urlmanifestpre . '/c/' . $identifier . '_' . $i,
                '@type' => 'sc:Canvas',
                'label' => $obj['result'][$i]["identifier"],
                'height' => $obj['result'][$i]["height"],
                'width' => $obj['result'][$i]["width"],
                'images' => [
                    [
                        '@id' => $urlmanifestpre . '/i/' . $identifier . '_' . $i,
                        '@type' => 'oa:Annotation',
                        'motivation' => 'sc:painting',
                        'on' => $urlmanifestpre . '/c/' . $identifier . '_' . $i,
                        'resource' => [
                            '@id' => $imgServer['imgserver_url'] . str_replace('/', '!', substr($obj['result'][$i]["path"], 1)),
                            '@type' => 'dctypes:Image',
                            'format' => ((new SplFileInfo($obj['result'][$i]['path'])->getExtension() == 'jp2') ? 'image/jp2' : 'image/jpeg'),
                            'height' => $obj['result'][$i]["height"],
                            'width' => $obj['result'][$i]["width"],
                            'service' => [
                                '@context' => 'http://iiif.io/api/image/2/context.json',
                                '@id' => $imgServer['imgserver_url'] . str_replace('/', '!', substr($obj['result'][$i]["path"], 1)),
                                'profile' => 'http://iiif.io/api/image/2/level2.json',
                                'protocol' => 'http://iiif.io/api/image'
                            ],
                        ],
                    ],
                ]
            ];
        }
        $sequences = [
            '@id' => $urlmanifestpre . '#sequence-1',
            '@type' => 'sc:Sequence',
            'canvases' => $canvases,
            'label' => 'Current order',
            'viewingDirection' => 'left-to-right'
        ];
        $result['sequences'] = [$sequences];

        $result['thumbnail'] = [
            '@id' => $imgServer['imgserver_url'] . str_replace('/', '!', substr($obj['result'][0]["path"], 1)) . '/full/400,/0/default.jpg',
            '@type' => 'dctypes:Image',
            'format' => 'image/jpeg',
            'service' => [
                '@context' => 'http://iiif.io/api/image/2/context.json',
                '@id' => $imgServer['imgserver_url'] . str_replace('/', '!', substr($obj['result'][0]["path"], 1)),
                'profile' => 'http://iiif.io/api/image/2/level2.json',
                'protocol' => 'http://iiif.io/api/image'
            ],
        ];

        return $result;
    }


    /**
     * get array of metadata for a given specimen, where values are not empty
     * @param mixed[] $originalMetadata
     * @return mixed[]
     */
    protected function getMetadataWithValues(Specimens $specimenEntity, array $originalMetadata = []): array
    {
        $data = $this->getMetadata($specimenEntity, $originalMetadata);
        $result = [];
        foreach ($data as $row) {
            if (!empty($row['value'])) {
                $result[] = $row;
            }
        }
        return $result;
    }

    /**
     * get array of metadata for a given specimen
     * @param mixed[] $metadata
     * @return mixed[] array of metadata with label and value, where value can be either a string or an array of strings
    */
    protected function getMetadata(Specimens $specimenEntity, array $metadata = []): array
    {

        $dcData = $this->specimenService->getDublinCore($specimenEntity);
        foreach ($dcData as $label => $value) {
            $metadata[] = ['label' => $label,
                'value' => $value];
        }

        $dwcData = $this->specimenService->getDarwinCore($specimenEntity);
        foreach ($dwcData as $label => $value) {
            if (is_array($value)) {
                foreach ($value as $subValue) {
                    $metadata[] = ['label' => $label,
                        'value' => $subValue];
                }
            } else {
                $metadata[] = ['label' => $label,
                    'value' => $value];
            }
        }

        $collector = $specimenEntity->collector;
        $metadata[] = ['label' => 'CETAF_ID', 'value' => $this->specimenService->getStableIdentifier($specimenEntity)];
        $metadata[] = ['label' => 'dwciri:recordedBy', 'value' => $collector->wikidataId];
        if (!empty($collector->huhId)) {
            $metadata[] = ['label' => 'owl:sameAs', 'value' => $collector->huhId];
        }
        if (!empty($collector->viafId)) {
            $metadata[] = ['label' => 'owl:sameAs', 'value' => $collector->viafId];
        }
        if (!empty($collector->orcidId)) {
            $metadata[] = ['label' => 'owl:sameAs', 'value' => $collector->orcidId];
        }
        if (!empty($collector->wikidataId)) {
            $metadata[] = ['label' => 'owl:sameAs', 'value' => $collector->wikidataId];
            $metadata[] = ['label' => 'owl:sameAs', 'value' => "https://scholia.toolforge.org/author/" . basename($collector->wikidataId)];
        }

        foreach ($metadata as $key => $line) {
            if ($line['value'] === null) {
                continue;
            }

            if (is_array($line['value'])) {
                foreach ($line['value'] as $i => $value) {
                    if (str_starts_with((string)$value, 'http://') || str_starts_with((string)$value, 'https://')) {
                        $url = htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
                        $metadata[$key]['value'][$i] = "<a href=\"{$url}\">{$url}</a>";
                    }
                }
            } else {
                if (str_starts_with((string)$line['value'], 'http://') || str_starts_with((string)$line['value'], 'https://')) {
                    $url = htmlspecialchars((string)$line['value'], ENT_QUOTES, 'UTF-8');
                    $metadata[$key]['value'] = "<a href=\"{$url}\">{$url}</a>";
                }
            }
        }

        return $metadata;
    }
}
