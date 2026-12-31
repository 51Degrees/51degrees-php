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
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\DataKeyedCache;
use PHPUnit\Framework\TestCase;

/**
 * A cache that keeps every entry in memory and counts its reads and writes.
 */
class MemoryResultsCache extends DataKeyedCache
{
    /**
     * The reads and writes made.
     */
    public int $calls = 0;

    /**
     * @var array<string, mixed>
     */
    private array $entries = [];

    public function get($cacheKey)
    {
        ++$this->calls;

        return $this->entries[serialize($cacheKey)] ?? null;
    }

    public function set($cacheKey, $value): void
    {
        ++$this->calls;
        $this->entries[serialize($cacheKey)] = $value;
    }
}

/**
 * A cloud engine takes its results from the Cloud Request Engine and uses
 * no Evidence, so the cache goes on the Cloud Request Engine. A cloud
 * engine ignores a cache with one warning, and each request gets the result
 * made for its own Evidence.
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

    /**
     * The messages the Pipeline logged.
     *
     * @var array<string>
     */
    private array $logged = [];

    /**
     * Records a message the Pipeline logged.
     *
     * @param array<string, string> $log
     */
    public function record(array $log): void
    {
        $this->logged[] = $log['message'];
    }

    /**
     * Exactly one message says the cache is ignored, naming the engine and
     * where the cache goes.
     */
    private function assertOneCacheWarning(): void
    {
        $warnings = array_values(array_filter(
            $this->logged,
            fn (string $message): bool =>
                strpos($message, 'ignores the cache') !== false
        ));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString(CloudEngine::class, $warnings[0]);
        $this->assertStringContainsString('CloudRequestEngine', $warnings[0]);
    }

    /**
     * A cache given to a cloud engine before it is in a Pipeline is ignored
     * with one warning, logged when the engine is added to the Pipeline, the
     * engine never reads from or stores in it, and each request gets its
     * own result.
     */
    public function testACacheGivenBeforeThePipelineIsIgnoredWithOneWarning(): void
    {
        $engine = self::deviceEngine();
        $cache = new MemoryResultsCache();

        $engine->setCache($cache);
        $pipeline = $this->pipeline($engine, null);
        $engine->setCache($cache);

        $this->assertTrue(self::isMobile($pipeline, self::MOBILE_USER_AGENT));
        $this->assertFalse(
            self::isMobile($pipeline, self::DESKTOP_USER_AGENT),
            'The second request gets the result for its own Evidence.'
        );
        $this->assertOneCacheWarning();
        $this->assertSame(0, $cache->calls, 'The cache is never used.');
    }

    /**
     * A cache given to a cloud engine already in a Pipeline is ignored with
     * one warning, logged to that Pipeline, and is never used.
     */
    public function testACacheGivenInThePipelineIsIgnoredWithOneWarning(): void
    {
        $engine = self::deviceEngine();
        $pipeline = $this->pipeline($engine, null);
        $cache = new MemoryResultsCache();

        $engine->setCache($cache);
        $engine->setCache($cache);

        $this->assertTrue(self::isMobile($pipeline, self::MOBILE_USER_AGENT));
        $this->assertFalse(self::isMobile($pipeline, self::DESKTOP_USER_AGENT));
        $this->assertOneCacheWarning();
        $this->assertSame(0, $cache->calls, 'The cache is never used.');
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

        $test = $this;
        $logger = new class ('trace', ['test' => $test]) extends Logger {
            public function logInternal(array $log): void
            {
                $this->settings['test']->record($log);
            }
        };

        return (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))
            ->addLogger($logger)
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

    /**
     * A cache keeps the values of a result, so of a Cloud Request Engine in
     * one it serializes no setting that is a key. An engine serialized
     * anywhere else has every field.
     */
    public function testTheFieldsOfTheEngineACacheSerializes(): void
    {
        $httpClient = new class extends HttpClient {
            public function makeCloudRequest(
                string $type,
                string $url,
                ?string $content,
                ?string $originHeader
            ): string {
                if (stripos($url, 'evidencekeys') !== false) {
                    return '["header.user-agent"]';
                }

                return stripos($url, 'accessibleproperties') !== false
                    ? '{"Products":{"device":{"DataTier":"tier","Properties":[]}}}' : '{"device":{}}';
            }
        };
        $cloud = new class(['resourceKey' => 'resource', 'licenseKey' => 'license',
            'httpClient' => $httpClient]) extends CloudRequestEngine {
            public function __serialize(): array
            {
                return array_intersect_key((array) $this, array_flip($this->__sleep()));
            }
        };
        $cache = new class extends DataKeyedCache {
            public ?CloudRequestEngine $engine = null;
            /** @var array<string, mixed> */
            public array $kept = [];

            public function get($cacheKey)
            {
                return null;
            }

            public function set($cacheKey, $value): void
            {
                $this->kept = $this->engine->__serialize();
            }
        };
        $cache->engine = $cloud;
        $cloud->setCache($cache);
        (new PipelineBuilder(['addJavaScriptBuilder' => false]))->add($cloud)->build()
            ->createFlowData()->process();

        $this->assertArrayHasKey('baseURL', $cache->kept);
        $this->assertArrayNotHasKey('resourceKey', $cache->kept);
        $this->assertArrayNotHasKey('licenseKey', $cache->kept);
        $elsewhere = $cloud->__serialize();
        $this->assertSame('resource', $elsewhere['resourceKey']);
        $this->assertSame('license', $elsewhere['licenseKey']);
    }
}
