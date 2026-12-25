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


// Stands in for the lookup process with one that takes 30 s. It writes its
// process id to the file the _51DEGREES_TEST_LOOKUP_PID variable names, so
// the test can see whether it is still running.

declare(strict_types=1);

$pidFile = getenv('_51DEGREES_TEST_LOOKUP_PID');
if (is_string($pidFile) && $pidFile !== '') {
    file_put_contents($pidFile, (string) getmypid());
}
sleep(30);
echo json_encode(['8.8.8.8']);
