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
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\AspectDataDictionary;
use PHPUnit\Framework\TestCase;

/**
 * HumanConfidence is only ever High, Medium or Low, whatever text the cloud
 * service returns. A cloud engine for the derived product gives any other
 * text, Unknown and a sealed result included, as no value, with the
 * missing property reason, so reading the value throws as it does for any
 * missing property.
 */
class HumanConfidenceValueTests extends TestCase
{
    // The Property metadata the cloud service gives, keyed by lower case
    // name as the Cloud Request Engine keeps it.
    private const PROPERTIES = [
        'derived' => [
            'humanconfidence' => ['name' => 'HumanConfidence', 'type' => 'String'],
            'humanconfidencesource' => [
                'name' => 'HumanConfidenceSource',
                'type' => 'String'
            ],
        ],
        'device' => [
            'humanconfidence' => ['name' => 'HumanConfidence', 'type' => 'String'],
        ],
    ];

    public function testTheLevelsAreValues(): void
    {
        foreach (['High', 'Medium', 'Low'] as $level) {
            $value = $this->value('derived', $level);
            $this->assertTrue($value->hasValue, $level);
            $this->assertSame($level, $value->value);
        }
    }

    public function testALevelInAnotherLetterCaseIsGivenInItsPublishedSpelling(): void
    {
        foreach (['high' => 'High', 'MEDIUM' => 'Medium', 'lOw' => 'Low'] as $text => $level) {
            $value = $this->value('derived', $text);
            $this->assertTrue($value->hasValue, $text);
            $this->assertSame($level, $value->value);
        }
    }

    public function testAnyOtherTextIsNoValue(): void
    {
        foreach ([
            'Unknown',
            'uNKNOWN',
            'AKZrUdpSyCDDBb1gSk3W2frqVWk7faTkj2jZx',
            '',
            '3',
        ] as $text) {
            $value = $this->value('derived', $text);
            $this->assertFalse($value->hasValue, "'{$text}' is not a value");
            $this->assertStringContainsString(
                "'humanconfidence'",
                (string) $value->noValueMessage,
                "'{$text}' gives the missing property reason"
            );
            try {
                $value->value;
                $this->fail("Reading '{$text}' as a value did not throw");
            } catch (\Exception $e) {
                $this->assertSame($value->noValueMessage, $e->getMessage());
            }
        }
    }

    public function testANumberIsNoValue(): void
    {
        $value = $this->value('derived', 3);
        $this->assertFalse($value->hasValue);
    }

    public function testTheSourceAndOtherProductsAreReadAsTheyAre(): void
    {
        $source = $this->value('derived', 'Unknown', 'humanconfidencesource');
        $this->assertTrue($source->hasValue);
        $this->assertSame('Unknown', $source->value);

        $other = $this->value('device', 'Unknown');
        $this->assertTrue($other->hasValue);
        $this->assertSame('Unknown', $other->value);
    }

    /**
     * Processes a FlowData whose Cloud Request Engine answered with the
     * value given for the property of the product, and returns the
     * property's value.
     *
     * @param mixed $responseValue
     */
    private function value(
        string $product,
        $responseValue,
        string $property = 'humanconfidence'
    ): AspectPropertyValue {
        $engine = new CloudEngine();
        $engine->dataKey = $product;
        $cloud = $this->createMock(CloudRequestEngine::class);
        $cloud->dataKey = 'cloud';
        $cloud->flowElementProperties = self::PROPERTIES;

        $pipeline = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))
            ->add($cloud)
            ->add($engine)
            ->build();
        $flowData = $pipeline->createFlowData();
        try {
            $flowData->setElementData(new AspectDataDictionary($cloud, [
                'cloud' => (string) json_encode(
                    [$product => [$property => $responseValue]]
                )
            ]));
            $engine->process($flowData);

            return $flowData->get($product)->asDictionary()[$property];
        } finally {
            $flowData->close();
        }
    }
}
