<?php
declare(strict_types=1);

/*
 * Same-origin proxy to the ORK JSON service (2026-12-21).
 *
 * The page used to XHR https://ork.amtgard.com/orkservice/Json/ directly,
 * but Cloudflare challenges those cross-origin calls (403, cf-mitigated:
 * challenge), so the parks table silently stayed empty. The apps host can
 * reach the ORK origin directly over the VPC: the ORK security group
 * allows TCP 443 from 172.31.8.14/32 (amtgardapps), and container egress
 * NATs to that address. This proxy forwards only the three read calls the
 * page needs (GET) and its anonymous search counter (POST), with validated
 * parameters; it is not an open proxy and it never forwards a Token.
 *
 * The origin presents its ork.apps.amtgard.com Let's Encrypt certificate,
 * which expired 2026-02-27, so peer verification is off. The destination
 * is a pinned VPC address and the Host/SNI name is fixed here, so the
 * request cannot be redirected elsewhere by client input. Re-enable
 * verification once the origin certificate is renewed.
 */

const ORK_ORIGIN_IP = '172.31.0.252';
const ORK_ORIGIN_HOST = 'ork.apps.amtgard.com';

function ork_proxy_fail(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array('Status' => $status, 'Error' => $message, 'Detail' => null));
    exit;
}

function ork_proxy_string(string $name, int $maxLength, bool $required): ?string
{
    $value = $_GET[$name] ?? null;
    if ($value === null || $value === '') {
        if ($required) {
            ork_proxy_fail(400, "Missing parameter: $name");
        }
        return null;
    }
    if (!is_string($value) || strlen($value) > $maxLength) {
        ork_proxy_fail(400, "Invalid parameter: $name");
    }
    $value = trim($value);
    if ($required && $value === '') {
        ork_proxy_fail(400, "Missing parameter: $name");
    }
    return $value;
}

function ork_proxy_float(string $name, float $min, float $max): float
{
    $value = $_GET[$name] ?? null;
    if (!is_string($value) || !is_numeric($value)) {
        ork_proxy_fail(400, "Invalid parameter: $name");
    }
    $number = (float) $value;
    if ($number < $min || $number > $max) {
        ork_proxy_fail(400, "Invalid parameter: $name");
    }
    return $number;
}

function ork_proxy_int(string $name, int $min, int $max): int
{
    $value = $_GET[$name] ?? null;
    if (!is_string($value) || !preg_match('/^-?\d+$/', $value)) {
        ork_proxy_fail(400, "Invalid parameter: $name");
    }
    $number = (int) $value;
    if ($number < $min || $number > $max) {
        ork_proxy_fail(400, "Invalid parameter: $name");
    }
    return $number;
}

function ork_proxy_date(string $name): string
{
    $value = ork_proxy_string($name, 10, true);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        ork_proxy_fail(400, "Invalid parameter: $name");
    }
    return (string) $value;
}

/** A posted value matching $pattern, or '' when it was not sent. */
function ork_proxy_posted(string $name, string $pattern): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || ($value !== '' && !preg_match($pattern, $value))) {
        ork_proxy_fail(400, "Invalid parameter: $name");
    }
    return $value;
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if (!$isPost && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    ork_proxy_fail(405, 'Method not allowed');
}

$call = $isPost ? ($_POST['call'] ?? null) : ($_GET['call'] ?? null);
if ($isPost !== ($call === 'PlayStats/Record0')) {
    ork_proxy_fail(403, 'Call not allowed');
}
$params = array('request' => '');

switch ($call) {
    case 'Map/Geocode0':
        $params['call'] = $call;
        $params['address'] = ork_proxy_string('address', 200, true);
        foreach (array('city', 'state', 'postal_code') as $name) {
            $value = ork_proxy_string($name, 100, false);
            if ($value !== null) {
                $params[$name] = $value;
            }
        }
        break;

    case 'Park/PlayAmtgard0':
    case 'Event/PlayAmtgard0':
        // Event/PlayAmtgard is authorization-gated upstream; no Token is
        // forwarded, so it answers with its usual refusal. Park listings
        // and geocoding are the public reads the page depends on.
        $start = ork_proxy_date('start');
        $end = ork_proxy_date('end');
        if ($end < $start) {
            ork_proxy_fail(400, 'Invalid parameter: end');
        }
        // The page asks for a week (parks) or about six months (events);
        // cap the span so the proxy cannot make ORK scan unbounded ranges.
        $span = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days;
        if ($span === false || $span > 400) {
            ork_proxy_fail(400, 'Invalid parameter: end');
        }
        $params['call'] = $call;
        $params['latitude'] = ork_proxy_float('latitude', -90.0, 90.0);
        $params['longitude'] = ork_proxy_float('longitude', -180.0, 180.0);
        $params['start'] = $start;
        $params['end'] = $end;
        $params['distance'] = ork_proxy_int('distance', 1, 1000);
        $params['limit'] = ork_proxy_int('limit', 1, 50);
        break;

    case 'PlayStats/Record0':
        // ORK checks the values against its own lists. It needs every key
        // present, so unused ones are sent empty.
        $params['call'] = $call;
        foreach (array('step', 'method', 'click') as $name) {
            $params[$name] = ork_proxy_posted($name, '/^[a-z_]{1,24}$/D');
        }
        $params['park'] = ork_proxy_posted('park', '/^\d{1,9}$/D');
        foreach (array('latitude', 'longitude') as $name) {
            $params[$name] = ork_proxy_posted($name, '/^-?\d{1,3}(\.\d)?$/D');
        }
        break;

    default:
        ork_proxy_fail(403, 'Call not allowed');
}

$query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
$url = 'https://' . ORK_ORIGIN_IP . '/orkservice/Json/index.php' . ($isPost ? '' : '?' . $query);

$headers = array(
    'Host: ' . ORK_ORIGIN_HOST,
    'Accept: application/json',
    'X-ORK-Client: PlayAmtgardProxy/1.0',
);
// Preserve per-client rate limiting upstream (geocoding is capped per IP
// per day in ORK). Cloudflare puts the real client address in
// CF-Connecting-IP; the ORK nginx trusts that header from the VPC range.
$clientIp = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
if (is_string($clientIp) && filter_var($clientIp, FILTER_VALIDATE_IP) !== false) {
    $headers[] = 'CF-Connecting-IP: ' . $clientIp;
}

$ch = curl_init($url);
curl_setopt_array($ch, array(
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_MAXFILESIZE => 2097152,
    CURLOPT_HTTPHEADER => $headers,
    // Expired origin certificate; see the note at the top of this file.
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
    CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
));
if ($isPost) {
    curl_setopt($ch, CURLOPT_POSTFIELDS, $query);
}
$body = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$errno = curl_errno($ch);
curl_close($ch);

if ($body === false || $errno !== 0 || $status !== 200 || json_decode((string) $body) === null) {
    ork_proxy_fail(502, 'ORK service unavailable');
}

http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo $body;
