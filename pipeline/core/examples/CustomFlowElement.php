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

/*
 * @example CustomFlowElement.php
 *
 * This example demonstrates the creation of a custom flow element. In this case
 * the FlowElement serves JavaScript which asks the user for their date of
 * birth and saves it as a cookie. The cookie is then evidence on a FlowData
 * object, used to calculate the person's starsign. The FlowElement also
 * serves JavaScript which gets a user's geolocation and saves the latitude
 * as a cookie, used to calculate if a person is in the northern or southern
 * hemispheres. A form on the page takes another date of birth.
 *
 */

// The package's autoloader, which composer install writes.
require_once __DIR__ . '/../vendor/autoload.php';

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\Utils;

// Function to get star sign from month and day
function getStarSign($month, $day)
{
    if (($month == 1 && $day <= 20) || ($month == 12 && $day >= 22)) {
        return 'capricorn';
    }
    if (($month == 1 && $day >= 21) || ($month == 2 && $day <= 18)) {
        return 'aquarius';
    }
    if (($month == 2 && $day >= 19) || ($month == 3 && $day <= 20)) {
        return 'pisces';
    }
    if (($month == 3 && $day >= 21) || ($month == 4 && $day <= 20)) {
        return 'aries';
    }
    if (($month == 4 && $day >= 21) || ($month == 5 && $day <= 20)) {
        return 'taurus';
    }
    if (($month == 5 && $day >= 21) || ($month == 6 && $day <= 20)) {
        return 'gemini';
    }
    if (($month == 6 && $day >= 21) || ($month == 7 && $day <= 22)) {
        return 'cancer';
    }
    if (($month == 7 && $day >= 23) || ($month == 8 && $day <= 23)) {
        return 'leo';
    }
    if (($month == 8 && $day >= 24) || ($month == 9 && $day <= 23)) {
        return 'virgo';
    }
    if (($month == 9 && $day >= 24) || ($month == 10 && $day <= 23)) {
        return 'libra';
    }
    if (($month == 10 && $day >= 24) || ($month == 11 && $day <= 22)) {
        return 'scorpio';
    }
    if (($month == 11 && $day >= 23) || ($month == 12 && $day <= 21)) {
        return 'sagittarius';
    }
}

//! [class]
//! [declaration]
class AstrologyFlowElement extends FlowElement
//! [declaration]
{
    // datakey used to categorise data coming back from this
    // FlowElement in a Pipeline
    public string $dataKey = 'astrology';

    public array $properties = [
        'starSign' => [
            'type' => 'string',
            'description' => "the user's starsign"
        ],
        'hemisphere' => [
            'type' => 'string',
            'description' => "the user's hemisphere"
        ],
        'getDateOfBirth' => [
            'type' => 'javascript',
            'description' => "JavaScript used to get a user's date of birth"
        ],
        'getLatitude' => [
            'type' => 'javascript',
            'description' => "JavaScript used to get a user's latitude"
        ]
    ];

    // The processInternal function is the core working of a FlowElement.
    // It takes FlowData, reads evidence and returns data.
    public function processInternal($flowData): void
    {
        $result = [];

        // Get the date of birth from the form on the page, or else from the
        // cookie the JavaScript below saves. There is no star sign when
        // neither is a date written as YYYY-MM-DD. The two have names of
        // their own, as the script sends what it saved as query values.
        foreach (['query.dateOfBirth', 'cookie.birthDate'] as $key) {
            $dateOfBirth = $flowData->evidence->get($key);

            if (is_string($dateOfBirth) &&
                preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $dateOfBirth, $parts) === 1 &&
                checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $result['starSign'] = getStarSign((int) $parts[2], (int) $parts[3]);

                break;
            }
        }

        // Each piece of JavaScript below holds the comment "51D replace this
        // comment with callback function." The client side script puts a call
        // in its place, and asks the server for new results once every piece
        // has made its call. So each makes the call once it is done, whether
        // or not it has a value.

        // With no date of birth, serve some JavaScript to the user that asks
        // for it and saves a cookie with it in
        if (!isset($result['starSign'])) {
            $result['getDateOfBirth'] = 'var dateOfBirth = window.prompt("Enter your date of birth as YYYY-MM-DD.");
            if (dateOfBirth) {
                document.cookie = "birthDate=" + encodeURIComponent(dateOfBirth);
            }
            // 51D replace this comment with callback function.
            ';
        }

        // Serve some JavaScript to the user that will be used to save
        // a cookie with the user's latitude in it
        $result['getLatitude'] = 'if (navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(function(position) {
                document.cookie = "latitude=" + position.coords.latitude;
                // 51D replace this comment with callback function.
            }, function() {
                // 51D replace this comment with callback function.
            });
        } else {
            // 51D replace this comment with callback function.
        }';

        // Get the latitude from the above cookie. There is no hemisphere when
        // it isn't a number.
        $latitude = $flowData->evidence->get('cookie.latitude');

        // Calculate the hemisphere
        if (is_numeric($latitude)) {
            $result['hemisphere'] = $latitude > 0 ? 'Northern' : 'Southern';
        }

        $data = new ElementDataDictionary($this, $result);

        $flowData->setElementData($data);
    }

    public function getEvidenceKeyFilter(): BasicListEvidenceKeyFilter
    {
        // A filter (in this case a basic list) stating which evidence
        // the FlowElement is interested in
        return new BasicListEvidenceKeyFilter([
            'cookie.latitude',
            'cookie.birthDate',
            'query.dateOfBirth'
        ]);
    }
}
//! [class]

// Add some callback settings for the page to make a request with extra evidence from the client side
// in this case the same url with an extra query string.
$javascriptBuilderSettings = [
    'host' => 'localhost:5151',
    'protocol' => 'http',
    'endpoint' => '/?json'
];

//! [usage]
// Make the Pipeline and add the element we want to it
$Pipeline = (new PipelineBuilder(['javascriptBuilderSettings' => $javascriptBuilderSettings]))
    ->add(new AstrologyFlowElement())
    ->build();

// A Flow Data is for this one request. PHP runs each request on one
// thread, so nothing else uses it at the same time. A Flow Data
// must not be used by two threads at once, so never keep one for
// another request or hand it to another thread.
$flowData = $Pipeline->createFlowData();

// Add any information from the request (headers, cookies and additional
// client side provided information)
$flowData->evidence->setFromWebRequest();

// The client side JavaScript calls back to this page. Utils processes the
// FlowData itself and sets the cache headers, so a revalidation with a
// matching ETag is answered without any processing.

if (isset($_GET['json'])) {
    Utils::jsonResponse($flowData)->send();

    return;
}

// Process the FlowData
$flowData->process();

// Generate the HTML for the form that gets a user's starsign
$output = '';

$output .= '<h1>Starsign</h1>';
$output .= "<form><label for='dateOfBirth'>Date of birth</label><input type='date' name='dateOfBirth' id='dateOfBirth'><input type='submit'></form>";

// Add the results if they're available
$output .= "<div id='starsigntext'>";

if ($flowData->astrology->starSign) {
    $output .= '<p>Your starsign is ' . $flowData->astrology->starSign . '</p>';
}

$output .= "</div><div id='hemispheretext'>";

if ($flowData->astrology->hemisphere) {
    $output .= '<p>Look at the ' . $flowData->astrology->hemisphere . ' hemisphere stars tonight!</p>';
}

$output .= '</div>';
$output .= '<script>';

// The function given to fod.complete fires when the JSON data object is
// updated with information from the server.
// The sequence is:
// 1. Response contains JavaScript properties 'getDateOfBirth' and 'getLatitude' that get executed on the client
// 2. Once both are done, this triggers another call to the webserver that passes the values as evidence
// 3. The web server responds with new JSON data that contains the star sign and the hemisphere.
// 4. The JavaScript integrates the new JSON data and fires the function below.

$output .= $flowData->javascriptbuilder->javascript;

$output .= 'function showResult(id, text) {
            var para = document.createElement("p");
            para.appendChild(document.createTextNode(text));

            var element = document.getElementById(id);
            var child = element.lastElementChild;
            while (child) {
                element.removeChild(child);
                child = element.lastElementChild;
            }
            element.appendChild(para);
        }

        fod.complete(function (data) {
            if (data.astrology.starsign) {
                showResult("starsigntext", "Your starsign is " + data.astrology.starsign);
            }
            if (data.astrology.hemisphere) {
                showResult("hemispheretext", "Look at the " +
                    data.astrology.hemisphere + " hemisphere stars tonight!");
            }
        });';

$output .= '</script>';

// Find out more, the links for the person running this example to follow
// up.
$output .= '<div id="find-out-more"><h3>Find out more</h3><ul>';
$output .= '<li>This example: <a href="https://github.com/51Degrees/51degrees-php/tree/main/pipeline/core">https://github.com/51Degrees/51degrees-php/tree/main/pipeline/core</a></li>';
$output .= '<li>The Pipeline API specification: <a href="https://github.com/51Degrees/specifications/tree/main/pipeline-specification">https://github.com/51Degrees/specifications/tree/main/pipeline-specification</a></li>';
$output .= '<li><a href="' . htmlspecialchars(
    'https://51degrees.com/documentation/_pipeline_api__concepts__pipeline_basics.html?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-customflowelement.php&utm_term=find-out-more-pipeline-api'
) . '">The Pipeline API</a></li>';
$output .= '<li><a href="' . htmlspecialchars(
    'https://51degrees.com/contact-us?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-customflowelement.php&utm_term=find-out-more-contact'
) . '">Contact us</a></li>';
$output .= '</ul></div>';

// Return the full output to the page
echo $output;
//! [usage]
