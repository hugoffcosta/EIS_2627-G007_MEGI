<?php
/** Shared Portuguese geocoding for order addresses and courier registration locations. */
class AddressService
{
private static function providerJson(string $url): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 2500,
        CURLOPT_TIMEOUT_MS => 4000,
        CURLOPT_USERAGENT => 'TrustPort-AddressSearch/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($handle);
    $code = curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($body === false || $code !== 200) {
        throw new RuntimeException('Geocoder HTTP ' . $code . ': ' . $error);
    }
    $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($data) || isset($data['error'])) {
        throw new RuntimeException('Invalid geocoder response.');
    }
    return $data;
}


    public function search(string $query): array
    {
$places = [];
$seen = [];
$add = static function ($label, $latitude, $longitude, $matchType = '') use (&$places, &$seen): void {
    if (!is_string($label) || trim($label) === '' || !is_numeric($latitude) || !is_numeric($longitude)) return;
    $latitude = (float) $latitude;
    $longitude = (float) $longitude;
    if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) return;
    $key = mb_strtolower($label) . ':' . round($latitude, 6) . ':' . round($longitude, 6);
    if (isset($seen[$key])) return;
    $seen[$key] = true;
    $places[] = ['label' => $label, 'latitude' => $latitude, 'longitude' => $longitude, 'match_type' => $matchType];
};
$available = false;
$provider = null;
try {
    $data = self::providerJson('https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?' . http_build_query([
        'f' => 'json', 'SingleLine' => $query, 'sourceCountry' => 'PRT',
        'maxLocations' => 50, 'outSR' => 4326, 'outFields' => 'Country,LongLabel,Addr_type',
    ]));
    if (!isset($data['candidates']) || !is_array($data['candidates'])) throw new RuntimeException('Missing candidates.');
    $available = true;
    $provider = 'Esri';
    foreach ($data['candidates'] as $candidate) {
        if (($candidate['attributes']['Country'] ?? '') !== 'PRT') continue;
        $type = $candidate['attributes']['Addr_type'] ?? '';
        $matchType = ['PointAddress' => 'Address point', 'Subaddress' => 'Address point', 'StreetAddress' => 'Estimated street number', 'StreetName' => 'Street', 'Locality' => 'City / area', 'Postal' => 'Postal code', 'POI' => 'Place'][$type] ?? 'Approximate location';
        $add($candidate['attributes']['LongLabel'] ?? $candidate['address'] ?? null, $candidate['location']['y'] ?? null, $candidate['location']['x'] ?? null, $matchType);
    }
} catch (Throwable $e) {
    error_log('Address search primary: ' . $e->getMessage());
}
// An independent source also helps when the first catalogue has no matches.
if (!$places) {
    try {
        $data = self::providerJson('https://photon.komoot.io/api/?' . http_build_query([
            'q' => $query, 'countrycode' => 'PT', 'limit' => 50, 'lang' => 'en',
        ]));
        if (!isset($data['features']) || !is_array($data['features'])) throw new RuntimeException('Missing features.');
        $available = true;
        $provider = 'OpenStreetMap / Photon';
        foreach ($data['features'] as $feature) {
            $p = $feature['properties'] ?? [];
            if (strtoupper($p['countrycode'] ?? '') !== 'PT' || ($feature['geometry']['type'] ?? '') !== 'Point') continue;
            $label = implode(', ', array_unique(array_filter([
                $p['name'] ?? '', trim(($p['street'] ?? '') . ' ' . ($p['housenumber'] ?? '')),
                $p['postcode'] ?? '', $p['city'] ?? $p['town'] ?? $p['village'] ?? '', $p['state'] ?? '',
            ])));
            $add($label, $feature['geometry']['coordinates'][1] ?? null, $feature['geometry']['coordinates'][0] ?? null);
        }
    } catch (Throwable $e) {
        error_log('Address search fallback: ' . $e->getMessage());
    }
}
        if (!$available) throw new RuntimeException('Address services are temporarily unavailable. Please try again.',503);
        return ['places'=>$places,'provider'=>$provider];
    }
    public function resolve(string $address,string $postal,string $city=''): array
    {
        $address=trim($address);$postal=trim($postal);$city=trim($city);
        if(mb_strlen($address)<3||mb_strlen($address)>255||!preg_match('/^[0-9]{4}-[0-9]{3}$/D',$postal)||mb_strlen($city)>100)throw new InvalidArgumentException('Enter a complete address and a valid postal code to find the coordinates.');
        $data=$this->search(implode(', ',array_filter([$address,$postal,$city,'Portugal'])));
        if(!$data['places'])throw new InvalidArgumentException('No coordinates were found for this address and postal code. Please check the address.');
        $place=$data['places'][0];
        return ['base_lat'=>round($place['latitude'],6),'base_long'=>round($place['longitude'],6),'label'=>$place['label'],'match_type'=>$place['match_type']];
    }
}
