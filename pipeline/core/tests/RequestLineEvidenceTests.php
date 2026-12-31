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

namespace fiftyone\pipeline\core\tests;

use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\tests\classes\ListedEvidenceElement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The web integration adds the request line to Evidence exactly as it was
 * sent, under server.request-method, server.request-path and
 * server.request-query, and the scheme of the connection under
 * server.request-scheme. It adds them only when an element in the Pipeline
 * accepts one of them.
 */
class RequestLineEvidenceTests extends TestCase
{
    private const KEYS = [
        'server.request-method',
        'server.request-path',
        'server.request-query',
    ];

    /**
     * A Flow Data from a Pipeline whose one element accepts the given keys,
     * with Evidence read from a request described by $server.
     *
     * @param array<string> $accepted
     * @param array<string, string> $server
     */
    private static function flowData(array $accepted, array $server): FlowData
    {
        $flowData = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))
            ->add(new ListedEvidenceElement($accepted))
            ->build()
            ->createFlowData();
        $flowData->evidence->setFromWebRequest($server, [], []);

        return $flowData;
    }

    public static function provider_requestLine(): array
    {
        return [
            'query string' => [
                'GET',
                '/page?x=1&y=2',
                ['GET', '/page', 'x=1&y=2']
            ],
            'no query string' => ['GET', '/page', ['GET', '/page', '']],
            'empty query string' => ['GET', '/page?', ['GET', '/page', '']],
            'root' => ['HEAD', '/', ['HEAD', '/', '']],
            'encoded path and query' => [
                'POST',
                '/a%20b/%7Euser/caf%C3%A9?q=a%2Bb%20c+d&r=%3D&s=%2f',
                [
                    'POST',
                    '/a%20b/%7Euser/caf%C3%A9',
                    'q=a%2Bb%20c+d&r=%3D&s=%2f'
                ]
            ],
            'a question mark in the query' => [
                'GET',
                '/p?a=?b&c',
                ['GET', '/p', 'a=?b&c']
            ],
            // A target in absolute form gives its path alone, as RFC 9421
            // section 2.2.6 defines the path a signature covers.
            'absolute form' => [
                'GET',
                'http://example.com/page?x=1',
                ['GET', '/page', 'x=1']
            ],
            'absolute form, encoded, with a port' => [
                'GET',
                'HTTPS://user@Example.com:8443/a%20b/c%2F?q=%2F',
                ['GET', '/a%20b/c%2F', 'q=%2F']
            ],
            // A target with no path keeps what the request line carries.
            'absolute form with no path' => [
                'GET',
                'http://example.com?x=1',
                ['GET', '', 'x=1']
            ],
            'absolute form with no path or query' => [
                'GET',
                'http://example.com',
                ['GET', '', '']
            ],
            'absolute form, ended by a fragment' => [
                'GET',
                'http://example.com#x/page?y=1',
                ['GET', '#x/page', 'y=1']
            ],
            'absolute form with no authority' => [
                'GET',
                'http:/page?x=1',
                ['GET', '/page', 'x=1']
            ],
            'a scheme and a name' => ['GET', 'http:a', ['GET', 'a', '']],
            'a scheme and a path with no slash first' => ['GET', 'http:a/b', ['GET', 'a/b', '']],
            'a scheme alone' => ['GET', 'http:', ['GET', '', '']],
            'a scheme and a query' => ['GET', 'http:?x=1', ['GET', '', 'x=1']],
            'asterisk form' => ['OPTIONS', '*', ['OPTIONS', '*', '']],
        ];
    }

    /**
     * The three values are the request line byte for byte, with no
     * decoding, and the query is empty when the request has none.
     * @dataProvider provider_requestLine
     */
    #[DataProvider('provider_requestLine')]
    public function testTheRequestLineIsAddedAsSent(
        string $method,
        string $target,
        array $expected
    ) {
        $flowData = self::flowData(self::KEYS, [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $target,
        ]);

        $found = [];
        foreach (self::KEYS as $key) {
            $found[$key] = $flowData->evidence->get($key);
        }
        $this->assertSame(array_combine(self::KEYS, $expected), $found);
    }

    /**
     * An element that asks for one of the keys gets all three, and keys are
     * matched in any letters. The scheme is asked for by itself.
     */
    public function testOneAcceptedKeyBringsThemAll()
    {
        $flowData = self::flowData(['Server.Request-Path'], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/page?x=1',
        ]);

        $this->assertSame('/page', $flowData->evidence->get('server.request-path'));
        $this->assertSame(
            ['GET', '/page', 'x=1'],
            array_map(
                fn ($key) => $flowData->evidence->getAllIncludingUnaccepted()[$key] ?? null,
                self::KEYS
            )
        );
        $this->assertArrayNotHasKey('server.request-scheme', $flowData->evidence->getAllIncludingUnaccepted());
    }

    /**
     * An element can ask for the scheme alone, and it is that of the
     * connection whatever a header or the request target says.
     */
    public function testTheSchemeIsThatOfTheConnection()
    {
        $connections = [
            ['on', 'https'], ['ON', 'https'], ['1', 'https'], [1, 'https'],
            ['', 'http'], ['off', 'http'], ['OFF', 'http'], ['0', 'http'], [null, 'http'],
        ];
        $requests = [
            [],
            ['HTTP_REFERER' => 'https://site.example/'],
            ['HTTP_REFERER' => 'http://site.example/'],
            ['HTTP_X_FORWARDED_PROTO' => 'https'],
            ['HTTP_X_ORIGIN_PROTO' => 'http'],
            ['HTTP_FORWARDED' => 'proto=https'],
            ['HTTP_HTTPS' => 'on'],
            ['REQUEST_URI' => 'https://site.example/page'],
            ['REQUEST_URI' => 'http://site.example/page'],
        ];
        foreach ($connections as [$https, $scheme]) {
            foreach ($requests as $request) {
                $flowData = self::flowData(['server.request-scheme'], $request + [
                    'REQUEST_METHOD' => 'GET',
                    'REQUEST_URI' => '/page',
                    'HTTPS' => $https,
                ]);

                $this->assertSame(
                    $scheme,
                    $flowData->evidence->get('server.request-scheme'),
                    json_encode([$https, $request])
                );
            }
        }
    }

    /**
     * A Pipeline whose elements do not ask for the request line carries
     * none of it, not even among the values no element accepts.
     */
    public function testAPipelineThatDoesNotAskCarriesNone()
    {
        $flowData = self::flowData(['header.user-agent'], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/page?x=1',
            'HTTP_USER_AGENT' => 'agent',
        ]);

        $all = $flowData->evidence->getAllIncludingUnaccepted();
        $this->assertSame('agent', $all['header.user-agent'] ?? null);
        foreach (array_merge(self::KEYS, ['server.request-scheme']) as $key) {
            $this->assertArrayNotHasKey($key, $all);
        }
    }

    /**
     * Without a request target, or without a method, none of the three is
     * added, because the three go together. The connection still has a scheme.
     */
    public function testTheSchemeAloneWithoutARequestLine()
    {
        foreach ([['REQUEST_METHOD' => 'GET'], ['REQUEST_URI' => '/page'], []] as $server) {
            foreach (['on' => 'https', '' => 'http'] as $https => $scheme) {
                $flowData = self::flowData(array_merge(self::KEYS, ['server.request-scheme']), $server + ['HTTPS' => $https, 'HTTP_REFERER' => 'https://site.example/']);

                $all = $flowData->evidence->getAllIncludingUnaccepted();
                foreach (self::KEYS as $key) {
                    $this->assertArrayNotHasKey($key, $all);
                }
                $this->assertSame($scheme, $all['server.request-scheme'] ?? null);
            }
        }
    }

    /**
     * Without a connection, as when PHP runs from the command line, there is
     * no scheme or protocol to give. A request over plain HTTP has both.
     */
    public function testNoSchemeWithoutAConnection()
    {
        $commandLine = ['argc' => 1, 'argv' => ['page.php'], 'PHP_SELF' => 'page.php', 'REQUEST_TIME' => 1, 'HTTP_PROXY' => 'http://proxy.example/', 'SERVER_ADDR' => '192.0.2.2', 'SERVER_PORT' => '8080'];
        $accepted = array_merge(self::KEYS, ['server.request-scheme', 'header.protocol']);
        foreach ([[], $commandLine, ['REMOTE_ADDR' => '192.0.2.1'], ['HTTPS' => 'on']] as $server) {
            $flowData = self::flowData($accepted, $server);
            $all = $flowData->evidence->getAllIncludingUnaccepted();
            foreach ($accepted as $key) {
                $this->assertArrayNotHasKey($key, $all);
            }
        }

        // Any one value of a request, or any one header, is enough.
        $values = [
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/page', 'SERVER_PROTOCOL' => 'HTTP/1.1',
            'GATEWAY_INTERFACE' => 'CGI/1.1', 'HTTP_HOST' => 'site.example',
        ];
        foreach ($values as $name => $value) {
            $flowData = self::flowData($accepted, $commandLine + [$name => $value]);
            $all = $flowData->evidence->getAllIncludingUnaccepted();
            $this->assertSame('http', $all['server.request-scheme'] ?? null, $name);
            $this->assertSame('http', $all['header.protocol'] ?? null, $name);
        }
    }
}
