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
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\DataKeyedCache;
use PHPUnit\Framework\TestCase;

/**
 * A cache that keeps every entry in memory.
 */
class MemoryResultsCache extends DataKeyedCache
{
    /**
     * @var array<string, mixed>
     */
    private array $entries = [];

    public function get($cacheKey)
    {
        return $this->entries[serialize($cacheKey)] ?? null;
    }

    public function set($cacheKey, $value): void
    {
        $this->entries[serialize($cacheKey)] = $value;
    }
}

/**
 * A cloud engine takes its results from the Cloud Request Engine and uses
 * no Evidence, so the cache goes on the Cloud Request Engine. A cloud
 * engine refuses a cache, and each request gets the result made for its own
 * Evidence.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/cloud-aspect-engine.md#configuration-options
 */
class CloudEngineCacheTests extends TestCase
{
    private const MOBILE_USER_AGENT = 'mobile';

    private const DESKTOP_USER_AGENT = 'desktop';

    private const PROPERTIES = '{"Products": {"device": {"DataTier": ' .
        '"tier", "Properties": [{"Name": "IsMobile", "Type": "Boolean", ' .
        '"Category": "Device"}]}}}';

    private const EVIDENCE_KEYS = '["header.User-Agent"]';

    /**
     * The data requests that reached the cloud service.
     */
    private int $dataRequests = 0;

    public function testSetCacheOnACloudEngineIsRefused(): void
    {
        $engine = self::deviceEngine();

        // The error says where the cache goes.
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('CloudRequestEngine');

        $engine->setCache(new MemoryResultsCache());
    }

    /**
     * A cloud engine asked for a cache, whatever it does with the request,
     * gives each of two requests with different Evidence its own result.
     */
    public function testDifferentRequestsWithACacheAskedOfTheCloudEngineEachGetTheirOwnResult(): void
    {
        $engine = self::deviceEngine();

        try {
            $engine->setCache(new MemoryResultsCache());
        } catch (\Exception $e) {
            // The refusal is tested above. Either way, each request must
            // get its own result.
        }
        $pipeline = $this->pipeline($engine, null);

        $this->assertTrue(self::isMobile($pipeline, self::MOBILE_USER_AGENT));
        $this->assertFalse(
            self::isMobile($pipeline, self::DESKTOP_USER_AGENT),
            'The second request gets the result for its own Evidence.'
        );
    }

    /**
     * The cache on the Cloud Request Engine serves a repeated request
     * without asking the cloud service again, and a request with different
     * Evidence still gets its own result.
     */
    public function testARepeatedRequestIsServedFromTheCloudRequestEngineCache(): void
    {
        $pipeline = $this->pipeline(
            self::deviceEngine(),
            new MemoryResultsCache()
        );

        $this->assertTrue(self::isMobile($pipeline, self::MOBILE_USER_AGENT));
        $this->assertFalse(self::isMobile($pipeline, self::DESKTOP_USER_AGENT));
        $this->assertTrue(self::isMobile($pipeline, self::MOBILE_USER_AGENT));
        $this->assertSame(
            2,
            $this->dataRequests,
            'The repeated request is served from the cache.'
        );
    }

    private static function deviceEngine(): CloudEngine
    {
        $engine = new CloudEngine();
        $engine->dataKey = 'device';

        return $engine;
    }

    /**
     * A Pipeline of a Cloud Request Engine, with the cache given, whose
     * client answers a request with the User-Agent MOBILE_USER_AGENT as a
     * mobile device and any other as not, followed by the cloud engine.
     */
    private function pipeline(
        CloudEngine $engine,
        ?DataKeyedCache $cache
    ): Pipeline {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url, $content): string {
                $lower = strtolower($url);
                if (strpos($lower, 'accessibleproperties') !== false) {
                    return self::PROPERTIES;
                }
                if (strpos($lower, 'evidencekeys') !== false) {
                    return self::EVIDENCE_KEYS;
                }
                ++$this->dataRequests;
                parse_str((string) $content, $fields);
                $userAgent = array_change_key_case($fields)['user-agent'];

                return (string) json_encode([
                    'device' => [
                        'ismobile' => $userAgent === self::MOBILE_USER_AGENT,
                    ],
                ]);
            }
        );
        $cloud = new CloudRequestEngine([
            'resourceKey' => 'resourcekey',
            'httpClient' => $client,
        ]);
        if ($cache !== null) {
            $cloud->setCache($cache);
        }

        return (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))
            ->add($cloud)
            ->add($engine)
            ->build();
    }

    private static function isMobile(Pipeline $pipeline, string $userAgent): bool
    {
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.User-Agent', $userAgent);
        $flowData->process();

        return $flowData->get('device')->get('ismobile')->value;
    }
}
