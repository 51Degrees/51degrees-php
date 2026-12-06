<?php

/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2026 51 Degrees Mobile Experts Limited, Davidson House,
 * Forbury Square, Reading, Berkshire, United Kingdom RG1 3EU.
 *
 * This Original Work is licensed under the European Union Public Licence
 * (EUPL) v.1.2 and is subject to its terms as set out below.
 *
 * If a copy of the EUPL was not distributed with this file, You can obtain
 * one at https://opensource.org/licenses/EUPL-1.2.
 *
 * The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
 * amended by the European Commission) shall be deemed incompatible for
 * the purposes of the Work and the provisions of the compatibility
 * clause in Article 5 of the EUPL shall not apply.
 *
 * If using the Work as, or as part of, a network application, by
 * including the attribution notice(s) required under Article 5 of the EUPL
 * in the end user terms of the application under an appropriate heading,
 * such notice(s) shall fulfill the requirements of that article.
 * ********************************************************************* */

declare(strict_types=1);

// A stand-in for the cloud service, served with PHP's built-in server for
// PaidPropertiesStandInTests. It answers the accessible properties and the
// results as the cloud service does for each resource key below, the
// evidence keys, and anything else with 404. Every key gets the device
// properties the mixed examples print. 'free-key' gets only Country, the
// one free IP intelligence property in Cloud V5 Basic, 'paid-key' every IP
// intelligence property the examples print, including the registration
// ones, and 'paid-key-without-areas' every one of those but Areas, as a
// paid key set up without it.

require __DIR__ . '/../examples/classes/ExampleConstants.php';

use fiftyone\pipeline\ipintelligence\examples\classes\ExampleConstants;

const KEYS_WITH_PAID_PROPERTIES = ['paid-key', 'paid-key-without-areas'];
const KEY_WITHOUT_AREAS = 'paid-key-without-areas';

/**
 * A product as the accessible properties list it, every property a string.
 *
 * @param array<string> $names
 * @return array<string, mixed>
 */
function product(array $names): array
{
    return [
        'DataTier' => 'CloudV4',
        'Properties' => array_map(static fn (string $name): array => [
            'Name' => $name,
            'Type' => 'String',
            'Category' => 'Stand-in',
            'DelayExecution' => false,
        ], $names),
    ];
}

/**
 * Results for the properties, each property's value its own name.
 *
 * @param array<string> $names
 * @return array<string, string>
 */
function results(array $names): array
{
    $values = [];
    foreach ($names as $name) {
        $values[strtolower($name)] = "{$name} value";
    }

    return $values;
}

$key = '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = strtolower((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if (preg_match('~^/api/v4/([^/]+)\.json$~', $path, $match) === 1) {
    $key = $match[1];
} else {
    $key = (string) ($_GET['resource'] ?? '');
}
$ip = in_array($key, KEYS_WITH_PAID_PROPERTIES, true)
    ? ExampleConstants::OUTPUT_PROPERTIES
    : ExampleConstants::FREE_CLOUD_PROPERTIES;
if ($key === KEY_WITHOUT_AREAS) {
    $ip = array_values(array_diff($ip, ['Areas']));
}
$device = ExampleConstants::DEVICE_OUTPUT_PROPERTIES;
header('Content-Type: application/json');

if ($method === 'GET' && $path === '/api/v4/accessibleproperties') {
    echo json_encode(['Products' => [
        'device' => product($device),
        'ip' => product($ip),
    ]]);

    return;
}
if ($method === 'GET' && $path === '/api/v4/evidencekeys') {
    echo json_encode(['header.User-Agent', 'query.client-ip-51d', 'server.client-ip-51d']);

    return;
}
if ($method === 'POST' && $key !== '') {
    echo json_encode([
        'device' => results($device),
        'ip' => results($ip),
        'javascriptProperties' => [],
    ]);

    return;
}
http_response_code(404);
echo json_encode(['errors' => ['Not found']]);
