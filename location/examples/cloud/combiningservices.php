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

/**
 * @example cloud/combiningservices.php
 *
 * Example of using the 51Degrees geo-location Cloud alongside 51Degrees device
 * detection to determine the country and device for a given longitude, latitude and
 *  User-Agent.
 *
 * To run this example you will need to include the Device Detection Cloud engine from the device detection package.
 *
 * This example is available in full on [GitHub](https://github.com/51Degrees/51degrees-php/blob/main/location/examples/cloud/combiningservices.php).
 *
 * To run this example, you will need to create a **resource key**.
 * The resource key is used as short-hand to store the particular set of
 * properties you are interested in as well as any associated license keys
 * that entitle you to increased request limits and/or paid-for properties.
 * You can create a resource key using the 51Degrees [configuration page](https://51degrees.com/configure/vHk79wZn?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-cloud-combiningservices.php&utm_term=header).
 * 
 * This example uses the 'Country' and 'IsMobile' properties, which are
 * pre-populated when creating a key using the link above. It also asks
 * for 'Road', which needs a paid resource key, and says what to do about
 * it when the key does not return it.
 *
 * Expected output
 * ```
 * Which country is the location [51.458048,-0.9822207999999999] in?
 * UK
 *
 * Is user agent 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:78.0) Gecko/20100101 Firefox/78.0' a mobile device?
 * No
 * ```
*/

// First we include the GeolocationPipelineBuilder

require(__DIR__ . "/../../vendor/autoload.php");

use fiftyone\pipeline\geolocation\examples\cloud\classes\Constants;
use fiftyone\pipeline\geolocation\examples\cloud\classes\EnvironmentVariable;
use fiftyone\pipeline\geolocation\GeoLocationPipelineBuilder;
use fiftyone\pipeline\devicedetection\DeviceDetectionCloud;


// Check if there is a resource key in the environment variable and use
// it if there is one. (This is used for automated testing)
$resourceKey = EnvironmentVariable::read(
    Constants::RESOURCE_KEY_VARIABLE,
    Constants::RESOURCE_KEY_ENV_VAR
);
if ($resourceKey === '') {
    $resourceKey = "!!YOUR_RESOURCE_KEY!!";
}

if (substr($resourceKey, 0, 2) === "!!") {
    $message = 'No resource key specified in the environment variable ';
    $message .= '"' . Constants::RESOURCE_KEY_VARIABLE . '"' . Constants::lineBreak();
    $message .= 'Create a resource key with the properties required by this example ';
    $message .= 'at https://51degrees.com/configure/vHk79wZn?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-cloud-combiningservices.php&utm_term=resource-key-required' . Constants::lineBreak();
    $message .= 'Once complete, populate the environment variable ';
    $message .= 'mentioned at the start of this message with the key.' . Constants::lineBreak();
    echo $message;
    Constants::printFindOutMore(__FILE__);

    return;
}

// A key is never printed, so an error that ends the example, which can hold
// the address of a request to the cloud service, says what went wrong
// without it.
Constants::hideKeyInErrors($resourceKey, __FILE__);

// Create settings for the pipeline builder
// This includes:
// * The location provider: "digitalelement" or "fiftyonedegrees"
// * The resource key
$settings = array(
    "resourceKey" => $resourceKey,
    "locationProvider" => "fiftyonedegrees"
);

// We then create a pipeline with the builder. 
$builder = new GeoLocationPipelineBuilder($settings);

// Now we add the device detection cloud engine as well

// First check if it exists
if (!class_exists("fiftyone\pipeline\devicedetection\DeviceDetectionCloud")) {
    echo "You will need to include the 51degrees/fiftyone.devicedetection package for this example to run.";
    Constants::printFindOutMore(__FILE__);
    return;
};

$builder->add(new DeviceDetectionCloud());

$pipeline = $builder->build();

$flowData = $pipeline->createFlowData();

// Example longitude and latitude data to look up
$latitude = "51.458048";
$longitude = "-0.9822207999999999";

$flowData->evidence->set('query.51D_Pos_latitude', $latitude);
$flowData->evidence->set('query.51D_Pos_longitude', $longitude);

// Example user agent to test for ismobile property

$userAgent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:78.0) Gecko/20100101 Firefox/78.0";

$flowData->evidence->set('header.user-agent', $userAgent);

$flowData->process();

// Show all the properties in the device element

$country = $flowData->location->country;

if ($country->hasValue) {
    echo "Which country is the location [" . $latitude . "," . $longitude . "] in?";
    echo Constants::lineBreak();
    echo $country->value;
    echo Constants::lineBreak();
} else {
    // Echo out why the value isn't meaningful
    echo $country->noValueMessage;
    echo Constants::lineBreak();
};

// Road needs a paid resource key. Its value is read only when the key in
// use returns it.
echo 'Road: ' . Constants::getPaidValue($pipeline, $flowData->location, Constants::PAID_PROPERTY);
echo Constants::lineBreak();

echo "Is user agent '" . $userAgent . "' a mobile device?";
echo Constants::lineBreak();

if ($flowData->device->ismobile->hasValue) {
    if ($flowData->device->ismobile->value) {
        print("Yes");
    } else {
        print("No");
    }
} else {
    // If it doesn't have a meaningful result, we echo out the reason why
    // it wasn't meaningful
    print($flowData->device->ismobile->noValueMessage);
}
echo Constants::lineBreak();

// A free resource key, or a paid one set up without it, does not return
// Road, so the example says once what to do about it.
$missing = Constants::getMissingProperties($pipeline, [Constants::PAID_PROPERTY]);
if ($missing !== []) {
    Constants::printPaidPropertiesMessage($missing, __FILE__);
}

Constants::printFindOutMore(__FILE__);
