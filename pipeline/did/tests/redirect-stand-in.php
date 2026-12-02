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
 * A stand-in cloud for RedirectTest, run by PHP's built-in server as its
 * router with a folder of its own as the document root. Each request is
 * added as one line, the method and the path with its query, to
 * requests.log in that folder. Where answer.json in the folder gives a
 * status and a location, the request is answered with that status and a
 * Location of the location followed by the path and query asked for.
 * Otherwise it is answered 200 with an empty JSON object.
 */

declare(strict_types=1);

$folder = (string) $_SERVER['DOCUMENT_ROOT'];
file_put_contents(
    $folder . '/requests.log',
    $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . "\n",
    FILE_APPEND | LOCK_EX
);

$answer = is_file($folder . '/answer.json')
    ? json_decode((string) file_get_contents($folder . '/answer.json'), true)
    : null;
header('Content-Type: application/json');
if (is_array($answer) && isset($answer['status'], $answer['location'])) {
    header('Location: ' . $answer['location'] . $_SERVER['REQUEST_URI']);
    http_response_code((int) $answer['status']);
    echo '{"moved":"' . $_SERVER['REQUEST_URI'] . '"}';
    return true;
}
http_response_code(200);
echo '{}';
return true;
