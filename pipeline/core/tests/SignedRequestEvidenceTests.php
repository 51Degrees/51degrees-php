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

namespace fiftyone\pipeline\core\tests;

use fiftyone\pipeline\core\Evidence;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\HttpRequest;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\tests\classes\ListedEvidenceElement;
use fiftyone\pipeline\tests\PhpMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Evidence that the check of a signed request reads. The requests are
 * sent as raw lines to PHP's built-in web server, so the header lines and
 * the request target are those PHP gives.
 */
class SignedRequestEvidenceTests extends TestCase
{
    private const SERVER_START_SECONDS = 30;
    private const SERVER_TRY_MICROSECONDS = 100000;

    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, strrpos($name, ':') + 1);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'web-evidence');
        $server = proc_open(
            [
                PHP_BINARY,
                '-d',
                'display_errors=0',
                '-S',
                '127.0.0.1:' . self::$port,
                'web-evidence.php'
            ],
            [0 => ['pipe', 'r'], 1 => ['file', self::$log, 'w'], 2 => ['file', self::$log, 'a']],
            $pipes,
            __DIR__ . '/scripts'
        );
        self::assertIsResource($server);
        fclose($pipes[0]);
        self::$server = $server;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        unlink(self::$log);
    }

    /**
     * Sends the lines of a request and gives the Evidence it had.
     *
     * @param array<string> $lines
     * @return array<string, string>
     */
    private static function send(array $lines): array
    {
        $deadline = microtime(true) + self::SERVER_START_SECONDS;
        do {
            $stream = PhpMessage::take(static function () {
                return stream_socket_client('tcp://127.0.0.1:' . self::$port);
            });
            if ($stream === false) {
                usleep(self::SERVER_TRY_MICROSECONDS);
            }
        } while ($stream === false && microtime(true) < $deadline);
        self::assertIsResource($stream, 'The server did not start.');
        stream_set_timeout($stream, self::SERVER_START_SECONDS);
        fwrite($stream, implode("\r\n", $lines) . "\r\nConnection: close\r\n\r\n");
        $response = (string) stream_get_contents($stream);
        fclose($stream);
        $body = explode("\r\n\r\n", $response, 2)[1] ?? '';
        $evidence = json_decode($body, true);
        self::assertIsArray($evidence, $response . file_get_contents(self::$log));

        return $evidence;
    }

    /**
     * The Evidence of a request described by $server.
     *
     * @param array<string, string> $server
     */
    private static function flowData(array $server): FlowData
    {
        $flowData = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
        ]))
            ->add(new ListedEvidenceElement(['header.host', 'header.signature', 'header.signature-input']))
            ->build()
            ->createFlowData();
        $flowData->evidence->setFromWebRequest($server, [], []);

        return $flowData;
    }

    /**
     * @return array<string, array{array<string>, string}>
     */
    public static function provider_lines(): array
    {
        return [
            'two lines' => [['a=1', 'b=2'], 'a=1, b=2'],
            'empty first' => [['', 'a=1'], ', a=1'],
            'empty middle' => [['a=1', '', 'b=2'], 'a=1, , b=2'],
            'empty last' => [['a=1', ''], 'a=1, '],
            'one line' => [['a=1'], 'a=1'],
        ];
    }

    /**
     * Every line of a signature header is in its Evidence, in the order
     * sent and joined with a comma and a space, as RFC 9110 section 5.2
     * combines them. An empty line keeps its comma.
     *
     * @dataProvider provider_lines
     * @param array<string> $lines
     */
    #[DataProvider('provider_lines')]
    public function testEveryLineOfASignatureHeaderIsJoined(array $lines, string $expected): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped("PHP's built-in server joins the lines from PHP 8.2.");
        }
        foreach (['Signature', 'Signature-Input', 'Signature-Agent'] as $name) {
            $request = ['GET / HTTP/1.1', 'Host: example.com'];
            foreach ($lines as $line) {
                $request[] = $name . ': ' . $line;
            }

            $this->assertSame($expected, self::send($request)['header.' . strtolower($name)] ?? null, $name);
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function provider_absoluteTargets(): array
    {
        return [
            'the same host' => ['http://target.example/a?b', 'target.example', 'target.example'],
            'a different host' => ['http://target.example/a?b', 'other.example', 'target.example'],
            'a different host and a port' => ['http://target.example:8080/a?b', 'other.example', 'target.example:8080'],
            'the default port' => ['http://target.example:80/a?b', 'other.example', 'target.example:80'],
            'the same host and port' => ['http://target.example:8080/a?b', 'target.example:8080', 'target.example:8080'],
            'an empty host' => ['http://target.example/a?b', '', 'target.example'],
        ];
    }

    /**
     * Where the request target is in absolute form, its authority is the
     * host Evidence, whatever the Host header says, with the port as sent.
     *
     * @dataProvider provider_absoluteTargets
     */
    #[DataProvider('provider_absoluteTargets')]
    public function testTheAuthorityOfAnAbsoluteTargetIsTheHost(string $target, string $host, string $expected): void
    {
        $evidence = self::send(["GET $target HTTP/1.1", "Host: $host"]);

        $this->assertSame($expected, $evidence['header.host'] ?? null);
        $this->assertSame('/a', $evidence['server.request-path'] ?? null);
    }

    /**
     * The web request's own view has the same host, any user information in
     * the target is left out, and a target with no path ends at its query.
     */
    public function testTheWebRequestHasTheAuthorityOfTheTarget(): void
    {
        foreach ([
            'HTTPS://user@Example.com:8443/a%20b/c%2F?q=%2F' => 'Example.com:8443',
            'http://[2001:db8::1]:8080?x=1' => '[2001:db8::1]:8080',
            'http://user:pass@target.example/a' => 'target.example',
            'http://a@b@target.example:8080/a' => 'target.example:8080',
            'http://@target.example/a@b' => 'target.example',
            'http://target.example?a@b' => 'target.example',
            'http://target.example#a@b/c' => 'target.example',
        ] as $target => $expected) {
            $flowData = self::flowData([
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => $target,
                'HTTP_HOST' => 'other.example',
            ]);

            $this->assertSame($expected, $flowData->evidence->get('header.host'));
            $request = $flowData->evidence->get(Evidence::HTTP_REQUEST_KEY);
            $this->assertInstanceOf(HttpRequest::class, $request);
            $this->assertSame($expected, $request->getHeaders()['host'] ?? null);
        }
    }

    /**
     * An ordinary request has the Evidence its lines give and no more, with
     * the host as the Host header was sent.
     */
    public function testAnOrdinaryRequestHasItsEvidenceAsSent(): void
    {
        foreach (['example.com', 'example.com:80', 'Example.com:8080'] as $host) {
            $evidence = self::send([
                'GET /a?u=http://target.example/ HTTP/1.1',
                'Host: ' . $host,
                'X-Forwarded-Host: proxy.example',
                'Accept: text/html',
                'Signature: a=1',
            ]);

            $expected = [
                'header.host' => $host,
                'header.x-forwarded-host' => 'proxy.example',
                'header.accept' => 'text/html',
                'header.signature' => 'a=1',
                'header.connection' => 'close',
                'header.protocol' => 'http',
                'query.u' => 'http://target.example/',
                'server.client-ip' => '127.0.0.1',
                'server.request-method' => 'GET',
                'server.request-path' => '/a',
                'server.request-query' => 'u=http://target.example/',
            ];
            ksort($expected);
            ksort($evidence);
            $this->assertSame($expected, $evidence);
        }
    }

    /**
     * Without a Host header or a target in absolute form there is no host.
     */
    public function testNoHostWithoutOne(): void
    {
        foreach (['/a', '*', ''] as $target) {
            $flowData = self::flowData(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $target]);

            $this->assertArrayNotHasKey('header.host', $flowData->evidence->getAllIncludingUnaccepted());
        }
    }

    /**
     * An http or https target in absolute form that names no host gives the
     * request none, whatever the Host header says.
     */
    public function testNoHostWhereAnAbsoluteTargetNamesNone(): void
    {
        foreach ([
            'http://user@/a',
            'http://user:pass@/a',
            'http://user@',
            'http://user@:8080/a',
            'http://:8080/a',
            'http:///a',
            'http://?a@b',
            'HTTPS://user@/a',
            'http:',
            'http:a',
            'http:a/b',
            'http:/a',
            'HTTPS:/a?b',
        ] as $target) {
            $flowData = self::flowData([
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => $target,
                'HTTP_HOST' => 'other.example',
            ]);

            $this->assertArrayNotHasKey('header.host', $flowData->evidence->getAllIncludingUnaccepted(), $target);
            $request = $flowData->evidence->get(Evidence::HTTP_REQUEST_KEY);
            $this->assertInstanceOf(HttpRequest::class, $request);
            $this->assertArrayNotHasKey('host', $request->getHeaders(), $target);
        }
    }

    /**
     * Only the request target decides whether the request has a host. The
     * scheme that the server, a proxy in front, or the Referer header gives
     * has no part in it.
     */
    public function testTheSchemeOfTheServerOrAProxyDecidesNoHost(): void
    {
        foreach (['/a?b' => 'other.example', '//a' => 'other.example', 'http:/a' => null] as $target => $expected) {
            foreach ([['http', []], ['https', []], ['http', ['HTTP_REFERER' => 'https://page.example/']]] as [$scheme, $referer]) {
                $flowData = self::flowData([
                    'REQUEST_METHOD' => 'GET',
                    'REQUEST_URI' => $target,
                    'HTTP_HOST' => 'other.example',
                    'HTTP_X_FORWARDED_PROTO' => $scheme,
                    'HTTPS' => $scheme === 'https' ? 'on' : 'off',
                    'REQUEST_SCHEME' => $scheme,
                ] + $referer);
                $row = $scheme . ' and ' . $target . ($referer === [] ? '' : ' with the Referer ' . $referer['HTTP_REFERER']);

                $evidence = $flowData->evidence->getAllIncludingUnaccepted();
                $this->assertSame($expected, $evidence['header.host'] ?? null, $row);
                $request = $flowData->evidence->get(Evidence::HTTP_REQUEST_KEY);
                $this->assertInstanceOf(HttpRequest::class, $request);
                $this->assertSame($expected, $request->getHeaders()['host'] ?? null, $row);
            }
        }
    }

    /**
     * The host of each of these requests is the one in the Host header.
     */
    public function testTheHostHeaderGivesTheHost(): void
    {
        foreach (['file:///a', 'file://user@/a'] as $target) {
            $flowData = self::flowData([
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => $target,
                'HTTP_HOST' => 'other.example',
            ]);

            $this->assertSame('other.example', $flowData->evidence->get('header.host'), $target);
            $request = $flowData->evidence->get(Evidence::HTTP_REQUEST_KEY);
            $this->assertInstanceOf(HttpRequest::class, $request);
            $this->assertSame('other.example', $request->getHeaders()['host'] ?? null, $target);
        }
    }
}
