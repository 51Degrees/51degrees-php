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

namespace fiftyone\pipeline\cloudrequestengine\tests;

use fiftyone\pipeline\cloudrequestengine\CloudEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\Utils;
use PHPUnit\Framework\TestCase;

/**
 * The Cloud Request Engine accepts only the keys the cloud service lists,
 * and the Cloud Aspect Engines, which read its response, accept none.
 */
class AcceptedEvidenceTests extends TestCase
{
    /**
     * The POST bodies sent to the test cloud service.
     *
     * @var array<string>
     */
    private array $sent = [];

    /**
     * @param array<string> $listed The cloud service's evidencekeys answer
     */
    private function cloudEngine(array $listed = ['header.User-Agent', 'query.User-Agent']): CloudRequestEngine
    {
        $client = $this->createMock(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function ($type, $url, $content, $origin) use ($listed) {
                if (strpos($url, 'accessibleProperties') !== false) {
                    return '{"Products": {"device": {"DataTier": "tier",' .
                        '"Properties": [{"Name": "value","Type": "String",' .
                        '"Category": "Device"}]}}}';
                }
                if (strpos($url, 'evidencekeys') !== false) {
                    return (string) json_encode($listed);
                }
                $this->sent[] = (string) $content;

                return '{"device":{"value":"1"}}';
            }
        );

        return new CloudRequestEngine([
            'resourceKey' => 'resource_key',
            'httpClient' => $client
        ]);
    }

    public function testCloudAspectEngineAcceptsNoEvidence()
    {
        $engine = new CloudEngine();

        foreach (['header.user-agent', 'header.if-none-match', 'query.tac',
            'server.client-ip'] as $key) {
            $this->assertFalse(
                $engine->filterEvidenceKey($key),
                "The Cloud Aspect Engine accepts {$key}"
            );
        }
    }

    /**
     * The engine knows the cloud service's keys before any Evidence is set,
     * so the Evidence the cloud service uses is kept. It also accepts each
     * page script's answer, a query or cookie value whose name starts 51D_,
     * and accepts no other key.
     */
    public function testCloudRequestEngineAcceptsTheCloudsKeysAndTheAnswers()
    {
        $engine = $this->cloudEngine();

        $this->assertTrue($engine->filterEvidenceKey('header.user-agent'));
        $this->assertTrue($engine->filterEvidenceKey('Query.User-Agent'));
        $this->assertTrue($engine->filterEvidenceKey('cookie.51d_test'));
        $this->assertTrue($engine->filterEvidenceKey('query.51D_test'));
        foreach (['header.if-none-match', 'header.x-test', 'header.51d_test',
            'server.client-ip'] as $key) {
            $this->assertFalse(
                $engine->filterEvidenceKey($key),
                "The Cloud Request Engine accepts {$key}"
            );
        }
    }

    /**
     * The engine accepts the keys the cloud service lists, and the filter
     * gives them in the service's order.
     */
    public function testTheKeysTheServiceListsAreAccepted()
    {
        $listed = ['header.User-Agent', 'header.accept-language', 'query.User-Agent', 'query.id.email'];
        $engine = $this->cloudEngine($listed);

        $this->assertSame($listed, $engine->getEvidenceKeyFilter()->getList());
        foreach ($listed as $key) {
            $this->assertTrue($engine->filterEvidenceKey($key), $key);
        }
    }

    /**
     * The headers the cloud service lists, in the response's Vary header.
     */
    public function testTheHeadersTheServiceLists()
    {
        $engine = $this->cloudEngine(['header.User-Agent', 'header.accept-language']);
        $flowData = (new PipelineBuilder())->add($engine)->build()->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');

        $vary = Utils::javascriptResponse($flowData, ['REQUEST_METHOD' => 'GET'])->headers['Vary'];
        $this->assertStringContainsString('User-Agent', $vary);
        $this->assertStringContainsString('Accept-Language', $vary);
    }

    /**
     * In a web Pipeline holding the Cloud Request Engine, a header the cloud
     * service uses reaches it, and a header no element uses is sent as well,
     * because the cloud request carries every Evidence value but the
     * reserved names. A header no element uses is still not kept for get().
     */
    public function testACloudPipelineSendsEveryHeader()
    {
        $engine = $this->cloudEngine();
        $pipeline = (new PipelineBuilder())->add($engine)->build();
        $flowData = $pipeline->createFlowData();

        $flowData->evidence->set('header.user-agent', 'iPhone');
        $flowData->evidence->set('header.if-none-match', '"etag"');
        $flowData->evidence->set('header.x-test', 'not used');
        $flowData->process();

        $this->assertCount(1, $this->sent);
        parse_str($this->sent[0], $form);
        $this->assertSame('iPhone', $form['user-agent'] ?? null);
        $this->assertSame('"etag"', $form['if-none-match'] ?? null);
        $this->assertSame('not used', $form['x-test'] ?? null);
        $this->assertNull($flowData->evidence->get('header.x-test'));
    }
}
