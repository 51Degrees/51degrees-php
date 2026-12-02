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

use fiftyone\pipeline\cloudrequestengine\CloudRequestData;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEvidenceKeyFilter;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\DataKeyedCache;
use PHPUnit\Framework\TestCase;

/**
 * A cache holding the Cloud Request Engine's responses in memory.
 */
class AnswerKeyArrayCache extends DataKeyedCache
{
    /** @var array<string, mixed> */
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
 * A page's scripts send their answers as query and cookie values whose name
 * starts 51D_ and changes with each script, so the cloud service lists none
 * of them among its evidence keys. The Cloud Request Engine accepts them,
 * which puts them in the cache key, so two requests that differ only in an
 * answer each reach the cloud service and get their own response, and the
 * same answer again is served from the cache.
 */
class AnswerCacheKeyTests extends TestCase
{
    private const RESOURCE_KEY = 'AAAAAAAAAAAA';

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 '
        . 'Safari/537.36';

    /**
     * The bodies of the data requests that reached the cloud service.
     *
     * @var array<string>
     */
    private array $sent = [];

    public function testAnAnswerIsPartOfTheCacheKey(): void
    {
        foreach ([
            'query.51D_k3Jq9xT',
            'cookie.51d_Pos_m8Rt',
            'Query.51D_',
            'COOKIE.51D_x',
        ] as $key) {
            $pipeline = $this->pipeline();
            $answers = [];
            foreach (['1|first', '1|second', '1|first'] as $value) {
                $answers[] = $this->answerFor($pipeline, $key, $value);
            }
            $this->assertSame(
                ['1|first', '1|second', '1|first'],
                $answers,
                "Each request carrying {$key} gets the response to its own value"
            );
            $this->assertCount(
                2,
                $this->sent,
                "The repeated {$key} value is served from the cache"
            );
        }
    }

    /**
     * A value whose name does not start 51D_, or that arrives under a
     * prefix other than query or cookie, is not an answer. It is still sent,
     * but it is not part of the cache key, so the second request is served
     * from the cache as before.
     */
    public function testAValueThatIsNotAnAnswerIsNotPartOfTheCacheKey(): void
    {
        foreach (['query.x51D_k3', 'header.51D_k3', 'server.51D_k3'] as $key) {
            $pipeline = $this->pipeline();
            $this->answerFor($pipeline, $key, '1|first');
            $this->answerFor($pipeline, $key, '1|second');
            $this->assertCount(
                1,
                $this->sent,
                "A request differing only in {$key} is served from the cache"
            );
        }
    }

    public function testTheFilterAcceptsTheListedKeysAndTheAnswers(): void
    {
        $filter = new CloudRequestEvidenceKeyFilter(['header.user-agent']);

        foreach ([
            'header.User-Agent',
            'query.51D_a',
            'QUERY.51d_',
            'cookie.51D_Pos',
            'Cookie.51d_x.y',
        ] as $key) {
            $this->assertTrue(
                $filter->filterEvidenceKey($key),
                "The filter accepts {$key}"
            );
        }
        foreach ([
            'header.51D_a',
            'server.51D_a',
            '51D_a',
            'query.51D',
            'query.51D-a',
            'query.x51D_a',
            'query.',
        ] as $key) {
            $this->assertFalse(
                $filter->filterEvidenceKey($key),
                "The filter does not accept {$key}"
            );
        }
        $this->assertSame(['header.user-agent'], $filter->getList());
    }

    /**
     * Processes one request carrying the User-Agent and the value, and
     * gives the answer the cloud service echoed back for it.
     */
    private function answerFor(Pipeline $pipeline, string $key, string $value): string
    {
        $data = $pipeline->createFlowData();
        $data->evidence->set('header.user-agent', self::CHROME);
        $data->evidence->set($key, $value);
        $data->process();

        $json = json_decode(
            (string) CloudRequestData::jsonResponseOf(
                $data->get('cloud-response')
            ),
            true
        );

        return (string) ($json['device']['answer'] ?? '');
    }

    private function pipeline(): Pipeline
    {
        $this->sent = [];
        $engine = new CloudRequestEngine([
            'httpClient' => $this->echoingClient(),
            'resourceKey' => self::RESOURCE_KEY,
        ]);
        $engine->setCache(new AnswerKeyArrayCache());

        return (new PipelineBuilder(['addJavaScriptBuilder' => false]))
            ->add($engine)
            ->build();
    }

    /**
     * A client that answers each data request with the value of the field
     * whose name holds 51D_ as the device's answer, and records the body.
     */
    private function echoingClient(): HttpClient
    {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url, ?string $content): string {
                $lower = strtolower($url);
                if (strpos($lower, 'accessibleproperties') !== false) {
                    return '{"Products": {"device": {"Properties": [' .
                        '{"Name": "Answer", "Type": "String"}]}}}';
                }
                if (strpos($lower, 'evidencekeys') !== false) {
                    return '["header.user-agent","query.user-agent"]';
                }
                $this->sent[] = (string) $content;
                $answer = '';
                foreach (explode('&', (string) $content) as $pair) {
                    [$name, $field] = array_pad(explode('=', $pair, 2), 2, '');
                    if (stripos(urldecode($name), '51d_') !== false) {
                        $answer = urldecode($field);
                    }
                }

                return (string) json_encode(
                    ['device' => ['answer' => $answer]]
                );
            }
        );

        return $client;
    }
}
