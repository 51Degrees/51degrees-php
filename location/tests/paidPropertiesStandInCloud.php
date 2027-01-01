<?php

/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2027 51 Degrees Mobile Experts Limited, Davidson House,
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
// evidence keys, and anything else with 404. 'paid-key' is answered as a
// paid key that returns State, County, Town and Road, and any other key as
// a free key that returns only Country and JavaScript. Every key gets
// IsMobile for the example that adds device detection.

const PAID_KEY = 'paid-key';

// A free key whose country has an ampersand in its name.
const AMPERSAND_KEY = 'ampersand-key';

// The location properties a free key returns, with the value of each. In
// Cloud V5 Basic a free key returns the country and JavaScript.
const FREE_LOCATION = [
    'Country' => 'United Kingdom',
    'JavaScript' => ''
];

// The location properties that need a paid key, with the value of each.
// The address, such as the state, county, town and road, needs a paid key.
const PAID_LOCATION = [
    'State' => 'England',
    'County' => 'Berkshire',
    'Town' => 'Reading',
    'Road' => 'Forbury Road'
];

/**
 * A product as the accessible properties list it, at the given data tier.
 *
 * @param array<string, mixed> $values The properties, with their values
 * @return array<string, mixed>
 */
function product(array $values, string $tier): array
{
    $properties = [];
    foreach ($values as $name => $value) {
        $properties[] = [
            'Name' => $name,
            'Type' => is_bool($value) ? 'Boolean' : ($name === 'JavaScript' ? 'JavaScript' : 'String'),
            'Category' => 'Stand-in',
            'DelayExecution' => false
        ];
    }

    return ['DataTier' => $tier, 'Properties' => $properties];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = strtolower((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$key = preg_match('~^/api/v4/([^/]+)\.json$~', $path, $match) === 1
    ? $match[1]
    : (string) ($_GET['resource'] ?? '');
$location = $key === PAID_KEY ? FREE_LOCATION + PAID_LOCATION : FREE_LOCATION;
if ($key === AMPERSAND_KEY) {
    $location['Country'] = 'Trinidad & Tobago';
}
$device = ['IsMobile' => false];
header('Content-Type: application/json');

if ($method === 'GET' && $path === '/api/v4/accessibleproperties') {
    echo json_encode(['Products' => [
        'location' => product($location, $key === PAID_KEY ? 'CloudV5Pro' : 'CloudV5Basic'),
        'device' => product($device, $key === PAID_KEY ? 'CloudV5Essentials' : 'CloudV5Basic')
    ]]);

    return;
}
if ($method === 'GET' && $path === '/api/v4/evidencekeys') {
    echo json_encode(['query.51D_Pos_latitude', 'query.51D_Pos_longitude', 'header.User-Agent']);

    return;
}
if ($method === 'POST' && $key !== '') {
    echo json_encode([
        'location' => array_change_key_case($location),
        'device' => array_change_key_case($device),
        'javascriptProperties' => []
    ]);

    return;
}
http_response_code(404);
echo json_encode(['errors' => ['Not found']]);
