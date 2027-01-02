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

// A stand-in for the cloud service, served with PHP's built-in server for
// HumanConfidenceGateTests. The test writes how it answers to a file named
// after the stand-in's port in the temporary folder, ending .mode, and it
// adds each request it gets, as a line of JSON, to the one ending .log.
//
// Modes: high, low and medium answer with that level. unreadable answers
// High with a status other than success, error answers High with status
// 500, notjson answers with a page, novalue answers with no value, and slow
// answers High after 3 seconds. It stands in for GA4 at /mp/collect too,
// which answers 204 in every mode.

$files = sys_get_temp_dir() . '/hc-gate-stand-in-' . (int) ($_SERVER['SERVER_PORT'] ?? 0);
$mode = trim((string) file_get_contents($files . '.mode'));
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
file_put_contents(
    $files . '.log',
    json_encode([
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'path' => $path,
        'query' => $_SERVER['QUERY_STRING'] ?? '',
        'contentType' => $_SERVER['CONTENT_TYPE'] ?? null,
        'license' => $_SERVER['HTTP_X_51D_LICENSE_KEY'] ?? null,
        'body' => (string) file_get_contents('php://input')
    ]) . "\n",
    FILE_APPEND | LOCK_EX
);
header('Content-Type: application/json');

if ($path === '/api/v4/evidencekeys') {
    echo json_encode([
        'header.user-agent',
        'header.sec-ch-ua',
        'header.protocol',
        'header.request-method',
        'header.signature',
        'header.signature-input',
        'header.ja4',
        'header.h2',
        'header.client-ip',
        'header.referer',
        'header.cookie',
        'header.authorization',
        'header.proxy-authorization',
        'query.client-ip'
    ]);

    return;
}
if ($path === '/mp/collect') {
    http_response_code(204);

    return;
}
if ($mode === 'slow') {
    sleep(3);
}
$level = ['high' => 'High', 'low' => 'Low', 'medium' => 'Medium'][$mode] ?? 'High';
if ($mode === 'error') {
    http_response_code(500);
}
if ($mode === 'notjson') {
    header('Content-Type: text/html');
    echo '<html><body>Not JSON</body></html>';

    return;
}
if ($path === '/api/v4/hc/redeem') {
    echo json_encode([
        'status' => $mode === 'unreadable' ? 'unreadable' : 'success',
        'humanConfidence' => $level
    ]);

    return;
}
if ($path === '/api/v4/json') {
    echo json_encode(['derived' => $mode === 'novalue'
        ? ['humanconfidence' => null, 'humanconfidencenullreason' => 'No value']
        : ['humanconfidence' => $level, 'humanconfidencesource' => 'Passive']]);

    return;
}
http_response_code(404);
echo json_encode(['errors' => ['Not found']]);
