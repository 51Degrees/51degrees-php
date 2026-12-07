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

use fiftyone\pipeline\devicedetection\DeviceDetectionOnPremise;
use fiftyone\pipeline\devicedetection\tests\classes\EvidenceRecords;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\JavascriptBuilderElement;
use fiftyone\pipeline\core\JsonBundlerElement;

function process($pipeline, $server, $cookies = null, $query = null) {
    // We create the flowData object that is used to add evidence to and read
    // data from. It is closed in the finally block, which releases the
    // results of the detection straight away.
    $flowData = $pipeline->createFlowData();
    try {
        // We set headers, cookies and more information from the web request
        $flowData->evidence->setFromWebRequest($server, $cookies, $query);

        // Now we process the flowData
        $result = $flowData->process();

        $device = $flowData->device;

        return "IsMobile: " . (isset($device->ismobile) && $device->ismobile->hasValue ? $device->ismobile->value : "Unknown (" . (isset($device->ismobile) ? $device->ismobile->noValueMessage : "property unavailable" ) .")") . "\n";
    } finally {
        $flowData->close();
    }
}

$device = new DeviceDetectionOnPremise();
$builder = new PipelineBuilder(array("addJavaScriptBuilder" => false));
$pipeline = $builder->add($device)->build();

// The parts of the web request every detection shares. Each evidence record
// adds its own headers.
$server = array(
    "HTTP_ACCEPT" => "*/*",
    "HTTP_HOST" => "127.0.0.1:3000",
    "REMOTE_ADDR" => "127.0.0.1",
    "REQUEST_METHOD" => "GET",
    "REQUEST_URI" => "/process",
    "SERVER_ADDR" => "127.0.0.1",
    "SERVER_NAME" => "127.0.0.1",
    "SERVER_PORT" => "3000",
    "SERVER_PROTOCOL" => "HTTP/1.1",
);


if ($argc < 2) {
    fwrite(STDERR, "Usage: $argv[0] [-o|--output] \"/path/to/20000 Evidence Records.yml\"\n");
    exit(1);
}

$evidenceFile = null;
$output = false;

for ($i = 1; $i < $argc; ++$i) {
    if ($argv[$i] == "-o" || $argv[$i] == "--output") {
        $output = true;
    } else {
        $evidenceFile = $argv[$i];
    }
}

// Each record of the YAML evidence file as the web request headers it
// carries, such as header.user-agent as HTTP_USER_AGENT.
$requests = array();
foreach (EvidenceRecords::read((string) $evidenceFile) as $record) {
    $request = $server;
    foreach ($record as $key => $value) {
        if (strpos($key, "header.") === 0) {
            $name = strtoupper(str_replace("-", "_", substr($key, strlen("header."))));
            $request["HTTP_" . $name] = $value;
        }
    }
    $requests[] = $request;
}
if (count($requests) === 0) {
    fwrite(STDERR, "No evidence records in '$evidenceFile'\n");
    exit(1);
}

// The tier and path of the data file the engine loaded, read from the engine
// and not from a script variable or php.ini, so the run shows which file it
// measured. Published benchmarks use only the TAC or Enterprise data file, so
// any other tier stops the run before anything is timed.
$dataFileTier = $device->engine->getProduct();
$dataFilePath = $device->engine->getDataFilePath();
$published = $device->engine->getPublishedTime();
$dataFileDate = sprintf("%02d/%02d/%04d", $published->getDay(), $published->getMonth(), $published->getYear());
fwrite(STDERR, "Using a '$dataFileTier' data file created '$dataFileDate' from location '$dataFilePath'\n");
if (!in_array($dataFileTier, array("TAC", "Enterprise"), true)) {
    fwrite(STDERR, "The data file is tier '$dataFileTier'. Benchmarks need the TAC or Enterprise data file.\n");
    $pipeline->close();
    exit(1);
}

// The pipeline is closed in the finally block once the detections have been
// timed.
try {
    $startTime = hrtime(true);
    foreach ($requests as $request) {
        process($pipeline, $request);
    }
    $timeNS = hrtime(true) - $startTime;
    $timeMS = $timeNS / 1e6;
    $timeS = $timeMS / 1e3;

    if ($output) {
        echo json_encode(array(
            "DataFileTier" => $dataFileTier,
            "DataFilePath" => $dataFilePath,
            "Detections" => count($requests),
            "DetectionsPerSecond" => count($requests) / $timeS,
            "RuntimeSeconds" => $timeS,
            "AvgMillisecsPerDetection" => $timeMS / count($requests),
        ), JSON_PRETTY_PRINT), "\n";
    }
} finally {
    $pipeline->close();
}
