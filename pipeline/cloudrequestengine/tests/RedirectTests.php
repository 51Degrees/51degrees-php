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
use fiftyone\pipeline\cloudrequestengine\CloudRequestException;
use fiftyone\pipeline\cloudrequestengine\Constants;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\tests\PhpMessage;
use PHPUnit\Framework\TestCase;

/**
 * No call to the cloud service follows a redirect, whatever credential it
 * carries. A stand-in answers each call with 302 or 307 and a Location on a
 * second stand-in's port, and nothing reaches the second port. The redirect
 * is a failure whose message names the endpoint and the status, and shows
 * no credential.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/cloud-request-engine.md#http-requests
 */
class RedirectTests extends TestCase
{
    private const LICENSE = 'LICENSE-KEY-0123456789ABCDEF';

    private const RESOURCE = 'RESOURCE-KEY-0123456789';

    private string $folder = '';

    /** @var array{process: resource, url: string, router: string} */
    private array $second;

    /** The file the second stand-in adds each request it gets to. */
    private string $reached = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
            'cre-redirect-tests-' . bin2hex(random_bytes(8));
        mkdir($this->folder);
        $this->reached = $this->folder . DIRECTORY_SEPARATOR . 'reached.log';
        $this->second = self::serve($this->folder, 'second', '<?php
file_put_contents(' . var_export($this->reached, true) . ', $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND);
header("Content-Type: application/json");
echo "{}";
');
    }

    protected function tearDown(): void
    {
        self::stop($this->second);
        foreach (glob($this->folder . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            PhpMessage::take(static fn () => unlink($file));
        }
        PhpMessage::take(fn () => rmdir($this->folder));
    }

    /**
     * A stand-in that answers every request with the status given and a
     * Location on the second stand-in's port.
     *
     * @return array{process: resource, url: string, router: string}
     */
    private function redirecting(int $status): array
    {
        return self::serve($this->folder, 'first' . $status, '<?php
http_response_code(' . $status . ');
header("Location: ' . rtrim($this->second['url'], '/') . '" . $_SERVER["REQUEST_URI"]);
');
    }

    /**
     * The calls the Cloud Request Engine makes, with each credential, as
     * the method, the path under the API base, and the form body.
     *
     * @return array<string, array{0: string, 1: string, 2: null|string}>
     */
    private static function calls(): array
    {
        $both = http_build_query(['resource' => self::RESOURCE, 'license' => self::LICENSE]);

        return [
            'the JSON call with a Resource Key' => ['POST', self::RESOURCE . '.json?', 'resource=' . self::RESOURCE],
            'the JSON call with both keys' => ['POST', self::RESOURCE . '.json?', $both],
            'the JSON call with a License Key' => ['POST', Constants::LICENSE_DATA_PATH, 'license=' . self::LICENSE],
            'the JSON call with no key' => ['POST', 'json', ''],
            'accessibleProperties with a Resource Key' => ['GET', 'accessibleProperties?resource=' . self::RESOURCE, null],
            'accessibleProperties with a License Key' => ['POST', 'accessibleProperties', $both],
            'evidencekeys' => ['GET', 'evidencekeys', null],
        ];
    }

    private function assertRedirectFailure(CloudRequestException $e, int $status, string $name): void
    {
        $this->assertSame($status, $e->httpStatusCode, $name);
        $this->assertStringContainsString((string) $status, $e->getMessage(), $name);
        $this->assertStringContainsString('redirect', $e->getMessage(), $name);
        $this->assertStringNotContainsString(self::LICENSE, $e->getMessage(), $name);
        $this->assertStringNotContainsString(substr(self::LICENSE, -4), $e->getMessage(), $name);
        $this->assertStringNotContainsString(self::RESOURCE, $e->getMessage(), $name);
        $this->assertSame([], $e->responseHeaders, $name);
    }

    public function testNoCallFollowsARedirect(): void
    {
        foreach ([302, 307] as $status) {
            $first = $this->redirecting($status);
            try {
                foreach (self::calls() as $name => [$method, $path, $body]) {
                    $url = $first['url'] . 'api/v4/' . $path;
                    try {
                        (new HttpClient())->makeCloudRequest($method, $url, $body, null);
                        $this->fail("$status $name was answered.");
                    } catch (CloudRequestException $e) {
                        $this->assertRedirectFailure($e, $status, "$status $name");
                        $endpoint = (string) preg_replace(
                            '~[^/]+\.json$~',
                            Constants::RESOURCE_KEY_IN_ENDPOINT . '.json',
                            (string) strtok($url, '?')
                        );
                        $this->assertStringContainsString($endpoint, $e->getMessage(), "$status $name");
                    }
                }
            } finally {
                self::stop($first);
            }
            $this->assertFileDoesNotExist($this->reached, (string) $status);
        }
    }

    /**
     * Where curl is not there, the request is made with PHP's own streams,
     * which follow no redirect either.
     */
    public function testTheStreamFallbackFollowsNoRedirect(): void
    {
        $streams = new \ReflectionMethod(HttpClient::class, 'requestWithStreams');
        if (PHP_VERSION_ID < 80100) {
            $streams->setAccessible(true);
        }
        foreach ([302, 307] as $status) {
            $first = $this->redirecting($status);
            try {
                foreach (self::calls() as $name => [$method, $path, $body]) {
                    try {
                        $streams->invoke(new HttpClient(), $method, $first['url'] . 'api/v4/' . $path, $body, '');
                        $this->fail("$status $name was answered.");
                    } catch (CloudRequestException $e) {
                        $this->assertRedirectFailure($e, $status, "$status $name");
                    }
                }
            } finally {
                self::stop($first);
            }
            $this->assertFileDoesNotExist($this->reached, (string) $status);
        }
    }

    /**
     * A POST made with PHP's own streams names the Content-Type of its form
     * body, the one curl sends, so PHP raises no notice for it.
     */
    public function testTheStreamFallbackSendsTheContentTypeCurlSends(): void
    {
        $echo = self::serve($this->folder, 'echo', '<?php
header("Content-Type: application/json");
echo json_encode(["contentType" => $_SERVER["CONTENT_TYPE"] ?? null]);
');
        try {
            $url = $echo['url'] . 'api/v4/' . self::RESOURCE . '.json';
            $body = 'resource=' . self::RESOURCE;
            $viaCurl = (new HttpClient())->makeCloudRequest('POST', $url, $body, null);
            $streams = new \ReflectionMethod(HttpClient::class, 'requestWithStreams');
            if (PHP_VERSION_ID < 80100) {
                $streams->setAccessible(true);
            }
            error_clear_last();
            $viaStreams = $streams->invoke(new HttpClient(), 'POST', $url, $body, '');
            $this->assertNull(error_get_last());
        } finally {
            self::stop($echo);
        }
        $this->assertSame(
            'application/x-www-form-urlencoded',
            json_decode($viaCurl, true)['contentType']
        );
        $this->assertSame($viaCurl, $viaStreams);
    }

    /**
     * The Cloud Request Engine's discovery calls and its JSON call each
     * fail on a redirect, and the Flow Data's error shows no credential.
     */
    public function testTheEngineFailsARedirectedCallWithoutTheCredential(): void
    {
        foreach ([302, 307] as $status) {
            $first = $this->redirecting($status);
            try {
                $engine = PhpMessage::take(static fn () => new CloudRequestEngine([
                    'resourceKey' => self::RESOURCE,
                    'licenseKey' => self::LICENSE,
                    'requestedProperties' => 'derived.HumanConfidence',
                    'cloudEndPoint' => $first['url'] . 'api/v4/',
                ]), $warning, E_USER_WARNING);
                $pipeline = (new PipelineBuilder([
                    'addJavaScriptBuilder' => false,
                    'useSetHeaderProperties' => false,
                    'suppressProcessExceptions' => true,
                ]))->add($engine)->build();
                $flowData = $pipeline->createFlowData();
                $flowData->evidence->set('header.user-agent', 'agent');
                PhpMessage::take(static fn () => $flowData->process(), $processWarning, E_USER_WARNING);

                $this->assertNotSame([], $flowData->errors, (string) $status);
                foreach ($flowData->errors as $error) {
                    foreach ([self::LICENSE, substr(self::LICENSE, -4)] as $secret) {
                        $this->assertStringNotContainsString($secret, $error->getMessage(), (string) $status);
                    }
                    $this->assertStringContainsString((string) $status, $error->getMessage(), (string) $status);
                }
                foreach ([$warning, $processWarning] as $message) {
                    $this->assertStringNotContainsString(self::LICENSE, (string) $message, (string) $status);
                }
            } finally {
                self::stop($first);
            }
            $this->assertFileDoesNotExist($this->reached, (string) $status);
        }
    }

    /**
     * Serves a router script with PHP's built-in server on a free port.
     *
     * @return array{process: resource, url: string, router: string}
     */
    private static function serve(string $folder, string $name, string $script): array
    {
        $router = $folder . DIRECTORY_SEPARATOR . $name . '.php';
        file_put_contents($router, $script);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::fail('No free port: ' . $errstr);
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);

        $out = $router . '.out';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['pipe', 'r'], 1 => ['file', $out, 'a'], 2 => ['file', $out, 'a']],
            $pipes
        );
        if (!is_resource($process)) {
            self::fail('The stand-in could not be started.');
        }
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $connection = PhpMessage::take(static function () use ($port) {
                return fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            });
            if ($connection !== false) {
                fclose($connection);

                return ['process' => $process, 'url' => 'http://127.0.0.1:' . $port . '/', 'router' => $router];
            }
            usleep(100000);
        }
        self::fail('The stand-in did not start.');
    }

    /**
     * @param array{process: resource, url: string, router: string} $server
     */
    private static function stop(array $server): void
    {
        proc_terminate($server['process']);
        proc_close($server['process']);
    }
}
