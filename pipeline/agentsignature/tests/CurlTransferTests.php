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

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\Keys\FetchRequest;
use fiftyone\pipeline\agentsignature\Keys\PendingFetch;
use PHPUnit\Framework\TestCase;

/**
 * The client the element makes for itself, against an HTTPS server this
 * test starts on 127.0.0.1 with a certificate it makes for localhost and
 * directory.example: a
 * response read, a connection refused, plain HTTP refused, an untrusted
 * certificate refused, a redirect not followed, the size cap with and
 * without a Content-Length, the time limit, and the addresses it connects
 * to. Most tests reach the server through a client whose lookup gives
 * 8.8.8.8 for directory.example and which connects to 127.0.0.1 for it.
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
        require_once __DIR__ . '/classes/ElapsedTime.php';
        if (!function_exists('curl_init')) {
            return;
        }
        self::$folder = sys_get_temp_dir() . '/agent-signature-tls-' . bin2hex(random_bytes(6));
        mkdir(self::$folder);
        $config = self::$folder . '/openssl.cnf';
        // PHP before 8.4 refuses to make any key, an EC key included, where
        // the configuration gives fewer than 384 bits, so default_bits is
        // set though the key is EC.
        file_put_contents($config, "[req]\ndefault_bits = 2048\ndistinguished_name = name\n[name]\n" .
            "[extensions]\nsubjectAltName = DNS:localhost, DNS:directory.example, IP:127.0.0.1\n" .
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

        $response = self::wait(self::client(self::$folder . '/ca.pem')
            ->start('https://directory.example:' . $closed . '/ok', [], 1000, 2000));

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

        $response = self::wait(self::client(self::$folder . '/ca.pem')
            ->start('http://127.0.0.1:' . $port . '/ok', [], 1000, 2000));
        fclose($listener);

        $this->assertSame(0, $response->status);
        $this->assertStringContainsStringIgnoringCase('protocol', (string) $response->error);
    }

    public function testACertificateThatIsNotTrustedIsRefused(): void
    {
        $response = self::wait(self::client(null)
            ->start('https://directory.example:' . self::$port . '/ok', [], 1000, 2000));

        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
    }

    public function testARedirectIsNotFollowed(): void
    {
        $response = self::fetch('/redirect');

        $this->assertSame(302, $response->status);
        $this->assertSame('https://directory.example:' . self::$port . '/redirect', $response->url);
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
        $transfer = self::client(self::$folder . '/ca.pem')
            ->start('https://directory.example:' . self::$port . '/slow', [], 1000, 300);

        $this->assertNull($transfer->wait(50));
        $response = self::wait($transfer);
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
        $this->assertLessThan(1.4, $seconds);
    }

    /**
     * A request left alone for longer than its time limit is read by the next
     * wait, as it was waited on for less than the limit. One wait with no
     * time leaves it before the end of the TLS handshake.
     */
    public function testAPauseLongerThanTheTimeLimitDoesNotEndTheRequest(): void
    {
        $transfer = self::client(self::$folder . '/ca.pem')
            ->start('https://directory.example:' . self::$port . '/ok', [], 1000, 1500);

        $this->assertNull($transfer->wait(0));
        usleep(1700000);

        $this->assertSame(200, self::wait($transfer)->status);
    }

    /**
     * A registry as long as the default limit allows is read by waits that
     * have no time, after a host name lookup and an address that refuses the
     * connection. Each pause uses a whole part of the time limit, so the read
     * fails where it needs more waits than there are parts.
     */
    public function testARequestIsReadByWaitsWithNoTime(): void
    {
        $this->requireARefusedAddress();
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            null,
            static fn (string $address): string => $address === '8.8.8.8' ? '::1' : '127.0.0.1',
            [PHP_BINARY, '-r', 'echo json_encode(["8.8.8.8", "1.1.1.1"]);', '--'],
            true
        );
        $read = (static fn (): \Generator => yield new FetchRequest('https://directory.example:' . self::$port . '/largest', 'text/plain'))();
        $fetch = new PendingFetch(
            $read,
            $client,
            'test',
            Constants::DEFAULT_MAX_RESPONSE_BYTES,
            5000,
            static fn (string $reason): HttpResponse => HttpResponse::failed('', $reason),
            true,
            true
        );
        while (!$fetch->wait(0)) {
            // The pause lets the server answer, so each wait has a step to take.
            usleep(intdiv(5000000, PendingFetch::PARTS));
        }
        $response = $fetch->result();

        $this->assertInstanceOf(HttpResponse::class, $response);
        $this->assertNull($response->error);
        $this->assertSame(200, $response->status);
        $this->assertSame(Constants::DEFAULT_MAX_RESPONSE_BYTES, strlen((string) $response->body));
    }

    /**
     * The same for a pause while the host name is looked up.
     */
    public function testAPauseLongerThanTheTimeLimitDoesNotEndTheLookup(): void
    {
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            null,
            static fn (string $address): string => '127.0.0.1',
            [PHP_BINARY, '-r', 'usleep(100000); echo json_encode(["8.8.8.8"]);', '--'],
            true
        );
        $transfer = $client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 1500);

        $this->assertNull($transfer->wait(0));
        usleep(1700000);

        $this->assertSame(200, self::wait($transfer)->status);
    }

    /**
     * A connection the server closes with no answer is a failure, and the
     * request isn't made again.
     */
    public function testAConnectionTheServerClosedIsAFailureWithOneRequest(): void
    {
        $transfer = self::client(self::$folder . '/ca.pem')
            ->start('https://directory.example:' . self::$port . '/closes', [], 1000, 5000);
        $transfer->wait(100);
        usleep(300000);
        $response = self::wait($transfer);

        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
        $this->assertSame('1', self::fetch('/closed')->body);
    }

    public function testTheNameLookupCountsAgainstTheTimeLimit(): void
    {
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            static function (string $host): array {
                usleep(600000);

                return ['8.8.8.8'];
            },
            static fn (string $address): string => '127.0.0.1'
        );

        $started = hrtime(true);
        $response = self::wait($client->start('https://directory.example:' . self::$port . '/slow', [], 1000, 1200));
        $seconds = (hrtime(true) - $started) / 1e9;

        // The 0.6 s lookup counts against the 1.2 s limit, so the fetch ends
        // at about 1.2 s, well before the 1.8 s the two make.
        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
        $this->assertLessThan(1.5, $seconds);
    }

    public function testALookupLongerThanTheTimeLimitMakesNoRequest(): void
    {
        $connects = 0;
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            static function (string $host): array {
                usleep(200000);

                return ['8.8.8.8'];
            },
            static function (string $address) use (&$connects): string {
                $connects++;

                return '127.0.0.1';
            }
        );

        $response = self::wait($client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 100));

        $this->assertSame(CurlHttpClient::LOOKUP_TOO_LONG, $response->error);
        $this->assertSame(0, $connects);
    }

    private static function fetch(string $path, int $maxBytes = 1000): HttpResponse
    {
        return self::wait(self::client(self::$folder . '/ca.pem')
            ->start('https://directory.example:' . self::$port . $path, ['Accept' => 'application/json'], $maxBytes, 5000));
    }

    public function testTheElementsClientDoesNotConnectToLocalhost(): void
    {
        $response = self::wait((new CurlHttpClient(self::$folder . '/ca.pem'))
            ->start('https://localhost:' . self::$port . '/ok', [], 1000, 2000));

        $this->assertSame(0, $response->status);
        $this->assertSame(CurlHttpClient::REFUSED_ADDRESS, $response->error);
    }

    public function testANameUnderLocalhostIsRefusedWithNoLookup(): void
    {
        $lookups = 0;
        $client = new CurlHttpClient(self::$folder . '/ca.pem', static function () use (&$lookups): array {
            $lookups++;

            return ['8.8.8.8'];
        });

        foreach (['localhost', 'LOCALHOST', 'localhost.', 'keys.localhost'] as $host) {
            $response = self::wait($client->start('https://' . $host . ':' . self::$port . '/ok', [], 1000, 2000));
            $this->assertSame(CurlHttpClient::REFUSED_ADDRESS, $response->error, $host);
        }
        $this->assertSame(0, $lookups);
    }

    public function testANameWithNoAddressGivesItsOwnReason(): void
    {
        $client = new CurlHttpClient(self::$folder . '/ca.pem', static fn (string $host): array => []);

        $response = self::wait($client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 2000));

        $this->assertSame(0, $response->status);
        $this->assertSame(CurlHttpClient::NO_ADDRESS, $response->error);
    }

    public function testAnAddressThatCannotBeReadIsRefused(): void
    {
        $lookups = 0;
        $client = new CurlHttpClient(self::$folder . '/ca.pem', static function () use (&$lookups): array {
            $lookups++;

            return ['8.8.8.8'];
        });

        $response = self::wait($client->start('https:/127.0.0.1:' . self::$port . '/ok', [], 1000, 2000));

        $this->assertSame(CurlHttpClient::REFUSED_ADDRESS, $response->error);
        $this->assertSame(0, $lookups);
    }

    public function testTheNextCheckedAddressIsTriedWhereOneCannotBeReached(): void
    {
        $this->requireARefusedAddress();
        $connects = [];
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            static fn (string $host): array => ['10.0.0.1', '8.8.8.8', '1.1.1.1'],
            static function (string $address) use (&$connects): string {
                $connects[] = $address;

                // The server listens on 127.0.0.1 only, so ::1 refuses.
                return $address === '8.8.8.8' ? '::1' : '127.0.0.1';
            }
        );

        // On that runner this whole test, the probe included, took at most
        // 2,177 ms in 20 runs, so the fetch took less. The limit is more than
        // twice that.
        $response = self::wait($client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 5000));

        $this->assertSame(200, $response->status);
        $this->assertSame(['8.8.8.8', '1.1.1.1'], $connects);
    }

    /**
     * A refused address uses only the time it was waited on, so the next is
     * tried with what is left, however long the request was left before that.
     */
    public function testTheNextAddressIsTriedAfterAPauseLongerThanTheTimeLimit(): void
    {
        $this->requireARefusedAddress();
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            static fn (string $host): array => ['8.8.8.8', '1.1.1.1'],
            static fn (string $address): string => $address === '8.8.8.8' ? '::1' : '127.0.0.1'
        );

        // PHP reports a refusal on GitHub's Windows runner only after 2 s.
        $transfer = $client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 5000);
        usleep(5200000);

        $this->assertSame(200, self::wait($transfer)->status);
    }

    /**
     * Skips the test where ::1 does not refuse a connection to the server's
     * port, which stands for an address that cannot be reached.
     */
    private function requireARefusedAddress(): void
    {
        // A refused connection raises a warning, which this probe expects and
        // reads from $error instead. On GitHub's Windows runner with PHP 8.3,
        // PHP took 2,001 to 2,039 ms to report that [::1] refused, over 15
        // tries, so the probe waits up to 5 seconds.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $probe = stream_socket_client('tcp://[::1]:' . self::$port, $errno, $error, 5);
        } finally {
            restore_error_handler();
        }
        if ($probe !== false) {
            fclose($probe);
        }
        if ($probe !== false || stripos((string) $error, 'refused') === false) {
            $reason = '[::1]:' . self::$port . ' must refuse a connection here to stand for an address that cannot be reached, and it gave: ' . ($probe !== false ? 'a connection' : $error);
            // CI's runners refuse there, so in CI the test fails rather than
            // skipping where it doesn't.
            if (getenv('CI') !== false && getenv('CI') !== '') {
                $this->fail($reason);
            }
            $this->markTestSkipped($reason);
        }
    }

    public function testANameWithOnlyRefusedAddressesIsNotConnectedTo(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($listener, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $lookups = [];
        $connects = [];
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            static function (string $host) use (&$lookups): array {
                $lookups[] = $host;

                return ['127.0.0.1', '10.0.0.1', '::1', 'fd00::1', '0.1.2.3', '198.18.0.1',
                    '224.0.0.1', 'ff02::1', 'fec0::1', 'feff::1', '::ffff:127.0.0.1', '::a00:1', '64:ff9b::7f00:1',
                    '64:ff9b:1:7f00:0:100::', '2002:7f00:1::1', '192.0.2.1'];
            },
            static function (string $address) use (&$connects): string {
                $connects[] = $address;

                return '127.0.0.1';
            }
        );

        $response = self::wait($client->start('https://directory.example:' . $port . '/ok', [], 1000, 2000));
        $read = [$listener];
        $write = null;
        $except = null;
        $pending = stream_select($read, $write, $except, 0, 300000);
        fclose($listener);

        $this->assertSame(0, $response->status);
        $this->assertSame(CurlHttpClient::REFUSED_ADDRESS, $response->error);
        $this->assertSame(['directory.example'], $lookups);
        $this->assertSame([], $connects);
        $this->assertSame(0, $pending, 'A connection reached the listener.');
    }

    public function testOnlyACheckedAddressIsConnectedTo(): void
    {
        $lookups = 0;
        $connects = [];
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            static function (string $host) use (&$lookups): array {
                $lookups++;

                return ['127.0.0.1', '8.8.8.8', '1.1.1.1'];
            },
            static function (string $address) use (&$connects): string {
                $connects[] = $address;

                return '127.0.0.1';
            }
        );

        $response = self::wait($client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 5000));

        $this->assertSame(200, $response->status);
        $this->assertSame(1, $lookups);
        $this->assertSame(['8.8.8.8'], $connects);
    }

    public function testAnAddressWrittenAsAnIpAddressIsCheckedWithNoLookup(): void
    {
        $lookups = 0;
        $client = new CurlHttpClient(self::$folder . '/ca.pem', static function () use (&$lookups): array {
            $lookups++;

            return ['8.8.8.8'];
        });

        $response = self::wait($client->start('https://127.0.0.1:' . self::$port . '/ok', [], 1000, 2000));

        $this->assertSame(CurlHttpClient::REFUSED_ADDRESS, $response->error);
        $this->assertSame(0, $lookups);
    }

    public function testNoProxyFromTheEnvironmentIsUsed(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($listener, false);
        // Both spellings of the proxy name the listener, and no_proxy
        // names nothing, so curl would use the proxy for any host.
        $set = ['https_proxy' => 'http://' . $name, 'HTTPS_PROXY' => 'http://' . $name,
            'no_proxy' => '', 'NO_PROXY' => ''];
        $saved = [];
        foreach ($set as $variable => $value) {
            $saved[$variable] = getenv($variable);
            putenv($variable . '=' . $value);
        }
        try {
            $response = self::fetch('/ok');
        } finally {
            foreach ($saved as $variable => $value) {
                putenv($value === false ? $variable : $variable . '=' . $value);
            }
            fclose($listener);
        }

        $this->assertSame(200, $response->status);
    }

    /**
     * A client whose lookup gives a globally reachable address for
     * directory.example, and which connects to the local server for it.
     */
    private static function client(?string $caFile): CurlHttpClient
    {
        return new CurlHttpClient(
            $caFile,
            static fn (string $host): array => ['8.8.8.8'],
            static fn (string $address): string => '127.0.0.1'
        );
    }

    public function testASlowLookupHoldsTheRequestOnlyForTheTimeItWaits(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('This test asks whether the lookup process is running with kill, which Windows does not have.');
        }
        $pidFile = self::$folder . '/lookup-' . bin2hex(random_bytes(4)) . '.pid';
        putenv('_51DEGREES_TEST_LOOKUP_PID=' . $pidFile);
        try {
            $client = new CurlHttpClient(self::$folder . '/ca.pem', null, null, [PHP_BINARY, __DIR__ . '/scripts/slow-lookup.php'], true);
            $started = hrtime(true);
            $transfer = $client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 1500);

            $this->assertNull($transfer->wait(300));
            $this->assertLessThan(0.8, (hrtime(true) - $started) / 1e9, 'The request waited past the time it gave.');
            $pid = self::pidIn($pidFile);
            $this->assertTrue(self::isRunning($pid), 'The lookup process did not start.');

            $response = $transfer->wait(5000);
        } finally {
            putenv('_51DEGREES_TEST_LOOKUP_PID');
            if (is_file($pidFile)) {
                unlink($pidFile);
            }
        }

        $this->assertNotNull($response);
        $this->assertSame(CurlHttpClient::LOOKUP_TOO_LONG, $response->error);
        $this->assertLessThan(2.5, (hrtime(true) - $started) / 1e9);
        $this->assertFalse(self::isRunning($pid), 'The lookup process is still running past the time limit.');
    }

    public function testALookupNoLongerWaitedOnIsStopped(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('This test asks whether the lookup process is running with kill, which Windows does not have.');
        }
        $pidFile = self::$folder . '/lookup-' . bin2hex(random_bytes(4)) . '.pid';
        putenv('_51DEGREES_TEST_LOOKUP_PID=' . $pidFile);
        try {
            $client = new CurlHttpClient(self::$folder . '/ca.pem', null, null, [PHP_BINARY, __DIR__ . '/scripts/slow-lookup.php'], true);
            $transfer = $client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 5000);
            $this->assertNull($transfer->wait(100));
            $pid = self::pidIn($pidFile);
            $this->assertTrue(self::isRunning($pid), 'The lookup process did not start.');
        } finally {
            putenv('_51DEGREES_TEST_LOOKUP_PID');
            if (is_file($pidFile)) {
                unlink($pidFile);
            }
        }

        unset($transfer);

        $this->assertFalse(self::isRunning($pid), 'The lookup process is still running after the request dropped it.');
    }

    public function testAFetchDroppedHalfwayClosesItsConnection(): void
    {
        $addresses = [
            'looked up on the request' => new CurlHttpClient(
                self::$folder . '/ca.pem',
                static fn (string $host): array => ['8.8.8.8'],
                static fn (string $address): string => '127.0.0.1'
            ),
            'looked up in a process' => new CurlHttpClient(
                self::$folder . '/ca.pem',
                null,
                static fn (string $address): string => '127.0.0.1',
                [PHP_BINARY, __DIR__ . '/scripts/fixed-lookup.php'],
                true
            ),
        ];
        $collects = gc_enabled();
        // The connection must not wait for PHP to collect its cycles.
        gc_disable();
        try {
            foreach ($addresses as $lookup => $client) {
                foreach (['abandoned', 'past its time limit'] as $end) {
                    // It takes the connection and never answers TLS.
                    $listener = stream_socket_server('tcp://127.0.0.1:0');
                    $name = (string) stream_socket_get_name($listener, false);
                    $url = 'https://directory.example:' . substr($name, (int) strrpos($name, ':') + 1) . '/ok';
                    // The request has more time than the fetch, so the fetch
                    // is what ends it. Its limit passes in a wait, once the
                    // test asks for that.
                    $timePasses = new \ArrayObject();
                    $slower = $this->createStub(HttpClient::class);
                    $slower->method('start')->willReturnCallback(
                        static fn (string $url, array $headers, int $maxBytes, int $ms): \fiftyone\pipeline\agentsignature\Http\HttpTransfer => new class ($client->start($url, $headers, $maxBytes, 600000), $timePasses) implements \fiftyone\pipeline\agentsignature\Http\HttpTransfer {
                            private \fiftyone\pipeline\agentsignature\Http\HttpTransfer $transfer;

                            private \ArrayObject $timePasses;

                            public function __construct(\fiftyone\pipeline\agentsignature\Http\HttpTransfer $transfer, \ArrayObject $timePasses)
                            {
                                $this->transfer = $transfer;
                                $this->timePasses = $timePasses;
                            }

                            public function wait(int $milliseconds): ?HttpResponse
                            {
                                if (count($this->timePasses) === 0) {
                                    return $this->transfer->wait($milliseconds);
                                }
                                \fiftyone\pipeline\agentsignature\tests\classes\ElapsedTime::advance($milliseconds / 1000);

                                return $this->transfer->wait(0);
                            }
                        }
                    );
                    $fetch = new PendingFetch(
                        (static function () use ($url): \Generator {
                            return yield new FetchRequest($url, 'application/json');
                        })(),
                        $slower,
                        'test',
                        1000,
                        60000,
                        static fn (string $reason): string => $reason
                    );
                    $connection = false;
                    // It ends once the connection is there. The limit of the
                    // fetch, 60 s, only ends a hang.
                    while ($connection === false && !$fetch->isFinished()) {
                        $fetch->wait(50);
                        $read = [$listener];
                        $write = null;
                        $except = null;
                        if (stream_select($read, $write, $except, 0) === 1) {
                            $connection = stream_socket_accept($listener, 1);
                        }
                    }
                    $this->assertNotFalse($connection, $lookup . ', ' . $end);
                    if ($end === 'abandoned') {
                        $fetch->abandon();
                    } else {
                        $timePasses->append(true);
                        $this->assertTrue($fetch->wait(60000));
                    }

                    // What the client sent of TLS comes first, then its end.
                    stream_set_timeout($connection, 5);
                    stream_get_contents($connection);
                    $this->assertFalse(stream_get_meta_data($connection)['timed_out'], $lookup . ', ' . $end);
                    $this->assertTrue(feof($connection), $lookup . ', ' . $end);
                    fclose($connection);
                    fclose($listener);
                }
            }
        } finally {
            if ($collects) {
                gc_enable();
            }
        }
    }

    public function testAWaitAfterCloseGivesAFailure(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $address = str_replace(':', '|', (string) stream_socket_get_name($listener, false));
        $transfer = new \fiftyone\pipeline\agentsignature\Http\CurlTransfer('https://directory.example/ok', [], 1000, 60000, null, $address);
        $transfer->close();

        $response = $transfer->wait(100);
        fclose($listener);

        $this->assertNotNull($response);
        $this->assertSame('the request was closed', $response->error);
        $this->assertSame($response, $transfer->wait(100));
    }

    public function testWhereNoProcessCanStartTheNameIsLookedUpOnTheRequest(): void
    {
        $pidFile = self::$folder . '/lookup-' . bin2hex(random_bytes(4)) . '.pid';
        putenv('_51DEGREES_TEST_LOOKUP_PID=' . $pidFile);
        $lookups = 0;
        try {
            $client = new CurlHttpClient(
                self::$folder . '/ca.pem',
                static function () use (&$lookups): array {
                    $lookups++;

                    return ['8.8.8.8'];
                },
                static fn (string $address): string => '127.0.0.1',
                [PHP_BINARY, __DIR__ . '/scripts/slow-lookup.php'],
                false
            );

            $response = self::wait($client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 2000));
            $processStarted = is_file($pidFile);
        } finally {
            putenv('_51DEGREES_TEST_LOOKUP_PID');
            if (is_file($pidFile)) {
                unlink($pidFile);
            }
        }

        $this->assertSame(200, $response->status);
        $this->assertSame(1, $lookups);
        $this->assertFalse($processStarted, 'A lookup process was started.');
    }

    public function testALookupProcessLeadsOnlyToACheckedAddress(): void
    {
        $connects = [];
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            null,
            static function (string $address) use (&$connects): string {
                $connects[] = $address;

                return '127.0.0.1';
            },
            [PHP_BINARY, __DIR__ . '/scripts/fixed-lookup.php'],
            true
        );

        $response = self::wait($client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 5000));

        $this->assertSame(200, $response->status);
        $this->assertSame(['8.8.8.8'], $connects);
    }

    public function testTheLookupProcessIsGivenTheHostName(): void
    {
        $connects = [];
        $client = new CurlHttpClient(
            self::$folder . '/ca.pem',
            null,
            static function (string $address) use (&$connects): string {
                $connects[] = $address;

                return '127.0.0.1';
            },
            // Gives one address for directory.example and another for any
            // other name, or for none.
            [PHP_BINARY, '-r', 'echo json_encode([($argv[1] ?? "") === "directory.example" ? "8.8.8.8" : "8.8.4.4"]);', '--'],
            true
        );

        $response = self::wait($client->start('https://directory.example:' . self::$port . '/ok', [], 1000, 5000));

        $this->assertSame(200, $response->status);
        $this->assertSame(['8.8.8.8'], $connects);
    }

    /**
     * The process id the stand-in lookup writes, waiting up to 3 s for it.
     */
    private static function pidIn(string $file): int
    {
        $end = microtime(true) + 3;
        while (microtime(true) < $end) {
            clearstatcache();
            if (is_file($file) && (string) file_get_contents($file) !== '') {
                return (int) file_get_contents($file);
            }
            usleep(20000);
        }
        self::fail('The lookup process wrote no process id.');
    }

    /**
     * Whether a process with the id is running, as kill -0 tells.
     */
    private static function isRunning(int $pid): bool
    {
        $output = [];
        $code = 1;
        exec('kill -0 ' . $pid . ' 2>/dev/null', $output, $code);

        return $code === 0;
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
