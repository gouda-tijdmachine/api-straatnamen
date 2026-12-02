<?php

declare(strict_types=1);

require_once 'geoPHP.php';
require_once 'SparqlService.php';
require_once 'ResponseHelper.php';

class DataService
{
    private SparqlService $sparqlService;
    private $geoPHP;

    public function __construct()
    {
        $this->sparqlService = new SparqlService();
        $this->geoPHP = new GeoPHP();
    }

    public function geoJsonStreets($q, $limit, $offset, $type, $lat = 0, $lon = 0): array
    {
        $geojson = [
            "type" => "FeatureCollection",
            "features" => []
        ];

        $streets = $this->sparqlService->get_street_index($q, $limit, $offset, $type, $lat, $lon);
        foreach ($streets as $street) {
            if (isset($street['geometry']['value'])) {
                $feature = [
                    "type" => "Feature",
                    "properties" => [
                        "identifier" => $street['identifier']['value'],
                        "naam" => $street['naam']['value'],
                        "naam_alt" => $street['naam_alt']['value'] ?? null,
                        "type" => $street['type']['value']
                    ]
                ];
                $multiline = $this->geoPHP->load($street['geometry']['value'], 'wkt');
                $feature["geometry"] = json_decode($multiline->out('json'));

                $geojson["features"][] = $feature;
            }
        }

        return $geojson;

    }

    public function searchStreets($q, $limit, $offset, $type, $lat = 0, $lon = 0): array
    {
        $q = trim($q);
        $streets = [];
        foreach ($this->sparqlService->get_street_index($q, $limit, $offset, $type, $lat, $lon) as $street) {
            if (!empty($street['naam_alt']['value'])) {
                $alt_names = explode('|', $street['naam_alt']['value']);
            } else {
                $alt_names = null;
            }
            $streets[] = [
                'identifier' => $street['identifier']['value'],
                'naam' => $street['naam']['value'],
                'naam_alt' => $alt_names,
            ];
        }

        return [
            'straten' => $streets,
            'aantal' => count($streets)
        ];
    }

    /**
     * Hoogste wijzigingsdatum over de hele straatnamencollectie, als Unix-timestamp.
     */
    public function getIndexLastModified(): ?int
    {
        $result = $this->sparqlService->get_last_modified_index();

        return ResponseHelper::toTimestamp($result[0]['gewijzigd']['value'] ?? null);
    }

    /**
     * Vingerafdruk van de hele collectie, voor de ETag van de lijst-endpoints.
     */
    public function getIndexFingerprint(): string
    {
        return $this->sparqlService->datasetFingerprint();
    }

    /**
     * @return array{0: ?array, 1: ?int} straatgegevens en de wijzigingsdatum als timestamp
     */
    public function getStreet($straatidentifier): array
    {
        $street = $this->sparqlService->get_street($straatidentifier);

        if (empty($street)) {
            return [null, null];
        }

        if (!empty($street[0]['geometry']['value'])) {
            $multipoint = $this->geoPHP->load($street[0]['geometry']['value'], 'wkt');
            $geometry = json_decode($multipoint->out('json'));
        } else {
            $geometry = null;
        }

        if (!empty($street[0]['alt_names_grouped']['value'])) {
            $alt_names = explode('|', $street[0]['alt_names_grouped']['value']);
        } else {
            $alt_names = null;
        }

        // Een straat kan in geen, één of meer buurten liggen. GROUP_CONCAT heeft geen vaste volgorde,
        // dus sorteren voor een stabiele response.
        if (!empty($street[0]['buurten_grouped']['value'])) {
            $buurten = explode('|', $street[0]['buurten_grouped']['value']);
            sort($buurten);
        } else {
            $buurten = null;
        }

        // Uitleg bij een problematische straatnaam hoort bij de naamgeving en gaat daarom,
        // gescheiden door een newline, mee in genoemd_naar, per taal met de uitleg in diezelfde
        // taal. Het losse veld problematisch (alleen Nederlands) is deprecated en blijft alleen
        // voor achterwaartse compatibiliteit staan. Alle taalvarianten zijn optioneel.
		// 1-10-2026 > besloten om problematisch niet te deprecaten, om het los te houden
		//             en in gui een aparte kop toe te voegen, dit alles ivm met redactie van alle teksten
		
        $tekst = static function (string $veld) use ($street): ?string {
            $waarde = $street[0][$veld]['value'] ?? null;
            return ($waarde === null || $waarde === '') ? null : $waarde;
        };
        $genoemdNaar = [];
        $ligging = [];
		$problematisch = [];
		
        foreach (['', '_en', '_fr', '_de'] as $taal) {
            $naar = $tekst('genoemd_naar' . $taal);
            #$uitleg = $tekst('problematisch' . $taal);
            #if ($uitleg !== null) {
            #    $naar = ($naar === null) ? $uitleg : $naar . "\n\n" . $uitleg;
            #}
            $genoemdNaar['genoemd_naar' . $taal] = $naar;
            $ligging['ligging' . $taal] = $tekst('ligging' . $taal);
			$problematisch['problematisch' . $taal] = $tekst('problematisch' . $taal);
        }

        $streetData = [
            'identifier' => $straatidentifier,
            'naam' => $street[0]['naam']['value'],
            'alt_names' => $alt_names,
            ...$genoemdNaar,
            ...$ligging,
            'buurten' => $buurten,
            'vermeldingen' => $street[0]['vermeldingen']['value'] ?? null,
            'sinds' => isset($street[0]['sinds']['value']) ? (int)substr($street[0]['sinds']['value'], 0, 4) : null,
            ...$problematisch,
            'geometry' => $geometry,
             'type' => $street[0]['type']['value'],
        ];

        return [$streetData, ResponseHelper::toTimestamp($street[0]['gewijzigd']['value'] ?? null)];
    }

    /**
     * @return array{0: int, 1: array, 2: ?int} aantal, afbeeldingen en de wijzigingsdatum als timestamp
     */
    public function getImages($straatidentifier, $limit, $offset): array
    {

        $allphotos = $this->sparqlService->get_photos_street($straatidentifier, $limit, $offset);

        if (empty($allphotos)) {
            return [0, [], null];
        }
        $aantalfotos = count($allphotos);

        // Geldt voor alle afbeeldingen van de straat, niet alleen voor de opgevraagde pagina,
        // zodat de Last-Modified niet afhangt van limit/offset.
        $gewijzigd = ResponseHelper::toTimestamp($allphotos[0]['gewijzigd']['value'] ?? null);

        if ($aantalfotos > $offset) {
            $partphotos = array_slice($allphotos, $offset, $limit);
        } else {
            return [$aantalfotos, [], $gewijzigd];
        }
        $fotos = [];
        foreach ($partphotos as $foto) {
            $iiif = $foto['iiif_info_json']['value'] ?? '';
            $fotos[] = [
                'identifier' => $foto['identifier']['value'] ?? '',
                'titel' => $foto['titel']['value'] ?? '',
                // o:thumbnail_urls/o:square zit niet meer in de RDF-export; val terug op dezelfde
                // IIIF-bron als 'image'.
                'thumbnail' => !empty($foto['thumbnail']['value'])
                    ? $foto['thumbnail']['value']
                    : (!empty($iiif) ? str_replace("info.json", "full/250,/0/default.jpg", $iiif) : ''),
                'image' => !empty($iiif) ? str_replace("info.json", "full/500,/0/default.jpg", $iiif) : '',
                'iiif_info_json' => $iiif,
                'vervaardiger' => $foto['vervaardiger']['value'] ?? null,
                'url' => $foto['url']['value'] ?? null,
                'datering' => $foto['datering']['value'] ?? null,
                'inventarisnummer' => $foto['inventarisnummer']['value'] ?? null,
                'bronbronorganisatie' => (!empty($foto['url']['value']) && strstr($foto['url']['value'], 'samh.nl') !== false) ? 'Streekarchief Midden-Holland' : 'Rijksdienst voor het Cultureel Erfgoed'
            ];
        }

        return [$aantalfotos, $fotos, $gewijzigd];
    }
}
