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

use fiftyone\pipeline\cloudrequestengine\tests\classes\ExampleRun;
use fiftyone\pipeline\tests\PhpMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Serves the two Human Confidence gate examples with PHP's built-in server,
 * each in its own PHP, pointed at a stand-in for the cloud service in
 * humanConfidenceGateStandInCloud.php, so no real cloud is called.
 */
class HumanConfidenceGateTests extends TestCase
{
    private const STEP1 = __DIR__ . '/../examples/HumanConfidenceGate.php';
    private const JA4 = __DIR__ . '/../examples/HumanConfidenceJa4Gate.php';

    // The keys the examples get. The stand-in takes any.
    private const LICENSE = 'standin-license';
    private const RESOURCE = 'standin-resource';

    // What the JA4 gate's host reports in the headers it names.
    private const JA4_VALUE = 't13d1516h2_8daaf6152771_02713d6af862';
    private const H2_VALUE = '1:65536;2:0;4:6291456;6:262144|15663105|0|m,a,s,p';

    // The GA4 settings the step 1 gate gets, with the stand-in as GA4.
    private const GA4_ID = 'G-TEST123';
    private const GA4_SECRET = 'NotARealGa4ApiSecret';

    // Every setting of the step 1 gate, left out of a run with none.
    private const SETTINGS = [
        '_51DEGREES_RESOURCE_KEY',
        '_51DEGREES_LICENSE_KEY',
        '_51DEGREES_CLOUD_ENDPOINT',
        '_51DEGREES_EXAMPLE_HTTP_PORTS',
        '_51DEGREES_GA4_MEASUREMENT_ID',
        '_51DEGREES_GA4_API_SECRET',
        '_51DEGREES_GA4_ENDPOINT'
    ];

    // How long a server has to start listening.
    private const START_SECONDS = 10;

    // How long a server has to stop once it is told to.
    private const STOP_SECONDS = 10;

    /** @var string The folder holding the servers' output */
    private static $folder = '';

    /** @var string The stand-in's mode and log, less their endings */
    private static $files = '';

    /** @var null|resource The stand-in for the cloud service */
    private static $cloud;

    /** @var string The stand-in's API base */
    private static $endpoint = '';

    /** @var null|resource The example a test started */
    private $example;

    /** @var string The address the example listens on */
    private $address = '';

    /** @var string The session cookie the example gave */
    private $cookie = '';

    public static function setUpBeforeClass(): void
    {
        self::$folder = sys_get_temp_dir() . '/hc-gate-' . bin2hex(random_bytes(8));
        mkdir(self::$folder);
        $port = self::freePort();
        self::$files = sys_get_temp_dir() . '/hc-gate-stand-in-' . $port;
        file_put_contents(self::$files . '.mode', 'high');
        self::$cloud = self::serve($port, __DIR__ . '/humanConfidenceGateStandInCloud.php', [
            'PHP_CLI_SERVER_WORKERS' => '4'
        ]);
        self::$endpoint = "http://127.0.0.1:{$port}/api/v4/";
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$cloud !== null) {
            proc_terminate(self::$cloud);
            proc_close(self::$cloud);
            self::$cloud = null;
        }
        foreach (array_merge([self::$files . '.mode', self::$files . '.log'], glob(self::$folder . '/*') ?: []) as $file) {
            unlink($file);
        }
        rmdir(self::$folder);
    }

    protected function setUp(): void
    {
        $this->mode('high');
        $this->clearCalls();
    }

    protected function tearDown(): void
    {
        if ($this->example !== null) {
            proc_terminate($this->example);
            proc_close($this->example);
            $this->example = null;
        }
        $this->cookie = '';
    }

    /**
     * An unchecked session gets the holding page, which no cache may keep.
     * It loads the script with the Resource Key and the session's
     * transaction, which is kept across reloads until used.
     */
    public function testStep1SendsTheHoldingPageWithItsTransaction(): void
    {
        $this->start(self::STEP1);

        $page = $this->visit('/products/1');
        $again = $this->visit('/products/1');

        $this->assertSame(200, $page['status']);
        $this->assertSame('no-store', $page['headers']['cache-control'] ?? null);
        $this->assertMatchesRegularExpression('/^sid=[0-9a-f]{64}$/', $this->cookie);
        $transaction = $this->transactionOf($page['body']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $transaction);
        $this->assertStringContainsString(
            self::$endpoint . self::RESOURCE . '.js?transaction=' . $transaction,
            $page['body']
        );
        $this->assertSame($transaction, $this->transactionOf($again['body']));
        $this->assertSame([], $this->calls());
    }

    /**
     * The session cookie is HttpOnly and SameSite=Lax.
     */
    public function testStep1SetsAnHttpOnlyLaxCookie(): void
    {
        $this->start(self::STEP1);

        $cookie = $this->visit('/products/1')['headers']['set-cookie'] ?? '';

        $this->assertStringContainsString('HttpOnly', $cookie);
        $this->assertStringContainsString('SameSite=Lax', $cookie);
    }

    /**
     * The server redeems with the License Key in the header and the
     * session's transaction, once. High gets the page and the prices.
     */
    public function testStep1RedeemsWithTheKeyInAHeaderAndTheTransactionOnce(): void
    {
        $this->start(self::STEP1);
        $transaction = $this->transactionOf($this->visit('/products/1')['body']);

        $check = $this->humanCheck('sealed-value');

        $this->assertSame(204, $check['status']);
        $calls = $this->calls();
        $this->assertCount(1, $calls);
        $this->assertSame('/api/v4/hc/redeem', $calls[0]['path']);
        $this->assertSame(self::LICENSE, $calls[0]['license']);
        $this->assertSame(
            'sealedResult=sealed-value&transaction=' . $transaction,
            $calls[0]['body']
        );
        $this->assertStringNotContainsString(self::LICENSE, $calls[0]['body']);
        $this->assertSame(200, $this->visit('/products/1')['status']);
        $prices = $this->visit('/api/prices/1');
        $this->assertSame(200, $prices['status']);
        $this->assertSame('{"price":19.99}', $prices['body']);
        // The transaction was used, so a second value has none and is not sent.
        $this->humanCheck('sealed-value');
        $this->assertCount(1, $this->calls());
    }

    /**
     * Low goes to /automated-access, and Medium, a status other than
     * success, an error status, and an answer that isn't JSON go to
     * /challenge. None gets the prices.
     */
    public function testStep1Redirects(): void
    {
        $cases = [
            'low' => '/automated-access',
            'medium' => '/challenge',
            'unreadable' => '/challenge',
            'error' => '/challenge',
            'notjson' => '/challenge'
        ];
        $this->start(self::STEP1);
        foreach ($cases as $mode => $location) {
            $this->mode($mode);
            $this->cookie = '';
            $this->visit('/products/1');
            $this->humanCheck('sealed-value');

            $page = $this->visit('/products/1');

            $this->assertSame(302, $page['status'], $mode);
            $this->assertSame($location, $page['headers']['location'] ?? null, $mode);
            $this->assertSame(403, $this->visit('/api/prices/1')['status'], $mode);
        }
    }

    /**
     * A cloud that can't be reached gives Medium, so /challenge, and the
     * price API refuses.
     */
    public function testStep1CountsAnUnreachableCloudAsMedium(): void
    {
        $this->start(self::STEP1, ['_51DEGREES_CLOUD_ENDPOINT' => 'http://127.0.0.1:' . self::freePort() . '/api/v4/']);
        $this->visit('/products/1');

        $this->assertSame(204, $this->humanCheck('sealed-value')['status']);

        $this->assertSame('/challenge', $this->visit('/products/1')['headers']['location'] ?? null);
        $this->assertSame(403, $this->visit('/api/prices/1')['status']);
    }

    /**
     * A cloud slower than 2 seconds gives Medium after about 2 seconds.
     */
    public function testStep1CountsASlowCloudAsMedium(): void
    {
        $this->start(self::STEP1);
        $this->mode('slow');
        $this->visit('/products/1');

        $started = microtime(true);
        $this->humanCheck('sealed-value');
        $took = microtime(true) - $started;

        $this->assertLessThan(2.9, $took);
        $this->assertSame('/challenge', $this->visit('/products/1')['headers']['location'] ?? null);
    }

    /**
     * An empty or oversized sealed value is never sent, and counts as
     * Medium.
     */
    public function testStep1NeverSendsAnEmptyOrOversizedValue(): void
    {
        $this->start(self::STEP1);
        foreach (['', str_repeat('a', 16385)] as $sealed) {
            $this->cookie = '';
            $this->visit('/products/1');

            $this->humanCheck($sealed);

            $this->assertSame('/challenge', $this->visit('/products/1')['headers']['location'] ?? null);
        }
        $this->assertSame([], $this->calls());
    }

    /**
     * A value from a session with no transaction is never sent, and counts
     * as Medium.
     */
    public function testStep1NeverSendsAValueFromASessionWithNoTransaction(): void
    {
        $this->start(self::STEP1);

        $this->humanCheck('sealed-value');

        $this->assertSame([], $this->calls());
        $this->assertSame('/challenge', $this->visit('/products/1')['headers']['location'] ?? null);
    }

    /**
     * With the GA4 settings, the holding page has the Google tag with no
     * page view and never the API secret, and the server sends the level to
     * GA4 as the page's fod event with its client and session IDs.
     *
     * @dataProvider ga4Levels
     */
    #[DataProvider('ga4Levels')]
    public function testStep1SendsTheLevelToGa4AsThePageEventWithItsClientAndSessionIds(string $mode, string $level): void
    {
        $this->start(self::STEP1, $this->ga4Settings());
        $this->mode($mode);

        $page = $this->visit('/products/1')['body'];
        $this->assertStringContainsString('googletagmanager.com/gtag/js?id=' . self::GA4_ID, $page);
        $this->assertStringContainsString('send_page_view: false', $page);
        $this->assertStringNotContainsString(self::GA4_SECRET, $page);
        $this->humanCheck('sealed-value', '&ga_client_id=1234567890.1765380000&ga_session_id=1765380000');

        $sent = $this->ga4Calls();
        $this->assertCount(1, $sent);
        parse_str($sent[0]['query'], $query);
        $this->assertSame(self::GA4_ID, $query['measurement_id'] ?? null);
        $this->assertSame(self::GA4_SECRET, $query['api_secret'] ?? null);
        $this->assertSame('application/json', $sent[0]['contentType']);
        $this->assertSame(
            '{"client_id":"1234567890.1765380000","events":[{"name":"fod",' .
                '"params":{"derived_humanconfidence":"' . $level . '","session_id":1765380000}}]}',
            $sent[0]['body']
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ga4Levels(): array
    {
        return [
            'High' => ['high', 'High'],
            'Medium when the cloud does not answer' => ['slow', 'Medium']
        ];
    }

    /**
     * Nothing goes to GA4 without both GA4 settings, or without a client ID
     * from the page, and the visitor gets the same answer.
     *
     * @dataProvider ga4Unsent
     */
    #[DataProvider('ga4Unsent')]
    public function testStep1SendsNothingToGa4(bool $settings, string $more): void
    {
        $this->start(self::STEP1, $settings ? $this->ga4Settings() : [
            '_51DEGREES_GA4_MEASUREMENT_ID' => '',
            '_51DEGREES_GA4_API_SECRET' => ''
        ]);

        $page = $this->visit('/products/1')['body'];
        if (!$settings) {
            $this->assertStringNotContainsString('googletagmanager', $page);
        }
        $this->humanCheck('sealed-value', $more);

        $this->assertSame([], $this->ga4Calls());
        $this->assertSame(200, $this->visit('/products/1')['status']);
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function ga4Unsent(): array
    {
        return [
            'without the GA4 settings' => [false, '&ga_client_id=1.2'],
            'without a client ID' => [true, ''],
            'with a client ID that is not one' => [true, '&ga_client_id=' . rawurlencode('x"><script>')]
        ];
    }

    /**
     * Run with php, the step 1 gate prints the page to open and the links to
     * find out more, and serves on the port given.
     */
    public function testStep1PrintsTheLinksAndServes(): void
    {
        $this->assertPrintsTheLinksAndServes(self::STEP1, 'examples-humanconfidencegate.php');
    }

    /**
     * The JA4 gate sends only the listed headers, less the ones it names,
     * and the Referer up to its query string, with ja4 and h2 from the headers it names, then
     * license and values, and client-ip last.
     */
    public function testJa4SendsOnlyTheListedHeadersAndClientIpLast(): void
    {
        $this->start(self::JA4);

        $page = $this->visit('/products/1', [
            'User-Agent: Mozilla/5.0 test',
            'Sec-CH-UA: "Chromium";v="120"',
            'Protocol: HTTP/2',
            'Request-Method: PUT',
            'Signature: sig1=:abc:',
            'Signature-Input: sig1=()',
            'Authorization: Bearer secret',
            'Proxy-Authorization: Basic secret',
            'Cookie: a=b',
            'Referer: https://example.com/a?b=c?d',
            'ja4: sent-by-the-visitor',
            'h2: sent-by-the-visitor',
            'Client-IP: 203.0.113.7',
            'x-ja4: ' . self::JA4_VALUE,
            'x-h2: ' . self::H2_VALUE
        ]);

        $this->assertSame(200, $page['status']);
        $this->assertSame('Product page with prices', $page['body']);
        $calls = $this->calls();
        $this->assertSame(['/api/v4/evidencekeys', '/api/v4/json'], array_column($calls, 'path'));
        $fields = [];
        foreach (explode('&', $calls[1]['body']) as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            $fields[] = [urldecode($name), urldecode($value)];
        }
        $names = array_column($fields, 0);
        $values = array_combine($names, array_column($fields, 1));
        $this->assertEqualsCanonicalizing(['user-agent', 'sec-ch-ua', 'referer'], array_slice($names, 0, -5));
        $this->assertSame(['ja4', 'h2', 'license', 'values', 'client-ip'], array_slice($names, -5));
        $this->assertSame('https://example.com/a', $values['referer']);
        $this->assertSame(self::JA4_VALUE, $values['ja4']);
        $this->assertSame(self::H2_VALUE, $values['h2']);
        $this->assertSame(self::LICENSE, $values['license']);
        $this->assertSame('derived.humanconfidence,derived.humanconfidencesource', $values['values']);
        $this->assertSame('127.0.0.1', $values['client-ip']);
    }

    /**
     * The answer is kept for the same IP address, JA4 and h2, and the cloud
     * is asked again for another.
     */
    public function testJa4KeepsTheAnswerForTheSameVisitorOnly(): void
    {
        $this->start(self::JA4);
        $headers = ['x-ja4: ' . self::JA4_VALUE, 'x-h2: ' . self::H2_VALUE];

        $this->visit('/products/1', $headers);
        $this->visit('/products/1', $headers);
        $this->assertSame(200, $this->visit('/api/prices/1', $headers)['status']);
        $this->assertCount(1, $this->jsonCalls());

        $this->visit('/products/1', ['x-ja4: another', 'x-h2: ' . self::H2_VALUE]);
        $this->assertCount(2, $this->jsonCalls());
    }

    /**
     * Low goes to /automated-access. No value, an error status, an
     * unreachable cloud and a slow one go to /challenge. None gets the
     * prices.
     */
    public function testJa4Redirects(): void
    {
        $this->start(self::JA4);
        foreach (['low' => '/automated-access', 'novalue' => '/challenge', 'error' => '/challenge', 'slow' => '/challenge'] as $mode => $location) {
            $this->mode($mode);
            $this->cookie = '';

            $started = microtime(true);
            $page = $this->visit('/products/1');
            $took = microtime(true) - $started;

            $this->assertSame(302, $page['status'], $mode);
            $this->assertSame($location, $page['headers']['location'] ?? null, $mode);
            $this->assertLessThan(2.9, $took, $mode);
            $this->assertSame(403, $this->visit('/api/prices/1')['status'], $mode);
        }
    }

    /**
     * A cloud that can't be reached gives Medium, so /challenge.
     */
    public function testJa4CountsAnUnreachableCloudAsMedium(): void
    {
        $this->start(self::JA4, ['_51DEGREES_CLOUD_ENDPOINT' => 'http://127.0.0.1:' . self::freePort() . '/api/v4/']);

        $page = $this->visit('/products/1', ['x-ja4: ' . self::JA4_VALUE, 'x-h2: ' . self::H2_VALUE]);

        $this->assertSame('/challenge', $page['headers']['location'] ?? null);
        $this->assertSame(403, $this->visit('/api/prices/1')['status']);
    }

    /**
     * A body over 16384 bytes is never sent, and counts as Medium.
     */
    public function testJa4NeverSendsABodyOver16384Bytes(): void
    {
        $this->start(self::JA4);

        $page = $this->visit('/products/1', ['User-Agent: ' . str_repeat('a', 16400)]);

        $this->assertSame('/challenge', $page['headers']['location'] ?? null);
        $this->assertSame([], $this->jsonCalls());
    }

    /**
     * Run with php, the JA4 gate prints the page to open and the links to
     * find out more, and serves on the port given.
     */
    public function testJa4PrintsTheLinksAndServes(): void
    {
        $this->assertPrintsTheLinksAndServes(self::JA4, 'examples-humanconfidenceja4gate.php');
    }

    /**
     * Run with php and none of its settings, the step 1 gate names the variable the
     * Resource Key goes in, links to where one is created, ends with the
     * links to find out more, and exits with 0.
     */
    public function testStep1WithNoResourceKeyEndsWithoutAnError(): void
    {
        // The port given is taken, so a gate that tries to serve stops.
        $taken = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($taken);
        $name = (string) stream_socket_get_name($taken, false);
        $port = substr($name, (int) strrpos($name, ':') + 1);

        $run = ExampleRun::run(
            self::STEP1,
            [],
            self::SETTINGS,
            ['_51DEGREES_EXAMPLE_HTTP_PORTS' => $port]
        );
        fclose($taken);

        $this->assertSame(0, $run->status, $run->printed());
        $this->assertNamesTheVariableAndTheConfigurator($run);
        $this->assertStringNotContainsString('Open http://', $run->output, $run->printed());
        $this->assertStringContainsString('Find out more:', $run->output, $run->printed());
    }

    /**
     * Served with no Resource Key, the step 1 gate's pages say the same
     * with status 200.
     */
    public function testStep1ServedWithNoResourceKeyNamesTheVariable(): void
    {
        $this->start(self::STEP1, ['_51DEGREES_RESOURCE_KEY' => '']);

        $page = $this->visit('/products/1');

        $this->assertSame(200, $page['status']);
        $this->assertSame('no-store', $page['headers']['cache-control'] ?? null);
        $this->assertStringNotContainsString('<script', $page['body']);
        $run = new ExampleRun();
        $run->output = html_entity_decode($page['body']);
        $this->assertNamesTheVariableAndTheConfigurator($run);
    }

    /**
     * Checks that the output names the Resource Key's variable and has a
     * tagged link to the configurator.
     */
    private function assertNamesTheVariableAndTheConfigurator(ExampleRun $run): void
    {
        $this->assertStringContainsString('_51DEGREES_RESOURCE_KEY', $run->output, $run->printed());
        $this->assertStringContainsString(
            'https://51degrees.com/configure?utm_source=code&utm_medium=example' .
                '&utm_campaign=51degrees-php&utm_content=examples-humanconfidencegate.php' .
                '&utm_term=resource-key-required',
            $run->output,
            $run->printed()
        );
        $run->assertLinksTagged();
    }

    /**
     * Runs the example with php, as a person does, and checks what it
     * prints and that it serves the port it was given.
     */
    private function assertPrintsTheLinksAndServes(string $example, string $slug): void
    {
        $port = self::freePort();
        $process = proc_open(
            [PHP_BINARY, $example],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::$folder . '/example.log', 'a']],
            $pipes,
            null,
            array_merge(getenv(), [
                '_51DEGREES_EXAMPLE_HTTP_PORTS' => (string) $port,
                '_51DEGREES_CLOUD_ENDPOINT' => self::$endpoint,
                '_51DEGREES_LICENSE_KEY' => self::LICENSE,
                '_51DEGREES_RESOURCE_KEY' => self::RESOURCE
            ])
        );
        $this->assertIsResource($process);
        $output = '';
        while (substr_count($output, "\n") < 6 && !feof($pipes[1])) {
            $output .= (string) fgets($pipes[1]);
        }

        try {
            // The example serves localhost, which can be ::1 or 127.0.0.1.
            $this->address = "localhost:{$port}";
            self::waitFor($port, 'localhost');
            $this->assertSame(200, $this->visit('/products/1')['status']);
        } finally {
            // php starts PHP's built-in server as its child, which holds the
            // log in the folder open until it stops.
            $pid = (int) proc_get_status($process)['pid'];
            exec(PHP_OS_FAMILY === 'Windows' ? "taskkill /F /T /PID {$pid} >NUL 2>&1" : "pkill -TERM -P {$pid}");
            proc_terminate($process);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($process);
        }
        self::waitUntilStopped($port, 'localhost');

        $lines = explode("\n", trim($output));
        $this->assertSame("Open http://localhost:{$port}/products/1", $lines[0]);
        $this->assertSame('Find out more:', $lines[1]);
        $this->assertSame(
            "\tThe Pipeline API: https://github.com/51Degrees/51degrees-php/tree/main/pipeline",
            $lines[2]
        );
        foreach ([
            3 => ['This gate, explained', 'documentation/_services__cloud__human_confidence.html', 'guide'],
            4 => ['Human Confidence quick start', 'documentation/_human_confidence__quickstart.html', 'quickstart'],
            5 => ['Contact us', 'contact-us', 'contact']
        ] as $at => [$label, $page, $term]) {
            $this->assertSame(
                "\t{$label}: https://51degrees.com/{$page}?utm_source=code&utm_medium=example" .
                    "&utm_campaign=51degrees-php&utm_content={$slug}&utm_term=find-out-more-{$term}",
                $lines[$at]
            );
        }
        $run = new ExampleRun();
        $run->output = $output;
        $run->assertLinksTagged();
    }

    /**
     * Starts the example with PHP's built-in server on a free port, pointed
     * at the stand-in.
     *
     * @param array<string, string> $settings settings to add or replace
     */
    private function start(string $example, array $settings = []): void
    {
        $port = self::freePort();
        $this->example = self::serve($port, $example, array_merge([
            '_51DEGREES_CLOUD_ENDPOINT' => self::$endpoint,
            '_51DEGREES_LICENSE_KEY' => self::LICENSE,
            '_51DEGREES_RESOURCE_KEY' => self::RESOURCE,
            '_51DEGREES_JA4_HEADER' => 'X-JA4',
            '_51DEGREES_H2_HEADER' => 'x-h2'
        ], $settings));
        $this->address = "127.0.0.1:{$port}";
    }

    /**
     * Serves the router on the port, with the settings added to the
     * environment of the tests, and waits for it to listen.
     *
     * @param array<string, string> $settings
     * @return resource
     */
    private static function serve(int $port, string $router, array $settings)
    {
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router],
            [0 => ['pipe', 'r'], 1 => ['file', self::$folder . '/server.log', 'a'], 2 => ['file', self::$folder . '/server.log', 'a']],
            $pipes,
            dirname($router),
            array_merge(getenv(), $settings)
        );
        self::assertIsResource($process);
        self::waitFor($port);

        return $process;
    }

    /**
     * Waits for a server to listen on the port of the host.
     */
    private static function waitFor(int $port, string $host = '127.0.0.1'): void
    {
        $deadline = microtime(true) + self::START_SECONDS;
        while (microtime(true) < $deadline) {
            $connection = PhpMessage::take(static function () use ($host, $port) {
                return fsockopen($host, $port, $errno, $errstr, 0.2);
            });
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(100000);
        }
        self::fail("Nothing listens on port {$port} of {$host}.");
    }

    /**
     * Waits for a server that was told to stop to leave the port of the
     * host.
     */
    private static function waitUntilStopped(int $port, string $host): void
    {
        $deadline = microtime(true) + self::STOP_SECONDS;
        do {
            $connection = PhpMessage::take(static function () use ($host, $port) {
                return fsockopen($host, $port, $errno, $errstr, 0.2);
            });
            if ($connection === false) {
                return;
            }
            fclose($connection);
            usleep(100000);
        } while (microtime(true) < $deadline);
        self::fail("The server on port {$port} of {$host} did not stop.");
    }

    /**
     * A port nothing listens on.
     */
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * Asks the example for the path with the session cookie, and keeps the
     * cookie it gives.
     *
     * @param array<string> $headers more request headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function visit(string $path, array $headers = [], ?string $form = null): array
    {
        $curl = curl_init("http://{$this->address}{$path}");
        if ($this->cookie !== '') {
            $headers[] = "Cookie: {$this->cookie}";
        }
        $received = [];
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            }
        ]);
        if ($form !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $form);
        }
        $body = curl_exec($curl);
        $this->assertIsString($body, curl_error($curl));
        if (preg_match('/^(sid=[0-9a-f]{64})/', $received['set-cookie'] ?? '', $found) === 1) {
            $this->cookie = $found[1];
        }

        return [
            'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'headers' => $received,
            'body' => $body
        ];
    }

    /**
     * Posts the sealed value as the holding page does.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function humanCheck(string $sealed, string $more = ''): array
    {
        return $this->visit('/human-check', [], 'humanconfidence=' . rawurlencode($sealed) . $more);
    }

    /**
     * The GA4 settings, with the stand-in as GA4.
     *
     * @return array<string, string>
     */
    private function ga4Settings(): array
    {
        return [
            '_51DEGREES_GA4_MEASUREMENT_ID' => self::GA4_ID,
            '_51DEGREES_GA4_API_SECRET' => self::GA4_SECRET,
            '_51DEGREES_GA4_ENDPOINT' => str_replace('/api/v4/', '/mp/collect', self::$endpoint)
        ];
    }

    /**
     * The transaction the holding page loads the script with.
     */
    private function transactionOf(string $page): string
    {
        $this->assertSame(1, preg_match('/\.js\?transaction=([0-9a-f]+)"/', $page, $found), $page);

        return $found[1];
    }

    private function mode(string $mode): void
    {
        file_put_contents(self::$files . '.mode', $mode);
    }

    private function clearCalls(): void
    {
        file_put_contents(self::$files . '.log', '');
    }

    /**
     * The requests the stand-in got since the test started.
     *
     * @return array<array{method: string, path: string, query: string, contentType: null|string, license: null|string, body: string}>
     */
    private function calls(): array
    {
        $calls = [];
        foreach (file(self::$files . '.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $calls[] = json_decode($line, true);
        }

        return $calls;
    }

    /**
     * The calls to the stand-in for GA4.
     *
     * @return array<array{method: string, path: string, query: string, contentType: null|string, license: null|string, body: string}>
     */
    private function ga4Calls(): array
    {
        return array_values(array_filter($this->calls(), static function (array $call): bool {
            return $call['path'] === '/mp/collect';
        }));
    }

    /**
     * The calls to the cloud's json endpoint.
     *
     * @return array<array{method: string, path: string, query: string, contentType: null|string, license: null|string, body: string}>
     */
    private function jsonCalls(): array
    {
        return array_values(array_filter($this->calls(), static function (array $call): bool {
            return $call['path'] === '/api/v4/json';
        }));
    }
}
