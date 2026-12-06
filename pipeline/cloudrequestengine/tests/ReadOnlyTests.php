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

namespace fiftyone\pipeline\cloudrequestengine\tests;

use fiftyone\pipeline\cloudrequestengine\CloudEngine;
use fiftyone\pipeline\cloudrequestengine\CloudPassThroughEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\DerivedCloudEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\PipelineBuilder;

/**
 * A write to the ElementData of the CloudRequestEngine, of a CloudEngine,
 * which extends CloudEngineBase, of the DerivedCloudEngine and of the
 * CloudPassThroughEngine once each has finished is kept, with a warning.
 */
class ReadOnlyTests extends CloudRequestEngineTestsBase
{
    public function testTheCloudEnginesElementDataKeepsAWriteOnceProcessed(): void
    {
        $cloud = new CloudRequestEngine([
            'resourceKey' => self::resourceKey,
            'httpClient' => $this->mockHttp(),
        ]);
        $device = new CloudEngine();
        $device->dataKey = 'device';
        $flowData = (new PipelineBuilder(['addJavaScriptBuilder' => false]))
            ->add($cloud)->add($device)->build()->createFlowData();
        $flowData->evidence->set('header.user-agent', self::userAgent);
        $flowData->process();

        foreach (['cloud', 'device'] as $key) {
            $flowData->get($key)->probe = 1;
            $this->assertSame(1, $flowData->get($key)->probe, $key);
        }
    }

    /**
     * The DerivedCloudEngine's ElementData keeps a write too, on a request
     * without a sealed Human Confidence result and on one with.
     */
    public function testTheDerivedCloudEnginesElementDataKeepsAWriteOnceProcessed(): void
    {
        foreach (['' => 'without', 'sealed' => 'with'] as $sealed => $case) {
            $cloud = new CloudRequestEngine([
                'resourceKey' => self::resourceKey,
                'httpClient' => $this->mockHttp(),
            ]);
            $flowData = (new PipelineBuilder(['addJavaScriptBuilder' => false]))
                ->add($cloud)->add(new DerivedCloudEngine())->build()->createFlowData();
            $flowData->evidence->set('header.user-agent', self::userAgent);
            $flowData->evidence->set('query.humanconfidence', $sealed);
            $flowData->process();

            $flowData->get('derived')->probe = 1;
            $this->assertSame(1, $flowData->get('derived')->probe, $case);
        }
    }

    /**
     * The CloudPassThroughEngine's ElementData keeps a write once it has
     * finished too. A made-up Property name is used, so nothing is keyed on
     * a fixed one.
     */
    public function testTheCloudPassThroughEnginesElementDataKeepsAWriteOnceProcessed(): void
    {
        $cloud = new CloudRequestEngine([
            'resourceKey' => self::resourceKey,
            'httpClient' => $this->passThroughHttp(),
        ]);
        $flowData = (new PipelineBuilder(['addJavaScriptBuilder' => false]))
            ->add($cloud)->add(new CloudPassThroughEngine('browserderived'))
            ->build()->createFlowData();
        $flowData->evidence->set('header.user-agent', self::userAgent);
        $flowData->process();

        $flowData->get('browserderived')->probe = 1;
        $this->assertSame(1, $flowData->get('browserderived')->probe);
    }

    /**
     * A cloud client whose response carries a browserderived member with one
     * made-up JavaScript Property, so the pass through engine has an
     * ElementData to write to.
     */
    private function passThroughHttp(): HttpClient
    {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url): string {
                $lower = strtolower($url);
                if (strpos($lower, 'accessibleproperties') !== false) {
                    return '{"Products": {"browserderived": {"Properties": [' .
                        '{"Name": "SomeCheckJavaScript", "Type": "JavaScript"}]}}}';
                }
                if (strpos($lower, 'evidencekeys') !== false) {
                    return '["header.user-agent"]';
                }

                return '{"browserderived":{"somecheckjavascript":"window.__ran = 1;"}}';
            }
        );

        return $client;
    }
}
