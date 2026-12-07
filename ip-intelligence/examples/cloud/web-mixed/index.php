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

/*
 * Combined device detection + IP intelligence (cloud) web example.
 * Mirrors ip-intelligence-dotnet-examples Cloud/Mixed/GettingStarted-Web: one
 * cloud pipeline (a single CloudRequestEngine) feeds both the device detection
 * and IP intelligence cloud engines, rendered with the 51Degrees template.
 * The built-in PHP server sends every request for a path that is not a file
 * to this script, so it also serves the client-side script at
 * /51Degrees.core.js and answers that script's callback at /json.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use fiftyone\pipeline\core\Utils;
use fiftyone\pipeline\devicedetection\DeviceDetectionPipelineBuilder;
use fiftyone\pipeline\ipintelligence\IpIntelligenceCloud;
use fiftyone\pipeline\ipintelligence\examples\classes\ExampleConstants;
use fiftyone\pipeline\ipintelligence\examples\classes\ExampleUtils;

$ip = isset($_GET['client-ip']) && $_GET['client-ip'] !== '' ? trim((string) $_GET['client-ip']) : '8.8.8.8';
$resourceKey = ExampleUtils::getResourceKey();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

$error = null;
$errorLink = null;
// What to do about the IP intelligence properties the resource key does not
// return, when they need a paid one.
$paidKeyNote = null;
$dd = [];
$ipi = [];
$evidence = [];

function apvStr($data, string $key): string
{
    try {
        $apv = $data->get($key);
        if ($apv === null || !$apv->hasValue) {
            return 'Unknown';
        }
        $v = $apv->value;
        if (is_bool($v)) {
            return $v ? 'True' : 'False';
        }
        return is_array($v) ? implode(', ', array_map(static fn ($x) => is_array($x) ? ($x['value'] ?? '') : (string) $x, $v)) : (string) $v;
    } catch (\Throwable $e) {
        return 'Unknown';
    }
}

if (!$resourceKey) {
    $error = 'No resource key configured. Set the _51DEGREES_RESOURCE_KEY environment variable before starting the server. It must be authorised for both device detection and IP intelligence.';
    $errorLink = 'https://51degrees.com/configure/?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-cloud-web-mixed-index.php&utm_term=resource-key-required';
} else {
    try {
        $builder = new DeviceDetectionPipelineBuilder([
            'resourceKey' => $resourceKey,
            'javascriptBuilderSettings' => [
                // The client-side script posts the evidence it gathers here.
                'endpoint' => '/json',
                // Store the client-side results as cookies, so that later
                // requests carry them to server-side detection.
                'enableCookies' => true,
            ],
        ]);
        $builder->add(new IpIntelligenceCloud());
        $pipeline = $builder->build();

        // A Flow Data is for this one request. PHP runs each request on one
        // thread, so nothing else uses it at the same time. A Flow Data
        // must not be used by two threads at once, so never keep one for
        // another request or hand it to another thread.
        $flowData = $pipeline->createFlowData();
        // Headers, cookies, the query string and the form fields the
        // client-side script posts. The address to look up is query
        // evidence, which the cloud request prefers to the address the
        // request came from.
        $flowData->evidence->setFromWebRequest();
        $flowData->evidence->set('query.client-ip', $ip);

        // The script and its callback. Utils processes the flow data itself
        // and sets the cache headers, so a browser revalidating its copy
        // gets a 304 without any processing.
        if ($path === '/51Degrees.core.js') {
            Utils::javascriptResponse($flowData)->send();
            exit;
        }

        if ($path === '/json') {
            Utils::jsonResponse($flowData)->send();
            exit;
        }

        $result = $flowData->process();

        // Ask the browser for the User-Agent Client Hints detection uses.
        Utils::setResponseHeader($flowData);

        $device = $result->device;
        $dd = [
            'Hardware Vendor' => apvStr($device, 'hardwarevendor'),
            'Hardware Name' => apvStr($device, 'hardwarename'),
            'Device Type' => apvStr($device, 'devicetype'),
            'Platform Name' => apvStr($device, 'platformname'),
            'Platform Version' => apvStr($device, 'platformversion'),
            'Browser Name' => apvStr($device, 'browsername'),
            'Browser Version' => apvStr($device, 'browserversion'),
            'Screen Width (pixels)' => apvStr($device, 'screenpixelswidth'),
            'Screen Height (pixels)' => apvStr($device, 'screenpixelsheight'),
            'Device Id' => apvStr($device, 'deviceid'),
        ];

        // Only Country is free in Cloud V5 Basic. Every other IP
        // intelligence property, the registration ones included, needs a
        // paid resource key. One the key in use does not return says so, and
        // its value is not read.
        $ipData = $result->ip;
        // The page shows every property the getting started examples print
        // but Areas.
        $missing = ExampleUtils::getMissingPaidProperties(
            $pipeline->getElement('ip'),
            array_values(array_diff(ExampleConstants::OUTPUT_PROPERTIES, ['Areas']))
        );
        $missingKeys = array_map('strtolower', $missing);
        $ipValue = static fn (string $key): string => in_array($key, $missingKeys, true)
            ? ExampleUtils::NEEDS_PAID_KEY
            : apvStr($ipData, $key);
        $ipi = [
            'Registered Name' => $ipValue('registeredname'),
            'Registered Owner' => $ipValue('registeredowner'),
            'Registered Country' => $ipValue('registeredcountry'),
            'IP Range Start' => $ipValue('iprangestart'),
            'IP Range End' => $ipValue('iprangeend'),
            'Country' => $ipValue('country'),
            'Country Code' => $ipValue('countrycode'),
            'Country Code 3' => $ipValue('countrycode3'),
            'Region' => $ipValue('region'),
            'State' => $ipValue('state'),
            'Town' => $ipValue('town'),
            'Latitude' => $ipValue('latitude'),
            'Longitude' => $ipValue('longitude'),
            'Accuracy Radius' => $ipValue('accuracyradiusmin'),
            'Time Zone Offset' => $ipValue('timezoneoffset'),
        ];
        if ($missing !== []) {
            $paidKeyNote = ExampleUtils::getPaidPropertiesMessageHtml($missing, __FILE__);
        }

        $evidence = $flowData->evidence->getAll();
    } catch (\Throwable $e) {
        // The cloud request engine puts the request URL, which carries the
        // resource key, in its error text - so never render it, and log it
        // with the key left out.
        error_log('IP intelligence example failed: ' . ExampleUtils::withoutKey($e->getMessage(), $resourceKey));
        $error = 'The lookup could not be completed. See the server log for details.';
    }
}

// The script and its callback answer a failed lookup with an error status,
// not with the page.
if ($path === '/51Degrees.core.js' || $path === '/json') {
    http_response_code(500);
    exit;
}

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function renderRows(array $rows): string
{
    $out = '';
    $i = 0;
    foreach ($rows as $label => $value) {
        $alt = ($i % 2 === 0) ? ' c-eg-table__row--alt' : '';
        $out .= '<tr class="c-eg-table__row' . $alt . '">'
            . '<td class="c-eg-table__cell c-eg-table__cell--key">' . h($label) . ':</td>'
            . '<td class="c-eg-table__cell">' . h($value) . '</td></tr>';
        ++$i;
    }
    return $out;
}

$evidenceRows = '';
$ei = 0;
foreach ($evidence as $k => $v) {
    $alt = ($ei % 2 === 0) ? ' c-eg-table__row--alt' : '';
    // Evidence values are not all strings, for example query.sequence.
    $v = is_scalar($v) ? (string) $v : (string) json_encode($v);
    $evidenceRows .= '<tr class="c-eg-table__row' . $alt . '"><td class="c-eg-table__cell c-eg-table__cell--key">' . h($k) . '</td><td class="c-eg-table__cell">' . h($v) . '</td></tr>';
    ++$ei;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Device Detection + IP Intelligence Example</title>
    <link rel="stylesheet" href="css/examples-main.min.css" />
</head>
<body>
    <div class="c-eg-page">
        <h2 class="c-eg-page__title">Combined device detection and IP intelligence example</h2>
        <p class="c-eg-page__lead">
            This example demonstrates the use of the Pipeline API to perform both device detection and
            IP intelligence lookups within a single PHP web project, using the 51Degrees cloud service.
            A single cloud request serves both engines.
        </p>

        <?php if ($error): ?>
            <div class="c-eg-alert"><?= h($error) ?><?php if ($errorLink !== null): ?> <a href="<?= h($errorLink) ?>">Create a resource key</a>.<?php endif; ?></div>
        <?php else: ?>
        <div id="content">
            <form method="get" action="" class="c-eg-form">
                <div class="c-eg-form__row">
                    <label class="b-label" for="client-ip">IP Address Lookup:</label>
                    <input class="b-input" type="text" id="client-ip" name="client-ip" value="<?= h($ip) ?>"
                           placeholder="e.g., 8.8.8.8">
                    <button class="b-btn" type="submit">Look Up</button>
                </div>
            </form>

            <div class="c-eg-columns">
                <div>
                    <h3 class="c-eg-page__heading">Device detection results</h3>
                    <table class="c-eg-table">
                        <thead class="c-eg-table__head">
                            <tr class="c-eg-table__row">
                                <th class="c-eg-table__cell">Property</th>
                                <th class="c-eg-table__cell">Value</th>
                            </tr>
                        </thead>
                        <tbody><?= renderRows($dd) ?></tbody>
                    </table>
                </div>
                <div>
                    <h3 class="c-eg-page__heading">IP intelligence results</h3>
                    <table class="c-eg-table">
                        <thead class="c-eg-table__head">
                            <tr class="c-eg-table__row">
                                <th class="c-eg-table__cell">Property</th>
                                <th class="c-eg-table__cell">Value</th>
                            </tr>
                        </thead>
                        <tbody><?= renderRows($ipi) ?></tbody>
                    </table>
                    <?php if ($paidKeyNote !== null): ?>
                        <div class="c-eg-message">
                            <p class="c-eg-message__text"><?= $paidKeyNote ?></p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <details class="c-eg-details">
                <summary>Evidence used</summary>
                <table class="c-eg-table">
                    <thead class="c-eg-table__head">
                        <tr class="c-eg-table__row">
                            <th class="c-eg-table__cell">Key</th>
                            <th class="c-eg-table__cell">Value</th>
                        </tr>
                    </thead>
                    <tbody><?= $evidenceRows ?></tbody>
                </table>
            </details>
        </div>
        <?php endif; ?>

        <?= ExampleUtils::getFindOutMoreHtml(__FILE__) ?>
    </div>

    <?php
    // With no results the script has nothing to refine and answers with an
    // error status, so the page only asks for it when there are results.
    if (!$error): ?>
    <!--
        51Degrees.core.js carries the results as JSON, gathers evidence in the
        browser, posts it to /json and raises the 'complete' event with the
        refined results. The shared helper in js/examples.min.js subscribes to
        that event and appends a table of the client-side results to #content.
    -->
    <script src="/51Degrees.core.js"></script>
    <script src="js/examples.min.js"></script>
    <script>
        window.onload = function () {
            fodExamples.bindDeviceCallback({ targetId: "content" });
        };
    </script>
    <?php endif; ?>
</body>
</html>
