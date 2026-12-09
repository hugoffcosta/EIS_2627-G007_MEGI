<?php
/** Public Portuguese address search. No session lock while contacting geocoders. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}
$query = $_GET['q'] ?? '';
if (!is_string($query) || !preg_match('//u', $query) || mb_strlen(trim($query)) > 200) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Enter an address of up to 200 characters.']);
    exit;
}
$query = trim(preg_replace('/\s+/u', ' ', $query));
if (mb_strlen($query) < 3) {
    echo json_encode(['ok' => true, 'places' => []]);
    exit;
}

function addressProviderJson(string $url): array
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
    $data = addressProviderJson('https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?' . http_build_query([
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
        $data = addressProviderJson('https://photon.komoot.io/api/?' . http_build_query([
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
if (!$available) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Address services are temporarily unavailable. Please try again or select a point on the map.']);
    exit;
}
echo json_encode(['ok' => true, 'places' => $places, 'provider' => $provider], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
