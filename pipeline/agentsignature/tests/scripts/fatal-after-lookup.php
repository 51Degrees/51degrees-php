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

// Starts the slow stand-in lookup, waits for it to start, then ends as a
// request can while a lookup runs. With "fatal" as its first argument it
// runs past the time limit, with "memory" it runs out of memory, and with
// anything else it throws an exception no code catches.

declare(strict_types=1);

// The package's own vendor folder, or the root one of this repository, as
// tests/bootstrap.php finds it.
$folder = dirname(__DIR__, 2);
while (!is_file($folder . '/vendor/autoload.php') && dirname($folder) !== $folder) {
    $folder = dirname($folder);
}
require $folder . '/vendor/autoload.php';

use fiftyone\pipeline\agentsignature\Http\ChildLookup;

$lookup = new ChildLookup([PHP_BINARY, __DIR__ . '/slow-lookup.php', '--', 'directory.example']);
$lookup->poll(0);
$pidFile = (string) getenv('_51DEGREES_TEST_LOOKUP_PID');
$end = microtime(true) + 3;
while (microtime(true) < $end && !(is_file($pidFile) && (string) file_get_contents($pidFile) !== '')) {
    usleep(20000);
    clearstatcache();
}

if (($argv[1] ?? '') === 'fatal') {
    set_time_limit(1);
    while (true) {
    }
}
if (($argv[1] ?? '') === 'memory') {
    ini_set('memory_limit', '16M');
    $memory = str_repeat('x', 64 * 1024 * 1024);
}

throw new RuntimeException('The request ended here.');
