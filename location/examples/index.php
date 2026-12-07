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



require(__DIR__ . "/../vendor/autoload.php");

use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\geolocation\examples\cloud\classes\Constants;
use fiftyone\pipeline\geolocation\examples\cloud\classes\EnvironmentVariable;
use fiftyone\pipeline\geolocation\GeoLocationPipelineBuilder;
$resourceKey = EnvironmentVariable::read(
    Constants::RESOURCE_KEY_VARIABLE,
    Constants::RESOURCE_KEY_ENV_VAR
);
$params = array(
    "resourceKey" => $resourceKey === '' ? "!!YOUR_RESOURCE_KEY!!" : $resourceKey,
    "locationProvider" => "fiftyonedegrees");

// The cloud service is reached with a resource key, which names the
// properties it returns. Without one the page says where to create one and
// stops.
if ($params["resourceKey"] === "!!YOUR_RESOURCE_KEY!!") {
    echo "This page gets the JavaScript that finds the browser's location " .
        "from the 51Degrees cloud service, which needs a resource key to " .
        "know which properties to return. Create a resource key at " .
        "https://51degrees.com/configure?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-index.php&utm_term=resource-key-required and set the " .
        Constants::RESOURCE_KEY_VARIABLE . " environment variable to it.\n";
    Constants::printFindOutMore(__FILE__);

    return;
}

// A key is never printed, so an error that ends the example, which can hold
// the address of a request to the cloud service, says what went wrong
// without it.
Constants::hideKeyInErrors($resourceKey, __FILE__);

$geolocationPipeline = new GeoLocationPipelineBuilder($params);

$geolocationPipeline = $geolocationPipeline->build();

// A Flow Data is for this one request. PHP runs each request on one
// thread, so nothing else uses it at the same time. A Flow Data
// must not be used by two threads at once, so never keep one for
// another request or hand it to another thread.
$flowData = $geolocationPipeline->createFlowData();

$flowData->evidence->setFromWebRequest();

$pipelineResult = $flowData->process();

$javascript = $pipelineResult->get("javascriptbuilder")->get("javascript");

echo "<script>";
echo $javascript;
echo "</script>";

Constants::printFindOutMore(__FILE__);
