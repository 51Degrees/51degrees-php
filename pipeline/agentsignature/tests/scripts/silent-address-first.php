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

// Fetches /ok from the HTTPS server of CurlTransferTests through a client
// whose first address never answers, and prints, as JSON, the status, the
// error, and the addresses it started. It takes the file of the server's
// certificate, the server's port, and the address that never answers with
// its port, joined by '|', and 'not run' where curl isn't to be run for that
// address. The test turns the stream functions off, as the client needs none
// to move on to the next address.

declare(strict_types=1);

// The package's own vendor folder, or the root one of this repository, as
// tests/bootstrap.php finds it.
$folder = dirname(__DIR__, 2);
while (!is_file($folder . '/vendor/autoload.php') && dirname($folder) !== $folder) {
    $folder = dirname($folder);
}
require $folder . '/vendor/autoload.php';

require dirname(__DIR__) . '/classes/ClientTime.php';

use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\ClientTime;

// The time moves without waiting until the second address starts.
ClientTime::stop();
if (($argv[4] ?? '') === 'not run') {
    ClientTime::neverAnswer();
}
$started = [];
$local = ['8.8.8.8' => $argv[3], '1.1.1.1' => '127.0.0.1'];
$client = new CurlHttpClient(
    $argv[1],
    static fn (string $host): array => array_keys($local),
    static function (string $address) use ($local, &$started): string {
        $started[] = $address;
        if ($address === '1.1.1.1') {
            ClientTime::waitUntilReady();
        }

        return $local[$address];
    }
);
$response = $client->start('https://directory.example:' . $argv[2] . '/ok', [], 1000, 60000)->wait(60000);
echo json_encode([$response === null ? null : $response->status, $response === null ? null : $response->error, $started]);
