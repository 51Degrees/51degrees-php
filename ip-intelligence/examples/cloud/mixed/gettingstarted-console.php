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

require_once __DIR__ . '/../../../vendor/autoload.php';

use fiftyone\pipeline\ipintelligence\examples\classes\ExampleUtils;
use fiftyone\pipeline\ipintelligence\examples\classes\MixedConsoleCloud;

$resourceKey = ExampleUtils::getResourceKey(array_slice($argv, 1));

if (!$resourceKey) {
    echo "A resource key is required, and it must be authorised for both device detection and IP intelligence. Supply it as the first argument or via the _51DEGREES_RESOURCE_KEY environment variable. Obtain one from https://51degrees.com/configure/?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-cloud-mixed-gettingstarted-console.php&utm_term=resource-key-required\n";
    ExampleUtils::printFindOutMore(__FILE__);
    return;
}

// A key is never printed, so an error that ends the example, which can hold
// the address of a request to the cloud service, says what went wrong
// without it.
ExampleUtils::hideKeyInErrors($resourceKey, __FILE__);

(new MixedConsoleCloud())->run(['resourceKey' => $resourceKey], STDOUT);

ExampleUtils::printFindOutMore(__FILE__);
