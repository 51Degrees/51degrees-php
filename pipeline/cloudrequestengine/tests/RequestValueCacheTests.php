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

namespace fiftyone\pipeline\cloudrequestengine\tests;

use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\AspectDataDictionary;
use fiftyone\pipeline\engines\DataKeyedCache;
use PHPUnit\Framework\TestCase;

/**
 * A cache holding the Cloud Request Engine's responses.
 */
class ArrayCache extends DataKeyedCache
{
    /**
     * @var array<string, mixed>
     */
    public array $entries = [];

    public function get($cacheKey)
    {
        return $this->entries[json_encode($cacheKey)] ?? null;
    }

    public function set($cacheKey, $value): void
    {
        $this->entries[json_encode($cacheKey)] = $value;
    }
}

/**
 * A response made for one visitor is neither stored in the cache nor served
 * from it. That is a response with a top-level member named fodid in any
 * case, a browserderived member holding a JavaScript Property with a value,
 * or a sealed Human Confidence result. Every other response is cached as
 * before.
 */
class RequestValueCacheTests extends TestCase
{
    /**
     * @var array<string>
     */
    private array $sent = [];

    /**
     * The accessible Properties a Resource Key with the device product
     * alone gives. Tests that need the Cloud Request Engine to know the type
     * of a browserderived Property pass their own instead.
     */
    private const DEVICE_PRODUCTS =
        '{"Products": {"device": {"DataTier": "tier",' .
        '"Properties": [{"Name": "value","Type": "String",' .
        '"Category": "Device"}]}}}';

    private function engine(
        string $response,
        ArrayCache $cache,
        ?string $accessibleProperties = null
    ): CloudRequestEngine {
        $this->sent = [];
        $accessibleProperties = $accessibleProperties ?? self::DEVICE_PRODUCTS;
        $client = $this->createMock(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function ($type, $url, $content, $origin) use ($response, $accessibleProperties) {
                if (strpos($url, 'accessibleProperties') !== false) {
                    return $accessibleProperties;
                }
                if (strpos($url, 'evidencekeys') !== false) {
                    return '["header.User-Agent"]';
                }
                $this->sent[] = (string) $content;

                return $response;
            }
        );

        $engine = new CloudRequestEngine([
            'resourceKey' => 'resource_key',
            'httpClient' => $client
        ]);
        $engine->setCache($cache);

        return $engine;
    }

    /**
     * Process two requests with the same Evidence and return the number of
     * requests that went to the cloud service.
     */
    private function requestsSent(
        string $response,
        ?ArrayCache $cache = null,
        ?string $accessibleProperties = null
    ): int {
        $cache = $cache ?? new ArrayCache();
        $pipeline = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))->add($this->engine($response, $cache, $accessibleProperties))->build();

        for ($request = 0; $request < 2; $request++) {
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'same');
            $flowData->process();
        }

        return count($this->sent);
    }

    public function testAResponseWithoutAFodidIsCached()
    {
        $this->assertSame(1, $this->requestsSent('{"device":{"value":"1"}}'));
    }

    public function testAResponseWithATopLevelFodidIsNotCached()
    {
        $this->assertSame(
            2,
            $this->requestsSent('{"device":{"value":"1"},"fodid":{"value":"a"}}')
        );
    }

    public function testTheMemberNameIsMatchedInAnyCase()
    {
        $this->assertSame(
            2,
            $this->requestsSent('{"device":{"value":"1"},"FodId":"a"}')
        );
    }

    public function testAFodidBelowTheTopLevelIsCached()
    {
        $this->assertSame(
            1,
            $this->requestsSent('{"device":{"value":"1","fodid":"a"}}')
        );
    }

    /**
     * A sealed result is text that is not blank and is not High, Medium or
     * Low in any letter case. The route a call takes decides sealing, so a
     * sealed result can be Passive.
     */
    public function testASealedPassiveResultIsNotCached()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"derived":{"humanconfidence":"AKZrUdpSyCDDBb1gSk3W2frqVWk7faTkj2jZx",'
            . '"humanconfidencesource":"Passive"}}'
        ));
    }

    public function testASealedResultIsMatchedInAnyCase()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"Derived":{"HumanConfidence":"sealed",'
            . '"HumanConfidenceSource":"Active"}}'
        ));
    }

    /**
     * An Active Value that is not sealed, as a call with a License Key valid
     * for Human Confidence gets, is not a sealed result.
     */
    public function testAnUnsealedActiveValueIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"derived":{"humanconfidence":"High",'
            . '"humanconfidencesource":"Active"}}'
        ));
    }

    /**
     * HumanConfidence's Values are High, Medium and Low, so any other text,
     * Unknown in any letter case included, is a sealed result.
     */
    public function testUnknownIsNotCached()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"derived":{"humanconfidence":"Unknown",'
            . '"humanconfidencesource":"Passive"}}'
        ));
        $this->assertSame(2, $this->requestsSent(
            '{"derived":{"humanconfidence":"uNKNOWN"}}'
        ));
    }

    public function testAValueInAnotherLetterCaseIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"derived":{"humanconfidence":"hIGH"}}'
        ));
        $this->assertSame(1, $this->requestsSent(
            '{"derived":{"humanconfidence":"medium"}}'
        ));
    }

    public function testANullValueIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"derived":{"humanconfidence":null,'
            . '"humanconfidencenullreason":"No Human Confidence."}}'
        ));
    }

    public function testABlankValueIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"derived":{"humanconfidence":" "}}'
        ));
    }

    public function testAValueOfWhiteSpaceOnlyIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"derived":{"humanconfidence":"' . implode('', array_map(
                fn ($code) => sprintf('\\u%04x', $code),
                [0x85, 0xA0, 0x3000, 0x09]
            )) . '"}}'
        ));
    }

    /**
     * The accessible Properties for a Resource Key that gives the device
     * product and the named browserderived Properties, each of the given
     * type, so the Cloud Request Engine knows their types. The names are
     * made up, so nothing is keyed on a fixed Property name.
     *
     * @param array<array{string, string}> $browserDerived name and type pairs
     */
    private static function products(array $browserDerived): string
    {
        $list = [];
        foreach ($browserDerived as [$name, $type]) {
            $list[] = sprintf(
                '{"Name": "%s","Type": "%s","Category": "Browser"}',
                $name,
                $type
            );
        }

        return '{"Products": {"device": {"DataTier": "tier","Properties": ' .
            '[{"Name": "value","Type": "String","Category": "Device"}]},' .
            '"browserderived": {"DataTier": "tier","Properties": [' .
            implode(',', $list) . ']}}}';
    }

    /**
     * Route one. The response's javascriptProperties list names the Property
     * as a JavaScript Property of browserderived, so a non-empty value is
     * made for one visitor, even where the accessible Properties give it
     * another type. The list wins.
     */
    public function testAListedJavaScriptPropertyIsNotCached()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"browserderived":{"SomeCheckJavaScript":"run();"},' .
            '"javascriptProperties":["browserderived.SomeCheckJavaScript"]}',
            null,
            self::products([['SomeCheckJavaScript', 'String']])
        ));
    }

    /**
     * The javascriptProperties entry is matched in any letter case, element
     * name and Property name alike. The accessible Properties give the
     * Property a non-JavaScript type, so only a case-insensitive match of
     * the upper case list entry keeps the response out of the cache; a
     * case-sensitive match would miss it and the non-JavaScript type would
     * cache the response.
     */
    public function testAListedJavaScriptPropertyIsMatchedInAnyCase()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"browserderived":{"SomeCheckJavaScript":"run();"},' .
            '"javascriptProperties":["BROWSERDERIVED.SOMECHECKJAVASCRIPT"]}',
            null,
            self::products([['SomeCheckJavaScript', 'String']])
        ));
    }

    /**
     * Route two. The accessible Properties give the Property the JavaScript
     * type, with no javascriptProperties list, so a non-empty value is made
     * for one visitor.
     */
    public function testATypedJavaScriptPropertyIsNotCached()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"browserderived":{"SomeCheckJavaScript":"run();"}}',
            null,
            self::products([['SomeCheckJavaScript', 'JavaScript']])
        ));
    }

    /**
     * The same, with the Property's name in another letter case in the
     * response. The test after this one shows that the type is found
     * whatever the letter case of the name.
     */
    public function testATypedJavaScriptPropertyInAnotherCaseIsNotCached()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"browserderived":{"SOMECHECKJAVASCRIPT":"run();"}}',
            null,
            self::products([['SomeCheckJavaScript', 'JavaScript']])
        ));
    }

    /**
     * The accessible Property type route matches the Property name in any
     * letter case. The response spells a non-JavaScript Property's name in
     * another case than the accessible Properties give, and the response is
     * still cached, so the type was found despite the case; a case-sensitive
     * match would miss the type and the conservative fallback would refuse
     * to cache. A JavaScript type cannot be isolated from the fallback this
     * way, because both keep the response out of the cache.
     */
    public function testTheAccessiblePropertyTypeIsMatchedInAnyCase()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"browserderived":{"SCREENGAP":"42"}}',
            null,
            self::products([['screenGap', 'Int32']])
        ));
    }

    /**
     * Route three. Where neither the list nor the accessible Properties name
     * the Property, any non-empty browserderived Property is made for one
     * visitor, which can only refuse to cache.
     */
    public function testAnUntypedBrowserDerivedPropertyIsNotCached()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"browserderived":{"SomeCheckJavaScript":"run();"}}'
        ));
    }

    /**
     * Route four. A browserderived Property the accessible Properties give
     * another type, and the list does not name, is not a JavaScript
     * Property, so a value for it is still cached.
     */
    public function testANonJavaScriptBrowserDerivedPropertyIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"browserderived":{"ScreenGap":"42"}}',
            null,
            self::products([['ScreenGap', 'Int32']])
        ));
    }

    /**
     * More than one JavaScript Property, so a package keyed on a single name
     * would fail. Both are read, and either makes the response for one
     * visitor.
     */
    public function testTwoJavaScriptPropertiesAreNotCached()
    {
        $this->assertSame(2, $this->requestsSent(
            '{"browserderived":{"SomeCheckJavaScript":"first();",' .
            '"AnotherCheckJavaScript":"second();"},' .
            '"javascriptProperties":["browserderived.SomeCheckJavaScript",' .
            '"browserderived.AnotherCheckJavaScript"]}'
        ));
    }

    /**
     * Only a JavaScript Property of browserderived counts. The same name,
     * listed under another element, does not stop caching.
     */
    public function testAJavaScriptPropertyUnderAnotherElementIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"device":{"SomeCheckJavaScript":"run();"},' .
            '"javascriptProperties":["device.SomeCheckJavaScript"]}'
        ));
    }

    /**
     * A browserderived Property with no value, reported by its nullreason
     * member, is cached. Neither the empty value nor the nullreason member
     * is a value.
     */
    public function testAnEmptyBrowserDerivedPropertyIsCached()
    {
        $this->assertSame(1, $this->requestsSent(
            '{"browserderived":{"SomeCheckJavaScript":"",' .
            '"SomeCheckJavaScriptnullreason":"Off."}}'
        ));
    }

    public function testAnEntryHoldingASealedResultIsNotServed()
    {
        $cache = new ArrayCache();
        $pipelineEngine = $this->engine('{"device":{"value":"live"}}', $cache);
        $held = new AspectDataDictionary(
            $pipelineEngine,
            ['cloud' => '{"derived":{"humanconfidence":"sealed",'
                . '"humanconfidencesource":"Passive"}}']
        );
        $cache->entries[json_encode(['header.user-agent' => 'same'])] = $held;

        $pipeline = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))->add($pipelineEngine)->build();
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'same');
        $flowData->process();

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString(
            'live',
            $flowData->get('cloud')->get('cloud')
        );
    }

    public function testAnEntryHoldingAFodidIsNotServed()
    {
        $cache = new ArrayCache();
        $pipelineEngine = $this->engine('{"device":{"value":"live"}}', $cache);
        $held = new AspectDataDictionary(
            $pipelineEngine,
            ['cloud' => '{"fodid":{"value":"old"}}']
        );
        $cache->entries[json_encode(['header.user-agent' => 'same'])] = $held;

        $pipeline = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))->add($pipelineEngine)->build();
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'same');
        $flowData->process();

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString(
            'live',
            $flowData->get('cloud')->get('cloud')
        );
    }
}
