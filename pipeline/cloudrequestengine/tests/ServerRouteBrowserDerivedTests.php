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

use fiftyone\pipeline\cloudrequestengine\CloudPassThroughEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\PipelineBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The server route end to end. A publisher's server serves the pipeline's
 * own JavaScript to the browser, which runs the browser tests the cloud
 * handed out as JavaScript Properties of browserderived and posts their
 * answers back. These scripts reach the page through the pass through
 * engine, the JSON Builder and the JavaScript Builder, with no Property
 * named anywhere. More than one browser test, under made-up names, is run.
 */
class ServerRouteBrowserDerivedTests extends TestCase
{
    // Made-up JavaScript Property names, so a package keyed on a single
    // name would fail.
    private const FIRST = 'SomeCheckJavaScript';
    private const SECOND = 'AnotherCheckJavaScript';

    // Distinctive script bodies to find in the generated page JavaScript.
    private const FIRST_SCRIPT = 'window.__firstBrowserTestRan = true;';
    private const SECOND_SCRIPT = 'window.__secondBrowserTestRan = true;';

    // Scripts that store an answer, as a browser test does.
    private const FIRST_ANSWER = "document.cookie = '51D_SomeCheck=' + 'first';";
    private const SECOND_ANSWER = "document.cookie = '51D_AnotherCheck=' + 'second';";

    /**
     * Both browser tests the cloud handed out run in the page's own
     * JavaScript Builder script.
     */
    public function testBothBrowserTestsRunInThePageScript(): void
    {
        $javascript = $this->pageJavaScript();

        $this->assertStringContainsString(self::FIRST_SCRIPT, $javascript);
        $this->assertStringContainsString(self::SECOND_SCRIPT, $javascript);
    }

    /**
     * Both browser tests reach the Flow Data under the names the cloud
     * gave, and the page's script runs both and sends both answers on its
     * next request. The script runs in Node, which every GitHub hosted
     * runner has, with browser_tests_harness.js as the browser.
     */
    public function testBothAnswersAreSentOnTheNextRequest(): void
    {
        $flowData = $this->process(self::FIRST_ANSWER, self::SECOND_ANSWER);

        $this->assertSame(
            self::FIRST_ANSWER,
            $flowData->browserderived->{strtolower(self::FIRST)}->value
        );
        $this->assertSame(
            self::SECOND_ANSWER,
            $flowData->browserderived->{strtolower(self::SECOND)}->value
        );

        $seen = $this->runInNode($flowData->javascriptbuilder->javascript);

        $this->assertSame([], $seen['errors']);
        $this->assertCount(1, $seen['requests'], (string) json_encode($seen));
        $this->assertSame('POST', $seen['requests'][0]['method']);
        $this->assertStringContainsString('example.com/json', $seen['requests'][0]['url']);
        parse_str($seen['requests'][0]['body'], $sent);
        $this->assertSame('first', $sent['51D_SomeCheck'] ?? null);
        $this->assertSame('second', $sent['51D_AnotherCheck'] ?? null);
    }

    /**
     * The requests a page script made and the errors it logged, as
     * browser_tests_harness.js gives them, with each request answered by
     * JSON that holds no more browser tests.
     *
     * @return array<string, mixed>
     */
    private function runInNode(string $javascript): array
    {
        $script = (string) tempnam(sys_get_temp_dir(), 'page');
        $response = (string) tempnam(sys_get_temp_dir(), 'json');
        try {
            file_put_contents($script, $javascript);
            file_put_contents($response, '{"device":{"ismobile":false}}');
            $node = proc_open(
                ['node', __DIR__ . '/browser_tests_harness.js', $script, $response],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $this->assertIsResource($node);
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($node), $errors);
        } finally {
            unlink($script);
            unlink($response);
        }
        $seen = json_decode($output, true);
        $this->assertIsArray($seen, $output);

        return $seen;
    }

    private function pageJavaScript(): string
    {
        return $this->process(self::FIRST_SCRIPT, self::SECOND_SCRIPT)->javascriptbuilder->javascript;
    }

    /**
     * The Flow Data of a page request, with the two scripts given as the
     * browser tests the cloud hands out.
     */
    private function process(string $first, string $second): FlowData
    {
        $engine = new CloudRequestEngine([
            'httpClient' => $this->client($first, $second),
            'resourceKey' => 'AAAAAAAAAAAA',
        ]);

        $pipeline = (new PipelineBuilder([
            'addJavaScriptBuilder' => true,
            'javascriptBuilderSettings' => [
                'endpoint' => '/json',
                'minify' => false,
            ],
        ]))
            ->add($engine)
            ->add(new CloudPassThroughEngine('browserderived'))
            ->build();

        $flowData = $pipeline->createFlowData();
        $flowData->evidence->setFromWebRequest(
            [
                'HTTP_HOST' => 'example.com',
                'HTTP_USER_AGENT' => 'Mozilla/5.0',
                'REMOTE_ADDR' => '127.0.0.1',
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/',
            ],
            [],
            []
        );
        $flowData->process();

        return $flowData;
    }

    private function client(string $first, string $second): HttpClient
    {
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function (string $type, string $url, ?string $content) use ($first, $second): string {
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
                    return '["query.User-Agent","header.user-agent"]';
                }

                return sprintf(
                    '{"browserderived":{"%s":"%s","%s":"%s"},' .
                    '"javascriptProperties":["browserderived.%s",' .
                    '"browserderived.%s"]}',
                    strtolower(self::FIRST),
                    $first,
                    strtolower(self::SECOND),
                    $second,
                    strtolower(self::FIRST),
                    strtolower(self::SECOND)
                );
            }
        );

        return $client;
    }
}
