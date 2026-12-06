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

// A stand-in for the cloud service, served with PHP's built-in server for
// PaidPropertiesStandInTests. It answers the accessible properties and the
// device results as the cloud service does for each resource key below,
// the evidence keys, and anything else with 404.

// The device properties a free resource key returns, with the value the
// stand-in gives each. IsMobile and DeviceType are in the free Cloud V5
// Basic product.
const FREE_PROPERTIES = [
    'IsMobile' => ['Boolean', true],
    'DeviceType' => ['String', 'SmartPhone']
];

// The device properties that need a paid resource key, with the value the
// stand-in gives each.
const PAID_PROPERTIES = [
    'PlatformName' => ['String', 'Android'],
    'PlatformVersion' => ['String', '9.0'],
    'BrowserName' => ['String', 'Samsung Browser'],
    'BrowserVersion' => ['String', '10.1'],
    'HardwareVendor' => ['String', 'Samsung'],
    'HardwareName' => ['Array', ['Galaxy S9']]
];

// The resource keys the stand-in knows, each with the paid properties it
// returns. The first is a free key, the second a paid key with every
// paid property, and the third a paid key set up with only some of them.
// Any other key is answered as a free key.
const KEYS = [
    'free-key' => [],
    'paid-key' => ['PlatformName', 'PlatformVersion', 'BrowserName', 'BrowserVersion', 'HardwareVendor', 'HardwareName'],
    'paid-key-without-some' => ['HardwareVendor']
];

/**
 * The device properties the key returns, with their types and values.
 *
 * @return array<string, array{0: string, 1: mixed}>
 */
function propertiesOf(string $key): array
{
    return FREE_PROPERTIES + array_intersect_key(
        PAID_PROPERTIES,
        array_flip(KEYS[$key] ?? [])
    );
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = strtolower((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
header('Content-Type: application/json');

if ($method === 'GET' && $path === '/api/v4/accessibleproperties') {
    $properties = [];
    foreach (propertiesOf((string) ($_GET['resource'] ?? '')) as $name => [$type]) {
        $properties[] = [
            'Name' => $name,
            'Type' => $type,
            'Category' => 'Device',
            'DelayExecution' => false
        ];
    }
    echo json_encode(['Products' => ['device' => [
        'DataTier' => 'CloudV4Free',
        'Properties' => $properties
    ]]]);

    return;
}
if ($method === 'GET' && $path === '/api/v4/evidencekeys') {
    echo json_encode(['header.User-Agent', 'query.User-Agent']);

    return;
}
if ($method === 'POST' && preg_match('~^/api/v4/([^/]+)\.json$~', $path, $key) === 1) {
    $device = [];
    foreach (propertiesOf($key[1]) as $name => [, $value]) {
        $device[strtolower($name)] = $value;
    }
    echo json_encode(['device' => $device]);

    return;
}
http_response_code(404);
echo json_encode(['errors' => ['Not found']]);
