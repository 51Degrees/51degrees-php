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
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\tests\classes\ArrayCache;
use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\cloudrequestengine\HumanConfidenceTransactions;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The texts of the element's log entries. Every value here is made up.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md
 */
class LogTextTests extends TestCase
{
    private const LICENSE = 'MADEUPLICENSEKEY9876543210';

    private const EVIDENCE = [
        'query.humanconfidence' => 'made-up-sealed-result-ABCDEFGHIJKLMNOPQRSTUVWXYZ',
        'query.transaction' => 'fake0transaction1for2tests3only4',
    ];

    private const KEYS = 'https://keys.example/';

    private const WAITING = ['WaitBudget' => 1, 'FetchTimeout' => 60000];

    /** This package doesn't require the Cloud Request Engine, which these tests use. */
    public static function setUpBeforeClass(): void
    {
        if (!class_exists(CloudRequestEngine::class)) {
            self::markTestSkipped('The Cloud Request Engine is not beside this package.');
        }
    }

    /** @var object{entries: array<string>, logger: Logger} */
    private object $log;

    /** What the cloud engine sent last */
    private string $sent = '';

    /**
     * @return array<string, array{string, string, bool}> the value, what is logged for it, and whether the cloud engine comes first
     */
    public static function values(): array
    {
        $values = [
            'the sealed result' => [self::EVIDENCE['query.humanconfidence'], '[withheld]'],
            'the transaction' => [self::EVIDENCE['query.transaction'], '[withheld]'],
            'the License Key' => [self::LICENSE, '(hidden)'],
        ];
        $cases = [];
        foreach ($values as $name => [$value, $shown]) {
            $cases[$name . ', cloud first'] = [$value, $shown, true];
            $cases[$name . ', cloud last'] = [$value, $shown, false];
        }

        return $cases;
    }

    /**
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testAnAddressNotFetchedInTimeIsGivenToTheElements(string $value, string $shown, bool $first): void
    {
        $client = new FakeHttpClient();
        $client->held = true;

        $this->process($this->pipeline($client, self::WAITING, $first), self::KEYS . $value);

        $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' had not been fetched", $value);
        // The address is fetched as it came.
        $this->assertSame([self::KEYS . $value], $client->started);
    }

    /**
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testAnAddressPastTheLimitOfFetchesIsGivenToTheElements(string $value, string $shown, bool $first): void
    {
        $client = new FakeHttpClient();
        $client->held = true;
        $pipeline = $this->pipeline($client, self::WAITING, $first);
        for ($i = 0; $i < Constants::MAX_UNFINISHED_FETCHES; ++$i) {
            $this->process($pipeline, self::KEYS . $i);
        }

        $this->process($pipeline, self::KEYS . $value);

        $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' was not fetched", $value);
    }

    /**
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testAnAddressThatFailsIsGivenToTheElements(string $value, string $shown, bool $first): void
    {
        $url = self::KEYS . $value;
        foreach (['jwks_uri', 'cimd'] as $type) {
            $client = new FakeHttpClient();
            $pipeline = $this->pipeline($client, [], $first);
            $this->process($pipeline, $url, $type);

            $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' could not be read because the response status was 404", $value);
            $this->assertSame([$url], $client->started);
        }
        // An address the element refuses, and one whose fetch has no time.
        $this->process($this->pipeline(new FakeHttpClient(), [], $first), 'https://10.0.0.1/' . $value);
        $this->assertEntry("The key directory at 'https://10.0.0.1/" . $shown . "' could not be read because the address", $value);
        $this->process($this->pipeline(new FakeHttpClient(), ['FetchTimeout' => 0], $first), $url);
        $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' could not be read because the fetch took longer than 0ms", $value);
    }

    /**
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testAnOriginThatFailsIsGivenToTheElements(string $value, string $shown, bool $first): void
    {
        $this->process($this->pipeline(new FakeHttpClient(), [], $first), 'https://' . $value . '.example', null);

        $this->assertEntry("The key directory at 'https://" . $shown . '.example/', $value);
    }

    /**
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testWhatAnAddressAnswersIsGivenToTheElements(string $value, string $shown, bool $first): void
    {
        $url = self::KEYS . 'a';
        $this->process($this->pipeline((new FakeHttpClient())->addDirectory($url, '{}', 'text/' . $value), [], $first), $url);
        $this->assertEntry("the media type was 'text/" . $shown . "'", $value);

        $client = new FakeHttpClient();
        $client->startFails = 'No answer from ' . $value;
        foreach (['jwks_uri', 'cimd'] as $type) {
            $this->process($this->pipeline($client, [], $first), $url, $type);
            $this->assertEntry('could not be read because No answer from ' . $shown . '.', $value);
        }

        // The address of the keys that an agent card names.
        $client = (new FakeHttpClient())->addDirectory($url, self::card($url, self::KEYS . $value), 'application/json');
        $this->process($this->pipeline($client, [], $first), $url, 'cimd');
        $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' could not be read because the response status was 404", $value);
        $this->assertSame([$url, self::KEYS . $value], $client->started);
    }

    /**
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testAnAddressWithKeyTimesInMillisecondsIsGivenToTheElements(string $value, string $shown, bool $first): void
    {
        $key = json_decode(RequestSigner::directory(), true)['keys'][0];
        $key['nbf'] = (RequestSigner::CREATED - 10) * 1000;
        $url = self::KEYS . $value;
        $client = (new FakeHttpClient())->addDirectory($url, (string) json_encode(['keys' => [$key]]));

        $flowData = $this->process($this->pipeline($client, [], $first), $url);

        $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' carried key times", $value);
        $this->assertSame('Verified', Harness::status($flowData));
    }

    /**
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testTheKeyIdOfASharedSecretIsGivenToTheElements(string $value, string $shown, bool $first): void
    {
        $client = (new FakeHttpClient())->addDirectory(self::KEYS, '{"keys":[{"kty":"oct","kid":"' . $value . '"}]}');

        $flowData = $this->process($this->pipeline($client, [], $first), self::KEYS, 'jwks_uri', self::EVIDENCE, ['keyId' => $value, 'algorithm' => 'hmac-sha256']);

        $this->assertEntry("using key id '" . $shown . "'", $value);
        $this->assertSame('UnsupportedAlgorithm', Harness::reason($flowData));
        $this->assertSame($value, $flowData->get('agent-signature')->get('AgentSignatureKeyId')->value);
    }

    /**
     * The elements are given the whole text, which is then cut to its length.
     *
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testATextIsGivenToTheElementsBeforeItIsCut(string $value, string $shown, bool $first): void
    {
        // Ten characters of the value come before the place of the cut.
        $address = self::KEYS . str_repeat('a', 190 - strlen(self::KEYS));
        $this->process($this->pipeline(new FakeHttpClient(), [], $first), $address . $value);
        $this->assertEntry($address . $shown, $value);
        $this->assertStringNotContainsString(substr($value, 0, 6), implode("\n", $this->log->entries));

        $keyId = str_repeat('b', 190);
        $client = (new FakeHttpClient())->addDirectory(self::KEYS, '{"keys":[{"kty":"oct","kid":"' . $keyId . $value . '"}]}');
        $this->process($this->pipeline($client, [], $first), self::KEYS, 'jwks_uri', self::EVIDENCE, ['keyId' => $keyId . $value, 'algorithm' => 'hmac-sha256']);
        $this->assertEntry($keyId . $shown, $value);
        $this->assertStringNotContainsString(substr($value, 0, 6), implode("\n", $this->log->entries));
    }

    /**
     * A fetch that one request starts and a later one finishes is logged with
     * the address made for the request that started it, and a reason of the
     * package or of curl.
     *
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testAFetchThatALaterRequestFinishes(string $value, string $shown, bool $first): void
    {
        $url = self::KEYS . $value;
        // The text curl gives where it can't connect.
        $curl = extension_loaded('curl') ? (string) curl_strerror(CURLE_COULDNT_CONNECT) : "Couldn't connect to server";
        $cases = [
            'the response status was 404' => null,
            'the request failed' => 'No answer from ' . $value,
            str_replace("'", '\x27', $curl) => $curl,
            "the media type was 'one the element does not read'" => new HttpResponse(200, ['content-type' => ['text/' . $value]], '{}', $url),
        ];
        foreach ($cases as $reason => $answer) {
            $client = new FakeHttpClient();
            if ($answer instanceof HttpResponse) {
                $client->add($url, $answer);
            }
            $this->finishedLater($client, $url, 'jwks_uri', $first, is_string($answer) ? $answer : null);

            $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' could not be read because " . $reason . '.', $value);
        }

        $card = self::KEYS . 'card';
        $client = (new FakeHttpClient())->addDirectory($card, self::card($card, $url), 'application/json');
        $this->finishedLater($client, $card, 'cimd', $first, null);
        $this->assertEntry("The key directory at 'the address its agent card names' could not be read because the response status was 404.", $value);
        $this->assertSame([$card, $url], $client->started);
    }

    /** The request that finishes a fetch has its own values, which are found as well. */
    public function testTheValuesOfTheRequestThatFinishesAFetchAreFound(): void
    {
        $client = new FakeHttpClient();
        $client->held = true;
        $pipeline = $this->pipeline($client, ['WaitBudget' => 50, 'FetchTimeout' => 60000], true);
        $value = self::EVIDENCE['query.humanconfidence'];
        $this->process($pipeline, self::KEYS . $value, 'jwks_uri', []);
        $this->log->entries = [];
        $client->held = false;

        $this->process($pipeline, self::KEYS . $value);

        $this->assertEntry("The key directory at '" . self::KEYS . "[withheld]' could not be read", $value);
    }

    /**
     * The message of what a fetch throws is given to the elements, or left
     * out where a later request finishes the fetch.
     *
     * @dataProvider values
     */
    #[DataProvider('values')]
    public function testTheMessageOfAFetchThatThrows(string $value, string $shown, bool $first): void
    {
        $url = self::KEYS . $value;
        foreach (['Stopped at ' . $shown => false, 'the request failed' => true] as $reason => $later) {
            foreach (['the client', 'the clock'] as $from) {
                $client = new FakeHttpClient();
                $client->held = $later;
                $thrown = new \RuntimeException('Stopped at ' . $value);
                $throws = false;
                $settings = ['WaitBudget' => 50, 'FetchTimeout' => 60000];
                if ($from === 'the clock') {
                    // A failed fetch reads the clock for a place in the shared cache.
                    $settings['Cache'] = new ArrayCache();
                    $settings['Clock'] = static function () use (&$throws, $thrown): float {
                        if ($throws && in_array('takePlace', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
                            $throws = false;

                            throw $thrown;
                        }

                        return (float) Harness::NOW;
                    };
                }
                $pipeline = $this->pipeline($client, $settings, $first);
                if ($later) {
                    $this->process($pipeline, $url);
                    $this->log->entries = [];
                    $client->held = false;
                }
                $client->throws = $from === 'the client' ? $thrown : null;
                $throws = $from === 'the clock';
                $this->process($pipeline, $url, 'jwks_uri', $later ? [] : self::EVIDENCE);

                $this->assertFalse($throws);
                $this->assertEntry("The key directory at '" . self::KEYS . $shown . "' could not be read because " . $reason . '.', $value);
            }
        }
    }

    /**
     * The log entries write [withheld] for the transaction kept for the page,
     * or give the element's own words where a later request finishes the
     * fetch.
     *
     * @dataProvider orders
     */
    #[DataProvider('orders')]
    public function testTheTransactionKeptForThePageIsWithheld(bool $first): void
    {
        $url = self::KEYS . 'a';
        $keys = 'https://other.example/';
        $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'log-text-tests-' . bin2hex(random_bytes(8));
        $store = new HumanConfidenceTransactions($folder);
        try {
            foreach ([
                'media type' => ["the media type was 'text/[withheld]'", "the media type was 'one the element does not read'"],
                'error' => ['could not be read because : [withheld].', 'could not be read because the request failed.'],
                'card' => ["The key directory at '" . $keys . "[withheld]' could", "The key directory at 'the address its agent card names' could"],
                'keys of a card' => [null, "The key directory at '" . $keys . "[withheld]' could"],
            ] as $case => $expected) {
                foreach ($expected as $later => $entry) {
                    if ($entry === null) {
                        continue;
                    }
                    $page = $store->newPage();
                    parse_str((string) parse_url($page->scriptUrl('https://cloud.example/api/v4', 'key'), PHP_URL_QUERY), $query);
                    $kept = (string) $query['transaction'];
                    $client = new FakeHttpClient();
                    if ($case === 'media type') {
                        $client->addDirectory($url, '{}', 'text/' . $kept);
                    } elseif ($case === 'error') {
                        $client->startFails = $later === 1 ? null : ': ' . $kept;
                    } else {
                        $client->addDirectory($url, self::card($url, $keys . $kept), 'application/json');
                    }
                    if ($later === 1) {
                        $client->heldUrls = [$case === 'keys of a card' ? $keys . $kept : $url];
                    }
                    $pipeline = $this->pipeline($client, ['WaitBudget' => 50, 'FetchTimeout' => 60000], $first, $store);
                    $type = $case === 'media type' || $case === 'error' ? 'jwks_uri' : 'cimd';
                    $this->process($pipeline, $url, $type, [
                        'query.humanconfidence' => self::EVIDENCE['query.humanconfidence'],
                        'query.humanconfidencepage' => $page->pageId(),
                    ]);
                    // The cloud engine has used it up.
                    $this->assertStringContainsString('transaction=' . $kept, $this->sent, $case);
                    if ($later === 1) {
                        $this->assertStringNotContainsString('could not be read', implode("\n", $this->log->entries), $case);
                        $client->heldUrls = [];
                        $client->startFails = $case === 'error' ? ': ' . $kept : null;
                        $this->process($pipeline, $url, $type, []);
                    }
                    $this->assertEntry($entry, $kept);
                }
            }
        } finally {
            foreach (glob($folder . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($folder)) {
                rmdir($folder);
            }
        }
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function orders(): array
    {
        return ['cloud first' => [true], 'cloud last' => [false]];
    }

    /** The Flow Data of a request ends with it, with a fetch unfinished. */
    public function testTheFlowDataEndsWithItsRequest(): void
    {
        $client = new FakeHttpClient();
        $client->held = true;
        $element = Harness::element($client, self::WAITING);
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element]);

        $held = \WeakReference::create($this->process($pipeline, self::KEYS));
        gc_collect_cycles();

        $this->assertNull($held->get());
        $this->assertSame(1, $element->unfinishedFetchCount());
    }

    /** The default errorLogText() gives an address as it is. */
    public function testATextIsUnchangedByDefault(): void
    {
        $this->log = self::keeping();
        $address = self::KEYS . self::EVIDENCE['query.transaction'];
        $this->process(Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(new FakeHttpClient())], $this->log->logger), $address);

        $this->assertStringContainsString("'" . $address . "' could not be read", implode("\n", $this->log->entries));
    }

    private function finishedLater(FakeHttpClient $client, string $url, string $type, bool $first, ?string $fails): void
    {
        $client->held = true;
        $pipeline = $this->pipeline($client, ['WaitBudget' => 50, 'FetchTimeout' => 60000], $first);
        $this->process($pipeline, $url, $type);
        $this->log->entries = [];
        $client->held = false;
        $client->startFails = $fails;

        $this->process($pipeline, $url, $type, []);
    }

    /**
     * @param array<string, string> $evidence
     * @param array<string, mixed> $options
     */
    private function process(Pipeline $pipeline, string $agent, ?string $type = 'jwks_uri', array $evidence = self::EVIDENCE, array $options = []): FlowData
    {
        return Harness::process($pipeline, Harness::signed($options + [
            'signatureAgent' => $agent,
            'agentParameters' => $type === null ? '' : ';type=' . $type,
        ]), $evidence);
    }

    private function assertEntry(string $expected, string $value): void
    {
        $entries = implode("\n", $this->log->entries);
        $this->assertStringContainsString($expected, $entries);
        $this->assertStringNotContainsStringIgnoringCase($value, $entries);
    }

    private static function card(string $url, string $keys): string
    {
        return (string) json_encode(['client_id' => $url, 'client_name' => 'Agent', 'jwks_uri' => $keys]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function pipeline(FakeHttpClient $client, array $settings, bool $cloudFirst, ?HumanConfidenceTransactions $store = null): Pipeline
    {
        $http = $this->createStub(HttpClient::class);
        $http->method('makeCloudRequest')->willReturnCallback(function ($type, $url, $content): string {
            if (stripos($url, 'accessibleProperties') !== false) {
                return '{"Products": {}}';
            }

            if (stripos($url, 'evidencekeys') !== false) {
                return '["query.humanconfidence"]';
            }
            $this->sent = (string) $content;

            return '{}';
        });
        $cloud = new CloudRequestEngine([
            'resourceKey' => 'resource_key',
            'licenseKey' => self::LICENSE,
            'httpClient' => $http,
        ] + ($store === null ? [] : ['humanConfidenceTransactions' => $store]));
        $element = Harness::element($client, $settings);
        $this->log = self::keeping();

        return Harness::pipeline(
            $cloudFirst ? [SourceEngine::desktopChrome(), $cloud, $element] : [SourceEngine::desktopChrome(), $element, $cloud],
            $this->log->logger
        );
    }

    /**
     * @return object{entries: array<string>, logger: Logger}
     */
    private static function keeping(): object
    {
        $log = new class () {
            /** @var array<string> */
            public array $entries = [];
            public Logger $logger;
        };
        $log->logger = new class ($log) extends Logger {
            private object $log;

            public function __construct(object $log)
            {
                parent::__construct('trace');
                $this->log = $log;
            }

            public function logInternal(array $log): void
            {
                $this->log->entries[] = $log['message'];
            }
        };

        return $log;
    }
}
