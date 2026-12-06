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

namespace fiftyone\pipeline\devicedetection\tests;

use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\devicedetection\DeviceDetectionPipelineBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The device detection cloud pipeline builder adds the pass through engine
 * for browserderived after the Cloud Request Engine, so the browser tests,
 * which are JavaScript Properties of browserderived, reach the Flow Data
 * without a user adding an engine by hand. The engine reads the response the
 * Cloud Request Engine already fetched, so the pipeline makes no request of
 * its own for it. The builder names no Property.
 */
class DeviceDetectionBrowserDerivedTests extends TestCase
{
    // A made-up browser-test name, so nothing is keyed on a fixed Property.
    private const BROWSER_TEST = 'SomeCheckJavaScript';
    private const SCRIPT = 'window.__browserTestRan = true;';

    /** @var int */
    private int $dataRequests = 0;

    /**
     * A browserderived JavaScript Property reaches the Flow Data through the
     * pipeline the builder makes, with no engine added by hand.
     */
    public function testTheBrowserDerivedPropertyReachesTheFlowData(): void
    {
        $flowData = $this->process();
        $this->assertSame(
            self::SCRIPT,
            $flowData->get('browserderived')->get(strtolower(self::BROWSER_TEST))->value
        );
    }

    /**
     * The pass through engine reads the response the Cloud Request Engine
     * already fetched, so only one data request is made for the page.
     */
    public function testThePipelineMakesOneDataRequest(): void
    {
        $this->process();
        $this->assertSame(1, $this->dataRequests);
    }

    private function process()
    {
        $this->dataRequests = 0;
        $pipeline = (new DeviceDetectionPipelineBuilder([
            'resourceKey' => 'resource_key',
            'httpClient' => $this->client(),
            'addJavaScriptBuilder' => false,
        ]))->build();

        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();

        return $flowData;
    }

    private function client(): HttpClient
    {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url, ?string $content, ?string $origin): string {
                $lower = strtolower($url);
                if (strpos($lower, 'accessibleproperties') !== false) {
                    return sprintf(
                        '{"Products": {"device": {"Properties": [' .
                        '{"Name": "IsMobile", "Type": "Boolean"}]},' .
                        '"browserderived": {"Properties": [' .
                        '{"Name": "%s", "Type": "JavaScript"}]}}}',
                        self::BROWSER_TEST
                    );
                }
                if (strpos($lower, 'evidencekeys') !== false) {
                    return '["header.user-agent"]';
                }
                $this->dataRequests++;

                return sprintf(
                    '{"device":{"ismobile":true},"browserderived":{"%s":"%s"}}',
                    strtolower(self::BROWSER_TEST),
                    self::SCRIPT
                );
            }
        );

        return $client;
    }
}
