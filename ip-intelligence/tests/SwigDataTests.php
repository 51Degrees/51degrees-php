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
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\MissingPropertyMessages;
use fiftyone\pipeline\ipintelligence\IpIntelligenceOnPremise;
use fiftyone\pipeline\ipintelligence\Messages;
use fiftyone\pipeline\ipintelligence\SwigData;
use fiftyone\pipeline\ipintelligence\tests\classes\Constants;
use fiftyone\pipeline\ipintelligence\tests\classes\StubLegacyWeightedValue;
use fiftyone\pipeline\ipintelligence\tests\classes\StubNamedNativeEngine;
use fiftyone\pipeline\ipintelligence\tests\classes\StubSwigEngine;
use fiftyone\pipeline\ipintelligence\tests\classes\StubSwigList;
use fiftyone\pipeline\ipintelligence\tests\classes\StubSwigResult;
use fiftyone\pipeline\ipintelligence\tests\classes\StubSwigValue;
use fiftyone\pipeline\ipintelligence\tests\classes\StubWeightedValue;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for SwigData's conversion of native results into
 * AspectPropertyValues, and the positions it reads them at.
 *
 * The stubs under tests/classes stand in for the SWIG wrapped objects, so
 * these paths run without the native extension or a data file - which the
 * on-premise integration tests both require.
 */
class SwigDataTests extends TestCase
{
    /**
     * The names a stand-in native engine is created with, and their types.
     */
    private const CREATED_TYPES = [
        'RegisteredCountry' => 'WeightedString',
        'RegisteredName' => 'String',
    ];

    /**
     * A later data set, which holds RegisteredName at another place and has
     * RegisteredOwner, which the engine was not created with.
     */
    private const LATER_TYPES = [
        'RegisteredName' => 'String',
        'RegisteredOwner' => 'String',
    ];

    public function testWeightedListUsesNativeShortRawWeight(): void
    {
        $data = $this->buildData(
            ['mcc' => ['name' => 'Mcc', 'type' => 'string']],
            ['Mcc' => new StubSwigValue(true, new StubSwigList([
                new StubWeightedValue('234', 52428),
                new StubWeightedValue('235', 13107),
            ]))]
        );

        $value = $data->getInternal('mcc');

        $this->assertInstanceOf(AspectPropertyValue::class, $value);
        $this->assertTrue($value->hasValue);
        $this->assertSame([
            ['value' => '234', 'rawweighting' => 52428],
            ['value' => '235', 'rawweighting' => 13107],
        ], $value->value);
    }

    /**
     * Cases are inlined rather than supplied by a data provider so the test
     * behaves the same on every PHPUnit major version.
     */
    public function testWeightedListFallsBackToScaledNormalisedWeight(): void
    {
        $expectations = [
            ['normalised' => 0.0, 'rawweighting' => 0],
            ['normalised' => 0.5, 'rawweighting' => 32768],
            ['normalised' => 1.0, 'rawweighting' => 65535],
        ];

        foreach ($expectations as $expectation) {
            $data = $this->buildData(
                ['mcc' => ['name' => 'Mcc', 'type' => 'string']],
                ['Mcc' => new StubSwigValue(true, new StubSwigList([
                    new StubLegacyWeightedValue('234', $expectation['normalised']),
                ]))]
            );

            $value = $data->getInternal('mcc');

            $this->assertSame(
                [['value' => '234', 'rawweighting' => $expectation['rawweighting']]],
                $value->value,
                sprintf('normalised weight %.1f', $expectation['normalised'])
            );
        }
    }

    /**
     * The data model asks for each property as a weighted value too,
     * whatever type the data file stores it as.
     */
    public function testGetWeightedGivesAPropertyOfEachTypeAsAList(): void
    {
        $text = ['getValuesAsWeightedStringList', ['US', 'GB']];
        $whole = ['getValuesAsWeightedIntegerList', [1, 2]];
        $real = ['getValuesAsWeightedDoubleList', [1.5, 2.5]];
        $flag = ['getValuesAsWeightedBoolList', [true, false]];
        $types = [
            'string' => $text, 'javascript' => $text, 'ipaddress' => $text,
            'wkb' => $text, 'wkbr' => $text, 'string[]' => $text, 'other' => $text,
            'weightedstring' => $text, 'weightedwkb' => $text,
            'weightedwkbr' => $text, 'weightedipaddress' => $text,
            'weightedbyte' => $text,
            'int' => $whole, 'weightedint' => $whole,
            'single' => $real, 'double' => $real,
            'weightedsingle' => $real, 'weighteddouble' => $real,
            'bool' => $flag, 'weightedbool' => $flag,
        ];
        foreach ($types as $type => [$accessor, $values]) {
            $result = new StubSwigResult(['Example' => new StubSwigValue(true, new StubSwigList([
                new StubWeightedValue($values[0], 52428),
                new StubWeightedValue($values[1], 13107),
            ]))]);
            $engine = new StubSwigEngine(['example' => ['name' => 'Example', 'type' => $type]]);

            $value = (new SwigData($engine, $result))->getWeighted('EXAMPLE');

            $this->assertSame([
                ['value' => $values[0], 'rawweighting' => 52428],
                ['value' => $values[1], 'rawweighting' => 13107],
            ], $value->value, $type);
            $this->assertSame([$accessor], $result->weightedAccessors, $type);
            $this->assertSame([], $result->scalarRequests, $type);
        }
    }

    public function testGetWeightedRoundsACoordinate(): void
    {
        $data = $this->buildData(
            ['latitude' => ['name' => 'Latitude', 'type' => 'single']],
            ['Latitude' => new StubSwigValue(true, new StubSwigList([
                new StubWeightedValue(18.54274117, 65535),
            ]))]
        );

        $this->assertSame(
            [['value' => 18.543, 'rawweighting' => 65535]],
            $data->getWeighted('Latitude')->value
        );
    }

    public function testGetWeightedSaysWhyThereIsNoValue(): void
    {
        $data = $this->buildData(
            ['registeredname' => ['name' => 'RegisteredName', 'type' => 'string']],
            ['RegisteredName' => new StubSwigValue(false, null, 'No name for this IP.')]
        );

        $value = $data->getWeighted('registeredname');

        $this->assertFalse($value->hasValue);
        $this->assertSame('No name for this IP.', $value->noValueMessage);

        $messages = [];
        foreach (['get', 'getWeighted'] as $read) {
            try {
                $data->$read('other');
            } catch (\Exception $e) {
                $messages[] = $e->getMessage();
            }
        }
        $this->assertCount(2, $messages);
        $this->assertStringContainsString("'other'", $messages[1]);
        $this->assertSame($messages[0], $messages[1]);
    }

    public function testWeightedListWithNoValueCarriesTheNoValueMessage(): void
    {
        $data = $this->buildData(
            ['mcc' => ['name' => 'Mcc', 'type' => 'string']],
            ['Mcc' => new StubSwigValue(false, null, 'No MCC for this IP.')]
        );

        $value = $data->getInternal('mcc');

        $this->assertFalse($value->hasValue);
        $this->assertSame('No MCC for this IP.', $value->noValueMessage);
    }

    /**
     * Every metadata type must route to its matching native accessor.
     */
    public function testGetInternalRoutesEachTypeToItsAccessor(): void
    {
        $properties = [
            'countrycodesgeographical' => ['name' => 'CountryCodesGeographical', 'type' => 'WeightedString'],
            'averagelocation' => ['name' => 'AverageLocation', 'type' => 'WeightedWKB'],
            'accuracyradiusmin' => ['name' => 'AccuracyRadiusMin', 'type' => 'WeightedInt'],
            'latitude' => ['name' => 'Latitude', 'type' => 'WeightedDouble'],
            'isproxy' => ['name' => 'IsProxy', 'type' => 'WeightedBool'],
            'registeredname' => ['name' => 'RegisteredName', 'type' => 'String'],
            'timezoneoffset' => ['name' => 'TimeZoneOffset', 'type' => 'Int'],
            'longitude' => ['name' => 'Longitude', 'type' => 'Double'],
            'iscrawler' => ['name' => 'IsCrawler', 'type' => 'Bool'],
            'areas' => ['name' => 'Areas', 'type' => 'WKB'],
            'countries' => ['name' => 'Countries', 'type' => 'String[]'],
        ];

        $result = new StubSwigResult([
            'CountryCodesGeographical' => new StubSwigValue(true, new StubSwigList([new StubWeightedValue('GB', 65535)])),
            'AverageLocation' => new StubSwigValue(true, new StubSwigList([new StubWeightedValue('POINT(1 2)', 65535)])),
            'AccuracyRadiusMin' => new StubSwigValue(true, new StubSwigList([new StubWeightedValue(25, 65535)])),
            'Latitude' => new StubSwigValue(true, new StubSwigList([new StubWeightedValue(51.5, 65535)])),
            'IsProxy' => new StubSwigValue(true, new StubSwigList([new StubWeightedValue(true, 65535)])),
            'RegisteredName' => new StubSwigValue(true, 'An ISP'),
            'TimeZoneOffset' => new StubSwigValue(true, 60),
            'Longitude' => new StubSwigValue(true, -0.12),
            'IsCrawler' => new StubSwigValue(true, false),
            'Areas' => new StubSwigValue(true, 'POLYGON((0 0,1 0,1 1,0 0))'),
            'Countries' => new StubSwigValue(true, new StubSwigList(['GB', 'FR'])),
        ]);

        $data = new SwigData(new StubSwigEngine($properties), $result);

        $this->assertSame([['value' => 'GB', 'rawweighting' => 65535]], $data->getInternal('countrycodesgeographical')->value);
        $this->assertSame([['value' => 'POINT(1 2)', 'rawweighting' => 65535]], $data->getInternal('averagelocation')->value);
        $this->assertSame([['value' => 25, 'rawweighting' => 65535]], $data->getInternal('accuracyradiusmin')->value);
        $this->assertSame([['value' => 51.5, 'rawweighting' => 65535]], $data->getInternal('latitude')->value);
        $this->assertSame([['value' => true, 'rawweighting' => 65535]], $data->getInternal('isproxy')->value);
        $this->assertSame('An ISP', $data->getInternal('registeredname')->value);
        $this->assertSame(60, $data->getInternal('timezoneoffset')->value);
        $this->assertSame(-0.12, $data->getInternal('longitude')->value);
        $this->assertFalse($data->getInternal('iscrawler')->value);
        $this->assertSame('POLYGON((0 0,1 0,1 1,0 0))', $data->getInternal('areas')->value);
        $this->assertSame(['GB', 'FR'], $data->getInternal('countries')->value);

        // A scalar type reaching a weighted accessor would silently change the
        // returned shape.
        $this->assertSame(
            ['CountryCodesGeographical', 'AverageLocation', 'AccuracyRadiusMin', 'Latitude', 'IsProxy'],
            $result->weightedRequests
        );
    }

    /**
     * Latitude and Longitude are converted from a Declination and an Azimuth,
     * so their numbers are given to 3 decimal places, rounding a half away
     * from zero, whichever accessor reads them. A stored Declination of 6751
     * converts to 90 * 6751 / 32767, and a stored Azimuth of 4274 to
     * 180 * 4274 / 32767.
     */
    public function testLatitudeAndLongitudeAreGivenToThreeDecimalPlaces(): void
    {
        $latitude = 90 * 6751 / 32767;
        $longitude = 180 * 4274 / 32767;
        $this->assertSame(18.542741172521133, $latitude);
        $this->assertSame(23.47849971007416, $longitude);

        foreach (['WeightedDouble', 'WeightedSingle'] as $type) {
            $data = $this->buildData(
                [
                    'latitude' => ['name' => 'Latitude', 'type' => $type],
                    'longitude' => ['name' => 'Longitude', 'type' => $type],
                ],
                [
                    'Latitude' => new StubSwigValue(true, new StubSwigList([
                        new StubWeightedValue($latitude, 49152),
                        new StubWeightedValue(-$latitude, 16383),
                    ])),
                    'Longitude' => new StubSwigValue(true, new StubSwigList([
                        new StubWeightedValue($longitude, 65535),
                    ])),
                ]
            );

            $this->assertSame(
                [
                    ['value' => 18.543, 'rawweighting' => 49152],
                    ['value' => -18.543, 'rawweighting' => 16383],
                ],
                $data->getInternal('latitude')->value,
                $type
            );
            $this->assertSame(
                [['value' => 23.478, 'rawweighting' => 65535]],
                $data->getInternal('longitude')->value,
                $type
            );
        }

        foreach (['Double', 'Single'] as $type) {
            $data = $this->buildData(
                [
                    'latitude' => ['name' => 'Latitude', 'type' => $type],
                    'longitude' => ['name' => 'Longitude', 'type' => $type],
                ],
                [
                    'Latitude' => new StubSwigValue(true, $latitude),
                    'Longitude' => new StubSwigValue(true, -$longitude),
                ]
            );

            $this->assertSame(18.543, $data->getInternal('latitude')->value, $type);
            $this->assertSame(-23.478, $data->getInternal('longitude')->value, $type);
        }
    }

    /**
     * A number that is not a Latitude or a Longitude keeps every place it
     * has, and a coordinate with no value keeps its message.
     */
    public function testOtherNumbersAreNotRounded(): void
    {
        $data = $this->buildData(
            [
                'other' => ['name' => 'Other', 'type' => 'WeightedDouble'],
                'single' => ['name' => 'Single', 'type' => 'Double'],
                'latitude' => ['name' => 'Latitude', 'type' => 'WeightedSingle'],
            ],
            [
                'Other' => new StubSwigValue(true, new StubSwigList([
                    new StubWeightedValue(0.123456789, 65535),
                ])),
                'Single' => new StubSwigValue(true, 18.542741172521133),
                'Latitude' => new StubSwigValue(false, null, 'No location for this IP.'),
            ]
        );

        $this->assertSame(
            [['value' => 0.123456789, 'rawweighting' => 65535]],
            $data->getInternal('other')->value
        );
        $this->assertSame(18.542741172521133, $data->getInternal('single')->value);
        $this->assertFalse($data->getInternal('latitude')->hasValue);
        $this->assertSame('No location for this IP.', $data->getInternal('latitude')->noValueMessage);
    }

    /**
     * Mcc is weighted even though its metadata type is "string".
     */
    public function testMccIsTreatedAsWeightedDespiteItsStringType(): void
    {
        $result = new StubSwigResult([
            'Mcc' => new StubSwigValue(true, new StubSwigList([new StubWeightedValue('234', 65535)])),
        ]);
        $data = new SwigData(
            new StubSwigEngine(['mcc' => ['name' => 'Mcc', 'type' => 'string']]),
            $result
        );

        $this->assertSame([['value' => '234', 'rawweighting' => 65535]], $data->getInternal('mcc')->value);
        $this->assertSame(['Mcc'], $result->weightedRequests);
        $this->assertSame([], $result->scalarRequests);
    }

    /**
     * The IP addresses supplied as evidence are echoed back rather than read
     * from the results.
     */
    public function testEchoPropertiesComeFromTheEvidence(): void
    {
        $engine = new StubSwigEngine([]);
        $result = new StubSwigResult([]);

        $supplied = new SwigData($engine, $result, '1.2.3.4', '::1');
        $this->assertSame('1.2.3.4', $supplied->getInternal('ip')->value);
        $this->assertSame('::1', $supplied->getInternal('IPv6')->value);

        $absent = new SwigData($engine, $result);
        $this->assertFalse($absent->getInternal('ip')->hasValue);
        $this->assertFalse($absent->getInternal('ipv6')->hasValue);
    }

    public function testUnknownPropertyReturnsNull(): void
    {
        $data = new SwigData(new StubSwigEngine([]), new StubSwigResult([]));

        $this->assertNull($data->getInternal('notaproperty'));
    }

    /**
     * @param array<string, array<string, string>> $properties
     * @param array<string, StubSwigValue> $values
     */
    private function buildData(array $properties, array $values): SwigData
    {
        return new SwigData(new StubSwigEngine($properties), new StubSwigResult($values));
    }

    /**
     * Every accessor is handed the position the engine gives for the name,
     * which is its place in the names the engine was created with.
     */
    public function testEveryReadGoesByPosition(): void
    {
        $properties = [
            'registeredname' => ['name' => 'RegisteredName', 'type' => 'String'],
            'iscrawler' => ['name' => 'IsCrawler', 'type' => 'Bool'],
            'mcc' => ['name' => 'Mcc', 'type' => 'String'],
        ];
        $positions = ['iscrawler' => 0, 'mcc' => 1, 'registeredname' => 2];
        $result = new StubSwigResult(
            [
                'RegisteredName' => new StubSwigValue(true, 'An ISP'),
                'IsCrawler' => new StubSwigValue(true, false),
                'Mcc' => new StubSwigValue(true, new StubSwigList([new StubWeightedValue('234', 65535)])),
            ],
            ['IsCrawler', 'Mcc', 'RegisteredName']
        );
        $data = new SwigData(new StubSwigEngine($properties, $positions), $result);

        $this->assertSame('An ISP', $data->getInternal('registeredname')->value);
        $this->assertFalse($data->getInternal('iscrawler')->value);
        $this->assertSame([['value' => '234', 'rawweighting' => 65535]], $data->getInternal('mcc')->value);

        $this->assertSame([2, 0, 1], $result->requestedKeys);
    }

    /**
     * A name the engine has no position for is read at no position, which
     * the native code answers with no value and its invalid property
     * message.
     */
    public function testANameWithNoPositionHasNoValue(): void
    {
        $result = new StubSwigResult(
            ['RegisteredName' => new StubSwigValue(true, 'An ISP')],
            ['RegisteredName']
        );
        $data = new SwigData(
            new StubSwigEngine(
                [
                    'registeredname' => ['name' => 'RegisteredName', 'type' => 'String'],
                    'registeredowner' => ['name' => 'RegisteredOwner', 'type' => 'String'],
                ],
                ['registeredname' => 0]
            ),
            $result
        );

        $value = $data->getInternal('registeredowner');

        $this->assertFalse($value->hasValue);
        $this->assertSame(StubSwigResult::INVALID_PROPERTY, $value->noValueMessage);
        $this->assertSame([-1], $result->requestedKeys);
    }

    /**
     * A read through the engine class goes at the position of the name in
     * the names the native engine was created with.
     */
    public function testAReadThroughTheEngineGoesByPosition(): void
    {
        $native = self::namedNative();
        $flowData = self::process(self::pipeline(self::engineOver($native)));

        $this->assertSame('An ISP', $flowData->ip->get('registeredname')->value);
        $this->assertSame(
            [['value' => 'GB', 'rawweighting' => 65535]],
            $flowData->ip->get('RegisteredCountry')->value
        );
        $this->assertSame([1, 0], $native->results[0]->requestedKeys);
    }

    /**
     * The positions are taken from the native engine once, and a refresh
     * keeps them, so a read after it names the same property, even when the
     * native engine then gives a later data set's names.
     */
    public function testThePositionsAreTakenOnceAndKeptThroughARefresh(): void
    {
        $native = self::namedNative();
        $engine = self::engineOver($native);
        $pipeline = self::pipeline($engine);

        $before = self::process($pipeline);
        $this->assertSame('An ISP', $before->ip->get('RegisteredName')->value);
        $engine->refreshData();
        $after = self::process($pipeline);
        $this->assertSame('An ISP', $after->ip->get('RegisteredName')->value);

        $this->assertSame([1], $native->results[0]->requestedKeys);
        $this->assertSame([1], $native->results[1]->requestedKeys);
        $this->assertSame(1, $native->requiredReads);
    }

    /**
     * A property that only a later data set has gets no position until the
     * engine is created again, and the others keep theirs.
     */
    public function testAPropertyOnlyALaterDataSetHasGetsNoPosition(): void
    {
        $engine = self::engineOver(self::namedNative());

        $this->assertSame(0, $engine->getPosition('RegisteredCountry'));
        $this->assertSame(1, $engine->getPosition('registeredname'));
        $this->assertSame(-1, $engine->getPosition('RegisteredOwner'));

        $engine->refreshData();

        $this->assertSame(0, $engine->getPosition('RegisteredCountry'));
        $this->assertSame(1, $engine->getPosition('registeredname'));
        $this->assertSame(-1, $engine->getPosition('RegisteredOwner'));
    }

    /**
     * A property only a later data file has is excluded from the engine's
     * configuration, which is the names it was created with.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/ip-intelligence-specification/pipeline-elements/ip-intelligence-on-premise.md
     */
    public function testAPropertyOnlyALaterDataSetHasIsExcluded(): void
    {
        $engine = self::engineOver(self::namedNative());
        $pipeline = self::pipeline($engine);
        $before = self::process($pipeline);

        $this->assertStringContainsString(MissingPropertyMessages::UNKNOWN, self::missing($before, 'RegisteredOwner'));

        $engine->refreshData();
        $after = self::process($pipeline);

        foreach (['RegisteredOwner', 'registeredowner'] as $name) {
            $this->assertStringContainsString(MissingPropertyMessages::PROPERTY_EXCLUDED, self::missing($after, $name));
        }
        $this->assertFalse($engine->getExcludedProperty('registeredOwner')['available']);
        $this->assertStringContainsString(MissingPropertyMessages::UNKNOWN, self::missing($after, 'NoSuchName'));
        // The list has only what can be read, as it had.
        $this->assertSame(['registeredname', 'ip', 'ipv6'], array_keys($engine->getProperties()));
        $this->assertNull($engine->getExcludedProperty('RegisteredName'));
        $this->assertFalse(isset($after->ip->registeredowner));
    }

    /**
     * Results read after a refresh use the properties of the data set they
     * were made from.
     */
    public function testResultsKeepTheirPropertiesThroughARefresh(): void
    {
        $engine = self::engineOver(self::namedNative());
        $pipeline = self::pipeline($engine);
        $before = self::process($pipeline);

        $engine->refreshData();
        $after = self::process($pipeline);

        $this->assertSame(
            [['value' => 'GB', 'rawweighting' => 65535]],
            $before->ip->get('RegisteredCountry')->value
        );
        $this->assertSame(
            [['value' => 'GB', 'rawweighting' => 65535]],
            $before->ip->getWeighted('registeredcountry')->value
        );
        $this->assertSame('An ISP', $before->ip->get('RegisteredName')->value);
        $this->assertTrue(isset($before->ip->registeredcountry));
        $this->assertFalse(isset($after->ip->registeredcountry));
        $this->assertStringContainsString(MissingPropertyMessages::UNKNOWN, self::missing($after, 'RegisteredCountry'));

        $engine->refreshData();
        $this->assertTrue($before->ip->get('RegisteredCountry')->hasValue);
        $this->assertTrue($after->ip->get('RegisteredName')->hasValue);
    }

    /**
     * A refresh that fails leaves the results as they were.
     */
    public function testAFailedRefreshLeavesTheResultsAsTheyWere(): void
    {
        $native = new class (
            self::CREATED_TYPES,
            ['RegisteredName' => new StubSwigValue(true, 'An ISP')],
            self::LATER_TYPES
        ) extends StubNamedNativeEngine {
            public function refreshData(?string $fileName = null): void
            {
                throw new \Exception('Not a data file.');
            }
        };
        $engine = self::engineOver($native);
        $pipeline = self::pipeline($engine);
        $before = self::process($pipeline);

        try {
            $engine->refreshData();
            $this->fail('The refresh did not throw.');
        } catch (\Exception $e) {
            $this->assertSame('Not a data file.', $e->getMessage());
        }

        $this->assertSame('An ISP', $before->ip->get('RegisteredName')->value);
        $this->assertSame('An ISP', self::process($pipeline)->ip->get('RegisteredName')->value);
    }

    private static function missing(FlowData $flowData, string $name): string
    {
        try {
            $flowData->ip->get($name);
        } catch (\Exception $e) {
            return $e->getMessage();
        }
        self::fail($name . ' has a value.');
    }

    private static function namedNative(): StubNamedNativeEngine
    {
        return new StubNamedNativeEngine(
            self::CREATED_TYPES,
            [
                'RegisteredCountry' => new StubSwigValue(true, new StubSwigList([
                    new StubWeightedValue('GB', 65535),
                ])),
                'RegisteredName' => new StubSwigValue(true, 'An ISP'),
            ],
            self::LATER_TYPES
        );
    }

    /**
     * The engine class over a stand-in native engine, set up as its
     * constructor sets it up once the native engine is built.
     */
    private static function engineOver(StubNamedNativeEngine $native): IpIntelligenceOnPremise
    {
        $engine = (new \ReflectionClass(IpIntelligenceOnPremise::class))
            ->newInstanceWithoutConstructor();
        $engine->engine = $native;
        (function (): void {
            $this->initEngineMetaData();
        })->call($engine);

        return $engine;
    }

    private static function pipeline(IpIntelligenceOnPremise $engine): Pipeline
    {
        return (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))->add($engine)->build();
    }

    private static function process(Pipeline $pipeline): FlowData
    {
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('query.client-ip', Constants::IPV4_ADDRESS);
        $flowData->process();

        return $flowData;
    }

    /**
     * A closed engine has no property of any name, because looking one up
     * needs the engine, and isset must answer rather than throw.
     */
    public function testIssetOnAClosedEngineAnswersFalse(): void
    {
        $engine = new class([]) extends StubSwigEngine {
            public function findProperty(string $name): ?array
            {
                throw new \Exception(Messages::ENGINE_CLOSED);
            }
        };
        $data = new SwigData($engine, new StubSwigResult([]));

        $this->assertFalse(isset($data->registeredname));
    }

    /**
     * The address looked up is given whatever the data file, so its two
     * properties list the tier of every data file.
     */
    public function testTheAddressPropertiesListEveryDataTier(): void
    {
        $properties = self::engineOver(self::namedNative())->getProperties();

        foreach (['ip', 'ipv6'] as $name) {
            $this->assertSame(
                ['IPIV4Asn', 'IPIV4Lite', 'IPIV4Enterprise'],
                $properties[$name]['datafiles'] ?? null,
                $name
            );
        }
    }

    /**
     * Any other failure of the lookup is a real one and reaches the caller,
     * rather than being read as the engine having no property of that name.
     */
    public function testIssetLetsAnyOtherFailureOut(): void
    {
        $engine = new class([]) extends StubSwigEngine {
            public function findProperty(string $name): ?array
            {
                throw new \Exception('The native metadata could not be read.');
            }
        };
        $data = new SwigData($engine, new StubSwigResult([]));

        $message = null;
        try {
            isset($data->registeredname);
        } catch (\Exception $exception) {
            $message = $exception->getMessage();
        }

        $this->assertSame('The native metadata could not be read.', $message);
    }
}
