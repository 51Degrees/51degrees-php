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

// An HTTPS server on 127.0.0.1 for CurlTransferTests. It takes the file of
// its certificate and key and a file that the tests keep locked, writes the
// port it listens on, and ends once that file isn't locked, as the tests have
// ended then. It answers one connection at a time by path:
//   /ok           200 with a small JSON body
//   /big          200 with a 300,000 byte body and no Content-Length
//   /big-length   200 that gives a Content-Length of 300,000 first
//   /largest      200 with a 262,144 byte body
//   /redirect     302 to /ok
//   /slow         200 after a second and a half
//   /closes       no answer, as the connection is closed
//   /closed       200 with the number of /closes requests so far

declare(strict_types=1);

// A client that stops reading, as the size cap and the time limit make it,
// leaves this end writing to a closed connection, which is expected.
set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);

$context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'verify_peer' => false]]);
$server = stream_socket_server(
    'ssl://127.0.0.1:0',
    $code,
    $message,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context
);
if ($server === false) {
    fwrite(STDERR, "The server could not listen: {$message}\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);

$closed = 0;
while (true) {
    $connection = stream_socket_accept($server, 5);
    if ($connection === false) {
        // Five seconds with no request, a plain HTTP request, or a failed
        // handshake gives no connection.
        $lock = fopen($argv[2], 'r');
        if ($lock === false || flock($lock, LOCK_SH | LOCK_NB)) {
            break;
        }
        fclose($lock);
        continue;
    }
    $request = '';
    while (!feof($connection) && strpos($request, "\r\n\r\n") === false) {
        $line = fgets($connection);
        if ($line === false) {
            break;
        }
        $request .= $line;
    }
    $path = explode(' ', $request)[1] ?? '/';
    $json = '{"keys":[]}';
    switch ($path) {
        case '/ok':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " .
                strlen($json) . "\r\nConnection: close\r\n\r\n" . $json);
            break;
        case '/big':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n");
            for ($i = 0; $i < 30; ++$i) {
                fwrite($connection, str_repeat('x', 10000));
            }
            break;
        case '/big-length':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 300000\r\nConnection: close\r\n\r\n");
            fwrite($connection, str_repeat('x', 300000));
            break;
        case '/largest':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: 262144\r\nConnection: close\r\n\r\n");
            fwrite($connection, str_repeat('x', 262144));
            break;
        case '/redirect':
            fwrite($connection, "HTTP/1.1 302 Found\r\nLocation: /ok\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            break;
        case '/slow':
            usleep(1500000);
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            break;
        case '/closes':
            ++$closed;
            break;
        case '/closed':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen((string) $closed) .
                "\r\nConnection: close\r\n\r\n" . $closed);
            break;
        default:
            fwrite($connection, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    }
    fclose($connection);
}
