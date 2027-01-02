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

declare(strict_types=1);

namespace fiftyone\pipeline\ipintelligence\tests;

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\ipintelligence\examples\classes\ExampleUtils;
use fiftyone\pipeline\ipintelligence\examples\classes\GettingStartedConsoleCloud;
use fiftyone\pipeline\ipintelligence\tests\classes\MockHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * The getting started examples, cloud and on-premise, print each property
 * through ExampleUtils::outputProperty, which shows each weighted value
 * with its raw weighting in brackets after it, and the weighting of a
 * property with a single answer through ExampleUtils::outputWeightings.
 */
class ExampleWeightingTests extends TestCase
{
    public function testAWeightedValueIsPrintedWithItsWeighting(): void
    {
        $data = new class {
            public function get(string $name): AspectPropertyValue
            {
                return new AspectPropertyValue(null, [
                    ['value' => 'GB', 'rawweighting' => 52428],
                    ['value' => 'FR', 'rawweighting' => 13107],
                ]);
            }
        };
        $output = fopen('php://memory', 'w+');

        ExampleUtils::outputProperty($data, 'RegisteredCountry', $output);

        rewind($output);
        $this->assertSame(
            "\tRegisteredCountry: GB (52428), FR (13107)\n",
            stream_get_contents($output)
        );
    }

    /**
     * The cloud getting started example prints the weighting of a property
     * with a single answer, and leaves out one the key doesn't return.
     */
    public function testASingleAnswerIsPrintedWithItsWeighting(): void
    {
        $output = fopen('php://memory', 'w+');

        (new GettingStartedConsoleCloud())->run(
            ['resourceKey' => 'mock_resource_key', 'httpClient' => new MockHttpClient()],
            $output
        );

        rewind($output);
        $text = (string) stream_get_contents($output);
        $this->assertStringContainsString("Weightings:\n\tRegisteredCountry: GB (65535)\n\n", $text);
    }

    /**
     * An engine's own weighting is printed, whatever the kind of value, and
     * a property with no value gives its reason.
     */
    public function testTheWeightingIsReadFromTheData(): void
    {
        $data = new class {
            public function getWeighted(string $name): AspectPropertyValue
            {
                return $name === 'IsEu'
                    ? new AspectPropertyValue(null, [['value' => false, 'rawweighting' => 65000]])
                    : new AspectPropertyValue('There is no value.');
            }
        };
        $output = fopen('php://memory', 'w+');

        ExampleUtils::outputWeightings($data, ['IsEu', 'Mcc'], $output);

        rewind($output);
        $this->assertSame(
            "Weightings:\n\tIsEu: false (65000)\n\tMcc: (There is no value.)\n",
            stream_get_contents($output)
        );
    }
}
