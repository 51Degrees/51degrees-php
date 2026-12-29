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

use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\DataKeyedCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The cache key is made from the Evidence the engine sends. Two requests that
 * differ only in a value it never sends share an answer, and two that differ
 * in a listed value it sends have one each.
 */
class CacheKeyEvidenceTests extends TestCase
{
    private const LISTED = [
        'header.user-agent', 'header.host', 'header.cookie', 'header.signature',
        'header.request-method', 'header.x-forwarded-proto', 'header.referer',
        'header.authorization', 'header.proxy-authorization',
        'server.request-method', 'server.request-path', 'server.request-query',
        'query.signature', 'query.signature-input', 'query.signature-agent',
        'query.host', 'query.protocol', 'query.request-method',
        'query.request-path', 'query.request-query', 'query.kept',
        'query.dotted.name',
    ];

    /**
     * Processes requests one after the other in a Pipeline with a cache.
     *
     * @param array<array<string, string>> $requests what differs from the
     *   Evidence of a GET of /
     * @param null|array<string> $accepted the keys an engine with a filter of
     *   its own accepts
     * @return array<array<string, string>> what was sent to the service
     */
    private function sentFor(array $requests, ?array $accepted = null): array
    {
        $sent = [];
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            static function (string $type, string $url, ?string $content) use (&$sent): string {
                if (stripos($url, 'accessibleproperties') !== false) {
                    return '{"Products":{"device":{"DataTier":"tier","Properties":[{"Name":"value","Type":"String","Category":"Device"}]}}}';
                }
                if (strpos($url, 'evidencekeys') !== false) {
                    return (string) json_encode(self::LISTED);
                }
                $values = [];
                foreach (explode('&', (string) $content) as $pair) {
                    [$name, $value] = explode('=', $pair, 2) + [1 => ''];
                    $values[strtolower(urldecode($name))] = urldecode($value);
                }
                $sent[] = $values;

                return '{"device":{"value":"1"}}';
            }
        );
        $settings = ['resourceKey' => 'AAAAAAAAAAAA', 'httpClient' => $client];
        $engine = $accepted === null
            ? new CloudRequestEngine($settings)
            : new class ($settings, $accepted) extends CloudRequestEngine {
                /** @var array<string> */
                private array $accepted;

                /**
                 * @param array<string, mixed> $settings
                 * @param array<string> $accepted
                 */
                public function __construct(array $settings, array $accepted)
                {
                    $this->accepted = $accepted;
                    parent::__construct($settings);
                }

                public function getEvidenceKeyFilter(): BasicListEvidenceKeyFilter
                {
                    return new BasicListEvidenceKeyFilter($this->accepted);
                }
            };
        $engine->setCache(new class () extends DataKeyedCache {
            /** @var array<string, mixed> */
            private array $entries = [];

            public function get($cacheKey)
            {
                return $this->entries[json_encode($cacheKey)] ?? null;
            }

            public function set($cacheKey, $value): void
            {
                $this->entries[json_encode($cacheKey)] = $value;
            }
        });
        $pipeline = (new PipelineBuilder(['addJavaScriptBuilder' => false]))->add($engine)->build();
        foreach ($requests as $request) {
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->setArray($request + [
                'header.host' => 'site.example',
                'header.user-agent' => 'one',
                'server.request-method' => 'GET',
                'server.request-path' => '/',
                'server.request-query' => '',
            ]);
            $flowData->process();
            $this->assertSame([], $flowData->errors);
        }

        return $sent;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function neverSent(): array
    {
        $keys = [
            'server.request-path', 'server.request-query', 'header.request-method',
            'header.cookie', 'QUERY.Host', 'query.not-listed', 'header.not-listed',
            'header.authorization', 'Header.Proxy-Authorization',
        ];
        foreach (['signature', 'signature-input', 'signature-agent', 'host',
            'protocol', 'request-method', 'request-path', 'request-query'] as $name) {
            $keys[] = 'query.' . $name;
        }

        return array_combine($keys, array_map(static fn (string $key): array => [$key], $keys));
    }

    /**
     * @dataProvider neverSent
     */
    #[DataProvider('neverSent')]
    public function testRequestsThatDifferInAValueNotUsedShareAnAnswer(string $key): void
    {
        $this->assertCount(1, $this->sentFor([[], [$key => 'x'], [$key => 'y']]));
    }

    /**
     * What an engine's own filter accepts is part of the cache key.
     */
    public function testAFilterOfItsOwnDecidesTheKeyToo(): void
    {
        $requests = [[], ['query.own' => 'x'], ['query.own' => 'y'], ['query.own' => 'x']];
        $this->assertCount(3, $this->sentFor($requests, ['header.user-agent', 'query.own']));
        $this->assertCount(1, $this->sentFor($requests));
    }

    /**
     * Requests that differ only in the Referer's query string share an
     * answer, and those from two pages don't.
     */
    public function testRefererTakesPartWithoutItsQueryString(): void
    {
        $sent = $this->sentFor([
            ['header.referer' => 'https://site.example/a?b'],
            ['header.referer' => 'https://site.example/a?c'],
            ['header.referer' => 'https://site.example/d?b'],
        ]);
        $this->assertSame(
            ['https://site.example/a', 'https://site.example/d'],
            array_column($sent, 'referer')
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sentKeys(): array
    {
        $keys = [
            'server.request-method', 'header.host', 'header.user-agent',
            'header.signature', 'header.x-forwarded-proto', 'query.kept',
            'query.51D_a', 'cookie.51D_a', 'header.51D_a',
            'header.kept', 'server.KEPT', 'own.kept', 'header.dotted.name',
        ];

        return array_combine($keys, array_map(static fn (string $key): array => [$key], $keys));
    }

    /**
     * @dataProvider sentKeys
     */
    #[DataProvider('sentKeys')]
    public function testRequestsThatDifferInAListedValueThatIsSentHaveAnAnswerEach(string $key): void
    {
        $sent = $this->sentFor([[$key => 'x'], [$key => 'y'], [$key => 'x'], [$key => 'y']]);
        $name = strtolower(explode('.', $key, 2)[1]);
        $this->assertSame(['x', 'y'], array_column($sent, $name));
    }
}
