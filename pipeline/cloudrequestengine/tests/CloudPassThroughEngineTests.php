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

use fiftyone\pipeline\cloudrequestengine\CloudPassThroughEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\PipelineBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The pass through engine reads one member of the cloud response by name,
 * such as browserderived, and makes every Property of it part of the Flow
 * Data, with the type the accessible Properties give. No Property is named,
 * so any number of them, under made-up names, are read the same way.
 */
class CloudPassThroughEngineTests extends TestCase
{
    // Made-up JavaScript Property names, so nothing is keyed on a fixed one.
    private const FIRST = 'SomeCheckJavaScript';
    private const SECOND = 'AnotherCheckJavaScript';

    private const FIRST_SCRIPT = 'window.__first = 1;';
    private const SECOND_SCRIPT = 'window.__second = 2;';

    /** @var int */
    private int $dataRequests = 0;

    /**
     * Both made-up JavaScript Properties of browserderived reach the Flow
     * Data under their own names, each holding its script, however many
     * there are.
     */
    public function testEveryJavaScriptPropertyReachesTheFlowData(): void
    {
        $flowData = $this->process();
        $browserDerived = $flowData->get('browserderived');

        $this->assertSame(
            self::FIRST_SCRIPT,
            $browserDerived->get(strtolower(self::FIRST))->value
        );
        $this->assertSame(
            self::SECOND_SCRIPT,
            $browserDerived->get(strtolower(self::SECOND))->value
        );
    }

    /**
     * The engine reads the response the Cloud Request Engine already
     * fetched, so it makes no request of its own.
     */
    public function testTheEngineMakesNoRequestOfItsOwn(): void
    {
        $this->process();
        $this->assertSame(1, $this->dataRequests);
    }

    private function process()
    {
        $this->dataRequests = 0;
        $engine = new CloudRequestEngine([
            'httpClient' => $this->client(),
            'resourceKey' => 'resource_key',
        ]);

        $pipeline = (new PipelineBuilder([
            'useSetHeaderProperties' => false,
        ]))
            ->add($engine)
            ->add(new CloudPassThroughEngine('browserderived'))
            ->build();

        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();

        return $flowData;
    }

    private function client(): HttpClient
    {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url, ?string $content): string {
                $lower = strtolower($url);
                if (strpos($lower, 'accessibleproperties') !== false) {
                    return sprintf(
                        '{"Products": {"browserderived": {"Properties": [' .
                        '{"Name": "%s", "Type": "JavaScript"},' .
                        '{"Name": "%s", "Type": "JavaScript"}]}}}',
                        self::FIRST,
                        self::SECOND
                    );
                }
                if (strpos($lower, 'evidencekeys') !== false) {
                    return '["header.user-agent"]';
                }
                $this->dataRequests++;

                return sprintf(
                    '{"browserderived":{"%s":"%s","%s":"%s"}}',
                    strtolower(self::FIRST),
                    self::FIRST_SCRIPT,
                    strtolower(self::SECOND),
                    self::SECOND_SCRIPT
                );
            }
        );

        return $client;
    }
}
