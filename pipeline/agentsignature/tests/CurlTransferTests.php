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

namespace fiftyone\pipeline\agentsignature\tests;

use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

/**
 * The client the element makes for itself, against an HTTPS server this
 * test starts on 127.0.0.1 with a certificate it makes for localhost: a
 * response read, a connection refused, plain HTTP refused, an untrusted
 * certificate refused, a redirect not followed, the size cap with and
 * without a Content-Length, and the time limit.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
class CurlTransferTests extends TestCase
{
    /** @var null|resource */
    private static $server = null;

    /** @var array<int, resource> */
    private static array $pipes = [];

    private static string $folder = '';

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('curl_init')) {
            return;
        }
        self::$folder = sys_get_temp_dir() . '/agent-signature-tls-' . bin2hex(random_bytes(6));
        mkdir(self::$folder);
        $config = self::$folder . '/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name = name\n[name]\n" .
            "[extensions]\nsubjectAltName = DNS:localhost, IP:127.0.0.1\n" .
            "basicConstraints = critical, CA:TRUE\nkeyUsage = digitalSignature, keyCertSign\n" .
            "extendedKeyUsage = serverAuth\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'extensions'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        $certificate = openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX));
        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $config]);
        file_put_contents(self::$folder . '/ca.pem', $pem);
        file_put_contents(self::$folder . '/server.pem', $pem . $keyPem);

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/scripts/tls-server.php', self::$folder . '/server.pem'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            self::$pipes
        );
        if (!is_resource($process)) {
            return;
        }
        self::$server = $process;
        self::$port = (int) fgets(self::$pipes[1]);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        foreach (['ca.pem', 'server.pem', 'openssl.cnf'] as $file) {
            if (is_file(self::$folder . '/' . $file)) {
                unlink(self::$folder . '/' . $file);
            }
        }
        if (self::$folder !== '' && is_dir(self::$folder)) {
            rmdir(self::$folder);
        }
    }

    protected function setUp(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('The curl extension is not loaded.');
        }
        $this->assertGreaterThan(0, self::$port, 'The HTTPS server did not start.');
    }

    public function testAResponseIsRead(): void
    {
        $response = self::fetch('/ok');

        $this->assertNull($response->error);
        $this->assertSame(200, $response->status);
        $this->assertSame('{"keys":[]}', $response->body);
        $this->assertSame('application/json', $response->mediaType());
    }

    public function testARefusedConnectionGivesNoResponse(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $closed = (int) substr($name, (int) strrpos($name, ':') + 1);

        $response = self::wait((new CurlHttpClient(self::$folder . '/ca.pem'))
            ->start('https://localhost:' . $closed . '/ok', [], 1000, 2000));

        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
    }

    public function testPlainHttpIsRefusedBeforeAnyConnection(): void
    {
        // A plain listener that never answers, so a request sent to it
        // would wait for its whole time limit.
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($listener, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $response = self::wait((new CurlHttpClient(self::$folder . '/ca.pem'))
            ->start('http://127.0.0.1:' . $port . '/ok', [], 1000, 2000));
        fclose($listener);

        $this->assertSame(0, $response->status);
        $this->assertStringContainsStringIgnoringCase('protocol', (string) $response->error);
    }

    public function testACertificateThatIsNotTrustedIsRefused(): void
    {
        $response = self::wait((new CurlHttpClient())
            ->start('https://localhost:' . self::$port . '/ok', [], 1000, 2000));

        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
    }

    public function testARedirectIsNotFollowed(): void
    {
        $response = self::fetch('/redirect');

        $this->assertSame(302, $response->status);
        $this->assertSame('https://localhost:' . self::$port . '/redirect', $response->url);
    }

    public function testABodyLongerThanTheLimitIsNotRead(): void
    {
        $response = self::fetch('/big', 100000);

        $this->assertSame(200, $response->status);
        $this->assertNull($response->body);
    }

    public function testAContentLengthOverTheLimitIsNotRead(): void
    {
        $response = self::fetch('/big-length', 100000);

        $this->assertNull($response->body);
    }

    public function testABodyWithinTheLimitIsRead(): void
    {
        $response = self::fetch('/big', 400000);

        $this->assertSame(300000, strlen((string) $response->body));
    }

    public function testARequestLongerThanItsTimeLimitFails(): void
    {
        $started = hrtime(true);
        $transfer = (new CurlHttpClient(self::$folder . '/ca.pem'))
            ->start('https://localhost:' . self::$port . '/slow', [], 1000, 300);

        $this->assertNull($transfer->wait(50));
        $response = self::wait($transfer);
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
        $this->assertLessThan(1.4, $seconds);
    }

    private static function fetch(string $path, int $maxBytes = 1000): HttpResponse
    {
        return self::wait((new CurlHttpClient(self::$folder . '/ca.pem'))
            ->start('https://localhost:' . self::$port . $path, ['Accept' => 'application/json'], $maxBytes, 5000));
    }

    private static function wait(\fiftyone\pipeline\agentsignature\Http\HttpTransfer $transfer): HttpResponse
    {
        $response = $transfer->wait(10000);
        if ($response === null) {
            self::fail('The request did not finish.');
        }

        return $response;
    }
}
