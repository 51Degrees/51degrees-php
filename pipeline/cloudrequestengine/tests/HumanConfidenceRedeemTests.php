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
use fiftyone\pipeline\cloudrequestengine\DerivedCloudEngine;
use fiftyone\pipeline\cloudrequestengine\HiddenText;
use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\cloudrequestengine\HumanConfidencePage;
use fiftyone\pipeline\cloudrequestengine\HumanConfidenceTransactions;
use fiftyone\pipeline\cloudrequestengine\SealedHumanConfidence;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\Evidence;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\LicenseKey;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\DataKeyedCache;
use fiftyone\pipeline\engines\MissingPropertyMessages;
use fiftyone\pipeline\tests\PhpMessage;
use PHPUnit\Framework\TestCase;

/**
 * The package redeems a sealed Human Confidence result through its JSON
 * call, with the transaction it kept for the request's page id, and gives
 * HumanConfidence and HumanConfidenceSource as the specification's table
 * says, so a consumer only reads the two Properties.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#required-tests
 */
class HumanConfidenceRedeemTests extends TestCase
{
    private const SEALED = 'SEALED-RESULT-abcdefghijklmnopqrstuvwxyz0123456789';

    private const LICENSE = 'LICENSE-KEY-0123456789ABCDEF';

    /** The specification's message: Nothing in the Pipeline redeems. */
    private const NOTHING_REDEEMS =
        'No value: nothing in the Pipeline redeems the sealed result. Add a Cloud Request Engine with a License Key valid for Human Confidence, as the package documentation shows.';

    /** The specification's message: No License Key. */
    private const NO_LICENSE_KEY =
        'No value: the Cloud Request Engine has no License Key. Give it a License Key valid for Human Confidence.';

    /** The specification's message: No transaction kept for the page. */
    private const NO_TRANSACTION =
        'No value: no transaction is kept for this page. Send the sealed result once, with its page id, to the server that served the page.';

    /** The specification's message: No request made. */
    private const NO_REQUEST =
        'No value: the Cloud Request Engine made no request, because it is in a recovery period. Try again later.';

    /** The specification's message: The request failed or timed out. */
    private const REQUEST_FAILED =
        'No value: the request to the remote server failed or timed out. Check the connection to the remote server and try again.';

    /** The specification's message: HumanConfidence not covered. */
    private const NOT_COVERED =
        'No value: the License Key does not cover HumanConfidence. Use a License Key valid for Human Confidence.';

    /** The specification's message: No `humanconfidence` in the response. */
    private const NO_VALUE =
        'No value: the remote server returned no HumanConfidence. Check that the cloud endpoint supports Human Confidence.';

    /** The specification's message: `humanconfidence` not High, Medium, or Low. */
    private const NOT_A_LEVEL =
        'No value: the remote server returned a HumanConfidence this package does not know. Update the package.';

    /** The specification's message: `humanconfidencesource` not Passive or Active. */
    private const NOT_A_SOURCE =
        'No value: the remote server returned a HumanConfidenceSource this package does not know. Update the package.';

    /** The remote server's null reason for each status, as the specification gives it. */
    private const NULL_REASONS = [
        'expired' =>
            'No value: the sealed result expired. Redeem it within 10 seconds of it being made.',
        'replayed' =>
            'No value: the sealed result was replayed. Each one redeems once, so get a new one from the page.',
        'unreadable' =>
            'No value: the sealed result was unreadable. Send it exactly as the page received it, with its transaction.',
        'unconfirmed' =>
            'No value: the redemption was unconfirmed. Try again.',
    ];

    /** @var array<array<string, string>> The JSON calls made, as form fields */
    private array $calls = [];

    /** @var array<array<string, string>> The entries the pipeline logged */
    private array $logged = [];

    private string $folder = '';

    private HumanConfidenceTransactions $transactions;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
            'hc-redeem-tests-' . bin2hex(random_bytes(8));
        $this->transactions = new HumanConfidenceTransactions($this->folder);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
    }

    /**
     * An evidencekeys answer that lists query.transaction beside the usual
     * keys, as the cloud service's list does, so that a query.transaction
     * is a key the Pipeline accepts.
     */
    private static function listingTheTransaction(): callable
    {
        return static fn (): string =>
            '["header.user-agent", "query.humanconfidence", "query.transaction"]';
    }

    /**
     * A pipeline of a Cloud Request Engine and the derived cloud engine,
     * whose JSON call is answered by the function given.
     *
     * @param callable(array<string, string>): string $answer
     * @param array<string, mixed> $settings
     * @param null|callable(): string $evidenceKeys Answers the request for
     *   the accepted Evidence keys
     */
    private function pipeline(
        callable $answer,
        array $settings = [],
        ?DataKeyedCache $cache = null,
        ?callable $evidenceKeys = null,
        bool $suppress = true,
        ?FlowElement $before = null,
        ?FlowElement $after = null,
        bool $acceptsSealedResult = true
    ): Pipeline {
        $this->calls = [];
        $this->logged = [];
        $client = $this->createStub(HttpClient::class);
        $client->method('makeCloudRequest')->willReturnCallback(
            function ($type, $url, $content, $origin) use ($answer, $evidenceKeys) {
                if (stripos($url, 'accessibleProperties') !== false) {
                    return '{"Products": {"derived": {"DataTier": "tier", "Properties": [' .
                        '{"Name": "HumanConfidence", "Type": "String", "Category": "Bot"},' .
                        '{"Name": "HumanConfidenceSource", "Type": "String", "Category": "Bot"},' .
                        '{"Name": "Other", "Type": "String", "Category": "Bot"}]}}}';
                }
                if (stripos($url, 'evidencekeys') !== false) {
                    return $evidenceKeys === null
                        ? '["header.user-agent", "query.humanconfidence"]'
                        : $evidenceKeys();
                }
                parse_str((string) $content, $fields);
                $this->calls[] = $fields;

                return $answer($fields);
            }
        );

        $settings += [
            'resourceKey' => 'resource_key',
            'licenseKey' => self::LICENSE,
            'httpClient' => $client,
            'humanConfidenceTransactions' => $this->transactions,
        ];
        $engine = $acceptsSealedResult
            ? new CloudRequestEngine($settings)
            : new class ($settings) extends CloudRequestEngine {
                public function getEvidenceKeyFilter(): BasicListEvidenceKeyFilter
                {
                    return new BasicListEvidenceKeyFilter(['header.user-agent']);
                }
            };
        if ($cache !== null) {
            $engine->setCache($cache);
        }
        $logged = &$this->logged;
        $logger = new class ('trace', $logged) extends Logger {
            /** @var array<array<string, string>> */
            private array $entries;

            /**
             * @param array<array<string, string>> $entries
             */
            public function __construct(string $level, array &$entries)
            {
                parent::__construct($level);
                $this->entries = &$entries;
            }

            public function logInternal(array $log): void
            {
                $this->entries[] = $log;
            }
        };

        $builder = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
            'suppressProcessExceptions' => $suppress,
        ]))->addLogger($logger);
        if ($before !== null) {
            $builder->add($before);
        }
        $builder->add($engine)->add(new DerivedCloudEngine());
        if ($after !== null) {
            $builder->add($after);
        }

        return $builder->build();
    }

    /**
     * A page the package issued a page id and a transaction for.
     */
    private function newPage(): HumanConfidencePage
    {
        return $this->transactions->newPage();
    }

    /**
     * Processes a request whose Evidence holds the sealed result, the page
     * id given, or that of a new page the package issued, and any other
     * Evidence given. Evidence given as null is left out.
     *
     * @param array<string, null|string> $evidence
     */
    private function process(Pipeline $pipeline, array $evidence = [], ?string $pageId = null): FlowData
    {
        $evidence += [
            'header.user-agent' => 'agent',
            'query.humanconfidence' => self::SEALED,
            'query.humanconfidencepage' => $pageId ?? $this->newPage()->pageId(),
        ];
        $flowData = $pipeline->createFlowData();
        foreach ($evidence as $key => $value) {
            if ($value !== null) {
                $flowData->evidence->set($key, $value);
            }
        }
        $flowData->process();

        return $flowData;
    }

    /**
     * The transaction a page carries to the remote server, read from its
     * script's address as the remote server would read it.
     */
    private static function transactionOf(HumanConfidencePage $page): string
    {
        parse_str((string) parse_url($page->scriptUrl('https://cloud.example/api/v4', 'key'), PHP_URL_QUERY), $query);

        return (string) $query['transaction'];
    }

    /**
     * @param array<string, mixed> $derived
     * @param array<string, mixed> $more
     */
    private static function answer(array $derived, array $more = []): callable
    {
        return static fn (array $fields): string =>
            (string) json_encode(['derived' => $derived] + $more);
    }

    /**
     * @return array{0: mixed, 1: mixed} HumanConfidence and
     *   HumanConfidenceSource as read, each its no value message where it
     *   has no value
     */
    private static function read(FlowData $flowData): array
    {
        $read = [];
        foreach (['humanconfidence', 'humanconfidencesource'] as $property) {
            $value = $flowData->derived->{$property};
            $read[] = $value->hasValue ? $value->value : $value->noValueMessage;
        }

        return $read;
    }

    /**
     * A sealed result that redeems as Passive gives the Value and Passive,
     * as the response gives them.
     */
    public function testASealedResultThatRedeemsAsPassiveGivesTheValueAndPassive(): void
    {
        $this->assertRedeemsAs('Passive');
    }

    /**
     * A sealed result that redeems as Active gives the Value and Active,
     * as the response gives them.
     */
    public function testASealedResultThatRedeemsAsActiveGivesTheValueAndActive(): void
    {
        $this->assertRedeemsAs('Active');
    }

    /**
     * Each Value with the source given redeems as the response gives it,
     * through a call that names the two Properties.
     */
    private function assertRedeemsAs(string $source): void
    {
        foreach (['High', 'Medium', 'Low'] as $level) {
            $pipeline = $this->pipeline(self::answer([
                'humanconfidence' => $level,
                'humanconfidencesource' => $source,
            ]));
            $page = $this->newPage();
            $flowData = $this->process($pipeline, [], $page->pageId());
            $this->assertSame([$level, $source], self::read($flowData), $level);
            $this->assertCount(1, $this->calls, $level);
            $this->assertSame(
                'derived.HumanConfidence,derived.HumanConfidenceSource',
                $this->calls[0]['values'],
                $level
            );
            $this->assertSame(self::SEALED, $this->calls[0]['humanconfidence'], $level);
            $this->assertSame(self::transactionOf($page), $this->calls[0]['transaction'], $level);
            $this->assertSame(self::LICENSE, $this->calls[0]['license'], $level);
            // The page id is the package's own, so the call leaves it out.
            $this->assertArrayNotHasKey('humanconfidencepage', $this->calls[0], $level);
            $this->assertSame([], $flowData->errors, $level);
        }
    }

    /**
     * Each of the package's own messages for a sealed result that is not
     * redeemed is the specification's, character for character, so every
     * language gives the same text.
     */
    public function testTheMessagesAreTheSpecificationsWording(): void
    {
        $this->assertSame([
            self::NOTHING_REDEEMS,
            self::NO_LICENSE_KEY,
            self::NO_TRANSACTION,
            self::NO_REQUEST,
            self::REQUEST_FAILED,
            self::NOT_COVERED,
            self::NO_VALUE,
            self::NOT_A_LEVEL,
            self::NOT_A_SOURCE,
        ], [
            SealedHumanConfidence::MESSAGE_NOTHING_REDEEMS,
            SealedHumanConfidence::MESSAGE_NO_LICENSE_KEY,
            SealedHumanConfidence::MESSAGE_NO_TRANSACTION,
            SealedHumanConfidence::MESSAGE_NO_REQUEST,
            SealedHumanConfidence::MESSAGE_REQUEST_FAILED,
            SealedHumanConfidence::MESSAGE_NOT_COVERED,
            SealedHumanConfidence::MESSAGE_NO_VALUE,
            SealedHumanConfidence::MESSAGE_NOT_A_LEVEL,
            SealedHumanConfidence::MESSAGE_NOT_A_SOURCE,
        ]);
    }

    /**
     * Each case where the sealed result is not redeemed gives Medium, and
     * HumanConfidenceSource no value with the message for that case. The
     * read adds no error of its own.
     */
    public function testEachCaseWhereTheSealedResultIsNotRedeemedGivesMediumAndNoSource(): void
    {
        $high = self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']);
        $cases = [
            'no License Key' => [$high, ['licenseKey' => '', 'requestedProperties' => 'derived.Other'], [],
                self::NO_LICENSE_KEY],
            'the Evidence keys call failed' => [$high, ['evidenceKeys' => static function (): string {
                throw new CloudRequestException('The evidence keys were not given.', 503);
            }], [], self::REQUEST_FAILED],
            'the request failed' => [static function (): string {
                throw new CloudRequestException('The cloud service failed.', 500);
            }, [], [], self::REQUEST_FAILED],
            'the request timed out' => [static function (): string {
                throw new \Exception('Operation timed out after 2000 milliseconds');
            }, [], [], self::REQUEST_FAILED],
            'errors say not covered' => [self::answer(
                ['humanconfidence' => 'High', 'humanconfidencesource' => 'Active'],
                ['errors' => ['HumanConfidence is not covered by the credential.']]
            ), [], [], self::NOT_COVERED],
            'no derived member' => [static fn (): string => '{"device":{}}', [], [],
                self::NO_VALUE],
            'no humanconfidence' => [self::answer(['other' => 'x']), [], [],
                self::NO_VALUE],
            'null humanconfidence' => [self::answer([
                'humanconfidence' => null,
                'humanconfidencenullreason' => 'Not in the credential.',
            ]), [], [], self::NOT_A_LEVEL],
            'Unknown' => [self::answer(['humanconfidence' => 'Unknown', 'humanconfidencesource' => 'Active']), [], [],
                self::NOT_A_LEVEL],
            'a word not known' => [self::answer(['humanconfidence' => 'VeryHigh', 'humanconfidencesource' => 'Active']),
                [], [], self::NOT_A_LEVEL],
            'not a string' => [self::answer(['humanconfidence' => 3, 'humanconfidencesource' => 'Active']), [], [],
                self::NOT_A_LEVEL],
            'no source' => [self::answer(['humanconfidence' => 'High']), [], [],
                self::NOT_A_SOURCE],
            'a source not known' => [self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Unknown']),
                [], [], self::NOT_A_SOURCE],
            'a null source with no reason' => [self::answer(['humanconfidence' => 'Medium', 'humanconfidencesource' => null]),
                [], [], self::NOT_A_SOURCE],
            'not JSON' => [static fn (): string => '<html>', [], [], self::NO_VALUE],
        ];
        foreach ($cases as $name => [$answer, $settings, $evidence, $message]) {
            $evidenceKeys = $settings['evidenceKeys'] ?? null;
            unset($settings['evidenceKeys']);
            $pipeline = $this->pipeline($answer, $settings, null, $evidenceKeys);
            $flowData = $this->process($pipeline, $evidence);
            $this->assertSame(['Medium', $message], self::read($flowData), $name);
            $this->assertFalse($flowData->derived->humanconfidencesource->hasValue, $name);
            // Only the Cloud Request Engine's own failure is an error.
            $failed = in_array(
                $name,
                ['the Evidence keys call failed', 'the request failed', 'the request timed out'],
                true
            );
            $this->assertSame($failed ? ['cloud-response'] : [], array_keys($flowData->errors), $name);
        }
    }

    /**
     * Where the call fails, a reason the sealed result could not be redeemed
     * whatever the call gave comes first, in the specification's order: no
     * License Key, then no transaction kept for the page. A failed call
     * whose errors name HumanConfidence gives the reason for a License Key
     * that does not cover it.
     */
    public function testAFailedCallKeepsTheEarlierReason(): void
    {
        $failed = static function (): string {
            throw new CloudRequestException('The cloud service failed.', 500);
        };
        $cases = [
            'no License Key' => [$failed, ['licenseKey' => ''], null, self::NO_LICENSE_KEY],
            'no transaction kept' => [$failed, [], 'a page with nothing kept', self::NO_TRANSACTION],
            'errors say not covered' => [static function (): string {
                throw new CloudRequestException(
                    'Error returned from 51Degrees cloud service.',
                    403,
                    [],
                    ['HumanConfidence is not covered by the credential.']
                );
            }, [], null, self::NOT_COVERED],
        ];
        foreach ($cases as $name => [$answer, $settings, $pageId, $message]) {
            $pipeline = $this->pipeline($answer, $settings);
            $flowData = $this->process($pipeline, [], $pageId);
            $this->assertSame(['Medium', $message], self::read($flowData), $name);
            $this->assertSame(['cloud-response'], array_keys($flowData->errors), $name);
        }
    }

    /**
     * Where the Cloud Request Engine makes no JSON call for the Flow Data
     * because its call for the accepted Evidence keys failed, at build time
     * and again while processing, the reads give Medium and no source, with
     * the message that the request to the remote server failed, never the
     * one for a recovery period, and the only error is the engine's own.
     */
    public function testAFailedEvidenceKeysCallGivesMediumAndTheRequestFailedMessage(): void
    {
        $asked = 0;
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
            [],
            null,
            static function () use (&$asked): string {
                ++$asked;

                throw new CloudRequestException('The evidence keys were not given.', 503);
            }
        );
        $flowData = $this->process($pipeline);
        $this->assertSame(2, $asked);
        $this->assertSame([], $this->calls);
        $this->assertSame(['Medium', self::REQUEST_FAILED], self::read($flowData));
        $this->assertSame(['cloud-response'], array_keys($flowData->errors));
    }

    /**
     * Where the Pipeline has an element under the Cloud Request Engine's
     * Data Key that gives no response and adds no error, nothing in the
     * Pipeline redeems the sealed result. The reads give Medium and no
     * source, with the message that nothing redeems it, never the one for
     * a recovery period, and no error.
     */
    public function testACloudRequestEngineThatGivesNoResponseGivesTheNothingRedeemsMessage(): void
    {
        $pipeline = (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
            'suppressProcessExceptions' => true,
        ]))->add(new class () extends FlowElement {
            public string $dataKey = 'cloud-response';
        })->add(new DerivedCloudEngine())->build();
        $flowData = $this->process($pipeline);
        $this->assertSame(['Medium', self::NOTHING_REDEEMS], self::read($flowData));
        $this->assertFalse($flowData->derived->humanconfidencesource->hasValue);
        $this->assertSame([], $flowData->errors);
    }

    /**
     * A Pipeline of the derived cloud engine alone, with no Cloud Request
     * Engine. Exceptions aren't suppressed, so an error would throw.
     */
    private static function pipelineWithoutCloudRequestEngine(DerivedCloudEngine $engine): Pipeline
    {
        return (new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
            'suppressProcessExceptions' => false,
        ]))->add($engine)->build();
    }

    /**
     * Without a Cloud Request Engine nothing is redeemed. The derived cloud
     * engine can still be added, and a request that carries a sealed
     * result reads Medium, and HumanConfidenceSource no value with the
     * message that says so, through every way of reading, with no
     * error and no cloud request.
     */
    public function testThePipelineHasNoCloudRequestEngine(): void
    {
        $engine = new DerivedCloudEngine();
        $pipeline = self::pipelineWithoutCloudRequestEngine($engine);
        $this->assertSame(
            ['humanconfidence', 'humanconfidencesource'],
            array_keys($engine->getProperties())
        );
        foreach (['query.humanconfidence', 'Query.HumanConfidence'] as $key) {
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            $flowData->evidence->set($key, self::SEALED);
            $flowData->evidence->set('query.humanconfidencepage', $this->newPage()->pageId());
            $flowData->process();

            $this->assertSame([], $flowData->errors, $key);
            $this->assertNull($flowData->tryGet(Constants::DATA_KEY), $key);
            $message = self::NOTHING_REDEEMS;
            $this->assertSame(['Medium', $message], self::read($flowData), $key);
            $data = $flowData->get('derived');
            $this->assertSame('Medium', $data->get('HumanConfidence')->value, $key);
            $this->assertSame($message, $data->get('HumanConfidenceSource')->noValueMessage, $key);
            $this->assertSame('Medium', $data->getAsString('humanconfidence'), $key);
            $this->assertSame('Medium', $flowData->getFromElement($engine)->humanconfidence->value, $key);
            $this->assertSame(
                ['humanconfidence' => 'Medium', 'humanconfidencesource' => $message],
                array_map(
                    static fn ($value) => $value->hasValue ? $value->value : $value->noValueMessage,
                    $data->asDictionary()
                ),
                $key
            );
            $this->assertSame('Medium', $flowData->getWhere('name', 'HumanConfidence')['humanconfidence']->value, $key);
            $this->assertFalse(
                $flowData->getWhere('name', 'HumanConfidenceSource')['humanconfidencesource']->hasValue,
                $key
            );
        }
    }

    /**
     * Without a Cloud Request Engine, a request that carries no sealed
     * result, or an empty one, gives the two Properties with no value and
     * the reason, never a level, and adds no error.
     */
    public function testWithNoCloudRequestEngineARequestWithoutASealedResultGivesNoValue(): void
    {
        $pipeline = self::pipelineWithoutCloudRequestEngine(new DerivedCloudEngine());
        $requests = [
            'no humanconfidence' => [],
            'an empty one' => ['query.humanconfidence' => ''],
            'one under another key' => ['header.humanconfidence' => self::SEALED],
        ];
        foreach ($requests as $name => $evidence) {
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            foreach ($evidence as $key => $value) {
                $flowData->evidence->set($key, $value);
            }
            $flowData->process();

            $this->assertSame([], $flowData->errors, $name);
            foreach (['HumanConfidence', 'HumanConfidenceSource'] as $property) {
                $value = $flowData->derived->{strtolower($property)};
                $this->assertFalse($value->hasValue, "$name $property");
                $this->assertSame(
                    sprintf(DerivedCloudEngine::NO_CLOUD_REQUEST_ENGINE_MESSAGE, $property),
                    $value->noValueMessage,
                    "$name $property"
                );
            }
        }
    }

    public function testAReadAfterAFailedRequestDoesNotThrowWhereExceptionsAreNotSuppressed(): void
    {
        $pipeline = $this->pipeline(static function (): string {
            throw new CloudRequestException('The cloud service failed.', 500);
        }, [], null, null, false);
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('query.humanconfidence', self::SEALED);
        $flowData->evidence->set('query.humanconfidencepage', $this->newPage()->pageId());
        try {
            $flowData->process();
            $this->fail('The failed request was not raised.');
        } catch (CloudRequestException $e) {
            // The Cloud Request Engine's error, raised as for any request.
        }
        $this->assertSame(['Medium', self::REQUEST_FAILED], self::read($flowData));
        $this->assertSame(['cloud-response'], array_keys($flowData->errors));
    }

    public function testThePageIdIsNeverSent(): void
    {
        $keys = ['query.humanconfidencepage', 'cookie.humanconfidencepage', 'header.HumanConfidencePage', 'humanconfidencepage'];
        foreach ($keys as $key) {
            foreach (['with a sealed result' => self::SEALED, 'without a sealed result' => null] as $case => $sealed) {
                $this->calls = [];
                $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']));
                $flowData = $this->process($pipeline, [
                    'query.humanconfidence' => $sealed,
                    $key => 'page-id',
                ]);
                $name = "$key $case";
                $this->assertCount(1, $this->calls, $name);
                foreach ($this->calls[0] as $field => $value) {
                    $this->assertNotSame('humanconfidencepage', strtolower((string) $field), $name);
                    $this->assertNotSame('page-id', $value, $name);
                }
                $this->assertSame([], $flowData->errors, $name);
            }
        }
    }

    public function testTheEvidenceKeysAreMatchedInAnyCase(): void
    {
        $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']));
        $flowData = $this->process($pipeline, [
            'query.humanconfidence' => null,
            'query.HumanConfidence' => self::SEALED,
        ]);
        $this->assertSame(['Low', 'Active'], self::read($flowData));
        $this->assertCount(1, $this->calls);
    }

    public function testWithoutALicenseKeyTheSealedResultIsNotSent(): void
    {
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
            ['licenseKey' => '']
        );
        $this->process($pipeline);
        $this->assertArrayNotHasKey('humanconfidence', $this->calls[0]);
        $this->assertArrayNotHasKey('transaction', $this->calls[0]);
    }

    public function testTheLicenseKeyIsNeverTakenFromEvidence(): void
    {
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
            ['licenseKey' => '']
        );
        $flowData = $this->process($pipeline, [
            'query.license' => 'FROM-THE-QUERY',
            'header.licence' => 'FROM-A-HEADER',
        ]);
        $this->assertSame(['Medium', self::NO_LICENSE_KEY], self::read($flowData));
        $this->assertArrayNotHasKey('humanconfidence', $this->calls[0]);
        $this->assertArrayNotHasKey('license', $this->calls[0]);
        $this->assertArrayNotHasKey('licence', $this->calls[0]);

        $configured = $this->pipeline(self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']));
        $this->process($configured, ['query.license' => 'FROM-THE-QUERY']);
        $this->assertSame(self::LICENSE, $this->calls[0]['license']);
    }

    public function testWithoutAKeptTransactionForThePageTheSealedResultIsNotSentAndReadsMedium(): void
    {
        $taken = $this->newPage();
        HumanConfidenceTransactionsTests::take($this->transactions, $taken->pageId());
        $expired = new HumanConfidenceTransactions($this->folder, 1);
        $old = $expired->newPage();
        foreach (glob($this->folder . DIRECTORY_SEPARATOR . '*.transaction') ?: [] as $file) {
            touch($file, time() - 5);
        }
        // Each would redeem as High if the sealed result were sent.
        $cases = [
            'no page id' => ['', $this->transactions],
            'an unknown page id' => ['unknown-page', $this->transactions],
            'a page id whose transaction was taken' => [$taken->pageId(), $this->transactions],
            'a page id whose transaction expired' => [$old->pageId(), $expired],
        ];
        foreach ($cases as $name => [$pageId, $transactions]) {
            $pipeline = $this->pipeline(
                self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
                ['humanConfidenceTransactions' => $transactions]
            );
            $flowData = $this->process($pipeline, [
                'query.humanconfidencepage' => $pageId === '' ? null : $pageId,
                'query.transaction' => 'FROM-THE-PAGE',
            ], $pageId);
            $this->assertSame(['Medium', self::NO_TRANSACTION], self::read($flowData), $name);
            $this->assertCount(1, $this->calls, $name);
            foreach (array_keys($this->calls[0]) as $field) {
                $this->assertNotContains(
                    strtolower((string) $field),
                    ['humanconfidence', 'humanconfidencepage', 'transaction', 'challenge'],
                    $name
                );
            }
            $this->assertStringNotContainsString(self::SEALED, http_build_query($this->calls[0]), $name);
            $this->assertStringNotContainsStringIgnoringCase(
                'HumanConfidence',
                (string) ($this->calls[0]['values'] ?? ''),
                $name
            );
            $this->assertSame([], $flowData->errors, $name);
        }
    }

    public function testAKeptTransactionRedeemsOnceAndThePageIdThenReadsMedium(): void
    {
        $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']));
        $page = $this->newPage();
        $first = $this->process($pipeline, [], $page->pageId());
        $this->assertSame(self::transactionOf($page), $this->calls[0]['transaction']);
        $this->assertSame(['High', 'Active'], self::read($first));

        $second = $this->process($pipeline, [], $page->pageId());
        $this->assertArrayNotHasKey('humanconfidence', $this->calls[1]);
        $this->assertArrayNotHasKey('transaction', $this->calls[1]);
        $this->assertSame(['Medium', self::NO_TRANSACTION], self::read($second));
    }

    public function testTwoPagesInOneSessionEachRedeemTheirOwnSealedResult(): void
    {
        // The remote server redeems a sealed result only with the
        // transaction it was made for.
        $pipeline = $this->pipeline(static fn (array $fields): string => (string) json_encode([
            'derived' => [
                'humanconfidence' => ($fields['humanconfidence'] ?? '') === 'SEALED-FOR-' . ($fields['transaction'] ?? '')
                    ? 'High'
                    : 'Medium',
                'humanconfidencesource' => ($fields['humanconfidence'] ?? '') === 'SEALED-FOR-' . ($fields['transaction'] ?? '')
                    ? 'Active'
                    : null,
            ],
        ]));
        $older = $this->newPage();
        $newer = $this->newPage();
        $this->assertNotSame($older->pageId(), $newer->pageId());
        $session = ['query.session-id' => 'one-session-for-both-tabs'];

        // The newer page redeems first, and the older one can still redeem.
        foreach (['newer' => $newer, 'older' => $older] as $name => $page) {
            $flowData = $this->process($pipeline, $session + [
                'query.humanconfidence' => 'SEALED-FOR-' . self::transactionOf($page),
            ], $page->pageId());
            $this->assertSame(['High', 'Active'], self::read($flowData), $name);
            $this->assertSame(self::transactionOf($page), end($this->calls)['transaction'], $name);
        }
        $this->assertCount(2, $this->calls);
    }

    public function testTwoReadsMakeOneRequest(): void
    {
        $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']));
        $flowData = $this->process($pipeline);
        $this->assertSame(['High', 'Active'], self::read($flowData));
        $this->assertSame(['High', 'Active'], self::read($flowData));
        $this->assertCount(1, $this->calls);
    }

    public function testARequestWithASealedResultIsNeitherStoredNorServedFromACache(): void
    {
        $cache = new class extends DataKeyedCache {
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
        };
        $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']), [], $cache);
        // The Evidence the engine accepts is the same both times, so a cache
        // would serve the second.
        $first = $this->process($pipeline);
        $second = $this->process($pipeline);
        $this->assertCount(2, $this->calls);
        $this->assertSame(['High', 'Active'], self::read($first));
        $this->assertSame(['High', 'Active'], self::read($second));
        $this->assertSame([], $cache->entries);

        // A request without a sealed result is cached as before.
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();
        $this->assertCount(1, $cache->entries);
    }

    /**
     * A cache set on the derived cloud engine is ignored, as on every cloud
     * engine, so it never serves a Value redeemed for one request to
     * another, nor serves a sealed request a Value cached for another. Its
     * cache key would hold no Evidence, so every request would share one
     * entry.
     */
    public function testACacheOnTheDerivedCloudEngineIsIgnored(): void
    {
        $cache = new class extends DataKeyedCache {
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
        };
        $pipeline = $this->pipeline(static fn (array $fields): string => (string) json_encode([
            'derived' => isset($fields['humanconfidence'])
                ? ['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']
                : ['humanconfidence' => 'Low', 'humanconfidencesource' => 'Passive'],
        ]));
        foreach ($pipeline->flowElements as $element) {
            if ($element instanceof DerivedCloudEngine) {
                $element->setCache($cache);
            }
        }

        $redeemed = $this->process($pipeline);
        $this->assertSame(['High', 'Active'], self::read($redeemed));
        $this->assertSame([], $cache->entries);

        // No transaction is kept for this page, so nothing is redeemed.
        $notKept = $this->process($pipeline, [], 'a page with nothing kept');
        $this->assertSame(['Medium', self::NO_TRANSACTION], self::read($notKept));

        // Nor is a request without a sealed result cached.
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();
        $this->assertSame(['Low', 'Passive'], self::read($flowData));
        $this->assertSame([], $cache->entries);

        // A sealed request isn't served what that request cached.
        $again = $this->process($pipeline);
        $this->assertSame(['High', 'Active'], self::read($again));
    }

    public function testTheCallHoldsOnlyTheKeptTransaction(): void
    {
        $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']));
        $page = $this->newPage();
        // One prefix other than query for each name, as two would raise
        // the engine's warning about conflicting Evidence.
        $flowData = $this->process($pipeline, [
            'server.transaction' => 'FROM-THE-SERVER',
            'query.Transaction' => 'FROM-THE-QUERY',
            'cookie.challenge' => 'FROM-A-COOKIE',
            'query.CHALLENGE' => 'FROM-THE-QUERY-TOO',
        ], $page->pageId());
        $this->assertSame(['High', 'Active'], self::read($flowData));
        $transactions = [];
        foreach ($this->calls[0] as $name => $value) {
            if (in_array(strtolower((string) $name), ['transaction', 'challenge'], true)) {
                $transactions[$name] = $value;
            }
        }
        $this->assertSame(['transaction' => self::transactionOf($page)], $transactions);
    }

    public function testTheCallNamesHumanConfidenceAndTheReportIsForTheConfiguredList(): void
    {
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
            ['requestedProperties' => ['derived.Other']]
        );
        $this->process($pipeline);
        $this->assertSame(
            'derived.Other,derived.HumanConfidence,derived.HumanConfidenceSource',
            $this->calls[0]['values']
        );
        $reported = array_filter(
            $this->logged,
            static fn (array $entry): bool => stripos($entry['message'], 'derived.') !== false
        );
        // derived.Other is not in the answer, so it alone is reported.
        $this->assertCount(1, $reported);
        $this->assertStringContainsString('derived.Other', reset($reported)['message']);
        $this->assertStringNotContainsStringIgnoringCase('HumanConfidence', reset($reported)['message']);

        $named = $this->pipeline(
            self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
            ['requestedProperties' => 'derived.humanconfidence']
        );
        $this->process($named);
        $this->assertSame('derived.humanconfidence,derived.HumanConfidenceSource', $this->calls[0]['values']);
    }

    /**
     * The required test that no log entry or error message holds the sealed
     * result, the License Key, or the transaction. The engine uses the real
     * HTTP client, and a local server stands in for a cloud service that
     * echoes all three back, as they are, URL-encoded, as JSON writes them,
     * and cut short, in a refusal and in its warnings. The Pipeline logs to
     * a file through the core logger at trace level, and the test reads
     * that file, every PHP warning raised, and every error the Flow Data
     * holds.
     */
    public function testNoLogOrErrorHoldsTheSealedResultTheLicenseKeyOrTheTransaction(): void
    {
        $sealed = 'SEALED+Result/' . self::SEALED . '==';
        $server = self::startEchoingCloud($this->folder . '-cloud');
        $logFile = $this->folder . '-cloud' . DIRECTORY_SEPARATOR . 'pipeline.log';
        try {
            $engine = new CloudRequestEngine([
                'resourceKey' => 'resource_key',
                'licenseKey' => self::LICENSE,
                'cloudEndPoint' => $server['url'],
                'humanConfidenceTransactions' => $this->transactions,
            ]);
            $pipeline = (new PipelineBuilder([
                'addJavaScriptBuilder' => false,
                'useSetHeaderProperties' => false,
                'suppressProcessExceptions' => true,
            ]))->addLogger(new Logger('trace', [Logger::FILE_SETTING => $logFile]))
                ->add($engine)->add(new DerivedCloudEngine())->build();
            $page = $this->newPage();
            $kept = self::transactionOf($page);
            // The engine raises a warning where two Evidence values conflict.
            $texts = [];
            set_error_handler(static function (int $level, string $message) use (&$texts): bool {
                $texts[] = $message;

                return true;
            });
            try {
                $flowData = $this->process($pipeline, [
                    'query.humanconfidence' => $sealed,
                    'header.transaction' => 'TRANSACTION-ONE',
                    'server.transaction' => 'TRANSACTION-TWO',
                    'header.humanconfidence' => $sealed,
                    'server.humanconfidence' => $sealed,
                ], $page->pageId());
            } finally {
                restore_error_handler();
            }
            $log = is_file($logFile) ? (string) file_get_contents($logFile) : '';
        } finally {
            self::stopEchoingCloud($server);
        }

        $this->assertNotEmpty($texts);
        $this->assertSame(['Medium', self::REQUEST_FAILED], self::read($flowData));
        // The refusal and the echoed warnings were logged, so the file holds
        // what the cloud service sent back.
        $this->assertStringContainsString('[error]', $log);
        $this->assertStringContainsString('[warning]', $log);
        $this->assertStringContainsString('Refused', $log);
        $texts[] = $log;
        foreach ($flowData->errors as $error) {
            $texts[] = $error->getMessage();
            if ($error instanceof CloudRequestException) {
                $texts = array_merge($texts, $error->errors, $error->warnings);
            }
        }
        $forbidden = [];
        foreach ([$sealed, self::LICENSE, $kept] as $secret) {
            $forbidden[] = $secret;
            $forbidden[] = rawurlencode($secret);
            $forbidden[] = urlencode($secret);
            $forbidden[] = substr((string) json_encode($secret), 1, -1);
            $forbidden[] = substr($secret, 3, 16);
        }
        // The last four characters a License Key used to be masked to.
        $forbidden[] = substr(self::LICENSE, -4);
        foreach ($texts as $text) {
            foreach ($forbidden as $part) {
                $this->assertStringNotContainsString($part, $text);
            }
            $this->assertStringNotContainsString('TRANSACTION-', $text);
        }
    }

    /**
     * Starts a local server, in a new folder, that answers the discovery
     * requests as a cloud service does, and refuses each JSON call with
     * status 400, echoing the humanconfidence, transaction, and license
     * fields back as they are, URL-encoded, and cut short, both in its body,
     * which JSON writes with escaped slashes, and in its warnings.
     *
     * @return array{process: resource, url: string, folder: string}
     */
    private static function startEchoingCloud(string $folder): array
    {
        mkdir($folder);
        $router = $folder . DIRECTORY_SEPARATOR . 'router.php';
        file_put_contents($router, <<<'PHP'
<?php
header('Content-Type: application/json');
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (stripos($path, 'accessibleProperties') !== false) {
    echo '{"Products": {"derived": {"DataTier": "tier", "Properties": [' .
        '{"Name": "HumanConfidence", "Type": "String", "Category": "Bot"},' .
        '{"Name": "HumanConfidenceSource", "Type": "String", "Category": "Bot"}]}}}';
    return;
}
if (stripos($path, 'evidencekeys') !== false) {
    echo '["header.user-agent", "query.humanconfidence", "query.humanconfidencepage"]';
    return;
}
parse_str((string) file_get_contents('php://input'), $fields);
$echo = [];
foreach (['humanconfidence', 'transaction', 'license'] as $name) {
    $value = (string) ($fields[$name] ?? '');
    $echo[] = $name . '=' . $value . ' ' . rawurlencode($value) . ' ' .
        urlencode($value) . ' ' . substr($value, 3, 16);
}
http_response_code(400);
echo json_encode([
    'detail' => 'Refused ' . implode('; ', $echo),
    'warnings' => ['Saw ' . implode('; ', $echo)],
]);
PHP
        );

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::fail('No free port: ' . $errstr);
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $serverLog = $folder . DIRECTORY_SEPARATOR . 'server.log';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
            $pipes
        );
        if (!is_resource($process)) {
            self::fail('The local server could not be started.');
        }
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $connection = PhpMessage::take(static function () use ($port) {
                return fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            });
            if ($connection !== false) {
                fclose($connection);

                return ['process' => $process, 'url' => 'http://127.0.0.1:' . $port . '/', 'folder' => $folder];
            }
            usleep(100000);
        }
        self::fail('The local server did not start. ' .
            (is_readable($serverLog) ? (string) file_get_contents($serverLog) : ''));
    }

    /**
     * Stops the local server and removes its folder.
     *
     * @param array{process: resource, url: string, folder: string} $server
     */
    private static function stopEchoingCloud(array $server): void
    {
        proc_terminate($server['process']);
        proc_close($server['process']);
        foreach (glob($server['folder'] . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            PhpMessage::take(static function () use ($file) {
                return unlink($file);
            });
        }
        PhpMessage::take(static function () use ($server) {
            return rmdir($server['folder']);
        });
    }

    /**
     * Only query.humanconfidence carries a sealed result. A humanconfidence
     * under any other key is never redeemed, so the call leaves it out, and
     * any transaction or challenge from the request with it, as the page
     * chose those. The kept transaction stays kept.
     */
    public function testAHumanConfidenceUnderAnotherKeyIsNotSent(): void
    {
        $keys = [
            'header.humanconfidence',
            'Header.HumanConfidence',
            'cookie.humanconfidence',
            'server.humanconfidence',
            'humanconfidence',
        ];
        foreach ($keys as $key) {
            $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']));
            $page = $this->newPage();
            $flowData = $this->process($pipeline, [
                'query.humanconfidence' => null,
                $key => 'sealed-' . self::transactionOf($page),
                'query.transaction' => 'FROM-THE-QUERY',
                'header.challenge' => 'FROM-A-HEADER',
            ], $page->pageId());
            $this->assertCount(1, $this->calls, $key);
            $left = array_values(array_filter(
                array_map('strtolower', array_map('strval', array_keys($this->calls[0]))),
                static fn (string $name): bool => in_array($name, ['humanconfidence', 'transaction', 'challenge'], true)
            ));
            $this->assertSame([], $left, $key);
            $this->assertStringNotContainsString('sealed-', http_build_query($this->calls[0]), $key);
            $this->assertSame([], $flowData->errors, $key);
        }
    }

    /**
     * A humanconfidence under another key is neither sent nor cached, so it
     * is never kept in a cache key either, by the Cloud Request Engine or
     * by the derived cloud engine.
     */
    public function testAHumanConfidenceUnderAnotherKeyIsNeverCached(): void
    {
        $newCache = static fn (): DataKeyedCache => new class extends DataKeyedCache {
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
        };
        $requestCache = $newCache();
        $derivedCache = $newCache();
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Passive']),
            [],
            $requestCache,
            static fn (): string => '["header.user-agent", "header.humanconfidence", "query.humanconfidence"]'
        );
        foreach ($pipeline->flowElements as $element) {
            if ($element instanceof DerivedCloudEngine) {
                $element->setCache($derivedCache);
            }
        }
        foreach (['first', 'second'] as $request) {
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            $flowData->evidence->set('header.humanconfidence', 'SEALED-IN-A-HEADER');
            $flowData->process();
            $this->assertSame(['Low', 'Passive'], self::read($flowData), $request);
        }
        $this->assertCount(2, $this->calls);
        $this->assertSame([], $requestCache->entries);
        $this->assertSame([], $derivedCache->entries);
    }

    /**
     * An empty humanconfidence under another key is no sealed result, so
     * the call is made as before, without the empty humanconfidence.
     */
    public function testAnEmptyHumanConfidenceUnderAnotherKeyChangesNothing(): void
    {
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']),
            [],
            null,
            self::listingTheTransaction()
        );
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->evidence->set('cookie.humanconfidence', '');
        $flowData->evidence->set('query.transaction', 'T');
        $flowData->evidence->set('header.challenge', 'C');
        $flowData->process();
        $this->assertSame('T', $this->calls[0]['transaction']);
        $this->assertSame('C', $this->calls[0]['challenge']);
        $this->assertArrayNotHasKey('humanconfidence', $this->calls[0]);
    }

    /**
     * Values of query.humanconfidence that are empty or only white space,
     * as .NET's String.IsNullOrWhiteSpace sees them, by name.
     *
     * @return array<string, string>
     */
    private static function blankValues(): array
    {
        return [
            'one space' => ' ',
            'a tab and a space' => "\t ",
            'other Unicode white space' => "\u{00A0}\u{2003}\u{3000}\u{0085}\u{2028}",
        ];
    }

    /**
     * A blank humanconfidence carries no sealed result. It is not sent, the
     * page's transaction is neither sent nor taken, and the two Properties
     * read as for a request without a sealed result. A real sealed result
     * on the same page then redeems with that transaction.
     */
    public function testABlankHumanConfidenceIsNotASealedResult(): void
    {
        $answer = self::answer([
            'humanconfidence' => 'High',
            'humanconfidencesource' => 'Passive',
        ]);
        $pipeline = $this->pipeline($answer);
        $without = $this->process($pipeline, ['query.humanconfidence' => null]);
        $this->assertSame(['High', 'Passive'], self::read($without));

        foreach (self::blankValues() as $case => $blank) {
            $pipeline = $this->pipeline($answer);
            $page = $this->newPage();
            $flowData = $this->process($pipeline, ['query.humanconfidence' => $blank], $page->pageId());
            $this->assertCount(1, $this->calls, $case);
            $this->assertArrayNotHasKey('humanconfidence', $this->calls[0], $case);
            $this->assertArrayNotHasKey('transaction', $this->calls[0], $case);
            $this->assertArrayNotHasKey('values', $this->calls[0], $case);
            $this->assertSame(self::read($without), self::read($flowData), $case);
            $this->assertSame([], $flowData->errors, $case);

            // The page's transaction is still kept, so its sealed result
            // redeems.
            $sealed = $this->process($pipeline, [], $page->pageId());
            $this->assertSame(self::SEALED, $this->calls[1]['humanconfidence'], $case);
            $this->assertSame(self::transactionOf($page), $this->calls[1]['transaction'], $case);
            $this->assertSame(['High', 'Passive'], self::read($sealed), $case);
        }
    }

    /**
     * White space is what .NET's Char.IsWhiteSpace gives true for, so a
     * zero width space, a byte order mark, and a NUL are not white space.
     */
    public function testBlankIsDecidedAsTheCloudServiceDecidesIt(): void
    {
        foreach (self::blankValues() + ['empty' => ''] as $case => $blank) {
            $this->assertTrue(SealedHumanConfidence::isBlank($blank), $case);
        }
        $notBlank = [
            'a sealed result' => self::SEALED,
            'a zero width space' => "\u{200B}",
            'a byte order mark' => "\u{FEFF}",
            'a NUL' => "\0",
            'a letter in white space' => " \tx ",
        ];
        foreach ($notBlank as $case => $value) {
            $this->assertFalse(SealedHumanConfidence::isBlank($value), $case);
        }
    }

    /**
     * The Cloud Request Engine accepts the sealed result and its page id, in
     * any letter case, so it redeems whatever the cloud service lists. Neither
     * is in its cache key, and the derived cloud engine accepts no Evidence.
     *
     * @see https://github.com/51Degrees/specifications/blob/3e83bc71b118402bc37299dd5de10366f23b1d05/pipeline-specification/features/human-confidence.md#redeeming-through-the-json-call
     */
    public function testASealedResultTheCloudServiceDoesNotListIsRedeemed(): void
    {
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
            [],
            null,
            static fn (): string => '["header.user-agent"]'
        );
        $page = $this->newPage();
        $flowData = $this->process($pipeline, [], $page->pageId());
        $this->assertCount(1, $this->calls);
        $this->assertSame(self::SEALED, $this->calls[0]['humanconfidence']);
        $this->assertSame(self::transactionOf($page), $this->calls[0]['transaction']);
        $this->assertArrayNotHasKey('humanconfidencepage', $this->calls[0]);
        $this->assertSame(['High', 'Active'], self::read($flowData));
        $engine = $pipeline->getElement(Constants::DATA_KEY);
        $derived = $pipeline->getElement('derived');
        foreach (['query.humanconfidence', 'query.humanconfidencepage', 'Query.HumanConfidence'] as $key) {
            $this->assertTrue($engine->filterEvidenceKey($key), $key);
            $this->assertFalse($derived->filterEvidenceKey($key), $key);
        }
        $this->assertSame(
            [],
            preg_grep('/^query\\.humanconfidence/i', array_keys($engine->filterEvidence($flowData)))
        );
    }

    /**
     * With a License Key and no kept transaction, the message is about the
     * transaction though the cloud service doesn't list the sealed result.
     */
    public function testASealedResultTheCloudServiceDoesNotListNeedsAKeptTransaction(): void
    {
        $pipeline = $this->pipeline(self::answer([]), [], null, static fn (): string => '["header.user-agent"]');
        $flowData = $this->process($pipeline, [], 'no-such-page');
        $this->assertCount(1, $this->calls);
        $this->assertArrayNotHasKey('humanconfidence', $this->calls[0]);
        $this->assertSame(['Medium', self::NO_TRANSACTION], self::read($flowData));
    }

    /**
     * Where no element in the Pipeline accepts query.humanconfidence, the
     * call carries neither the sealed result nor a transaction, the page's
     * transaction stays kept, and the sealed result reads Medium as not
     * sent.
     */
    public function testWhereNoElementAcceptsTheSealedResultTheTransactionStaysKept(): void
    {
        $pipeline = $this->pipeline(
            self::answer(['humanconfidence' => 'High', 'humanconfidencesource' => 'Active']),
            [],
            null,
            static fn (): string => '["header.user-agent"]',
            true,
            null,
            null,
            false
        );
        $page = $this->newPage();
        $flowData = $this->process($pipeline, [], $page->pageId());
        $this->assertCount(1, $this->calls);
        $this->assertArrayNotHasKey('humanconfidence', $this->calls[0]);
        $this->assertArrayNotHasKey('transaction', $this->calls[0]);
        $this->assertFalse($flowData->get(Constants::DATA_KEY)->sealedResultSent());
        $this->assertSame(['Medium', self::NOTHING_REDEEMS], self::read($flowData));
        $this->assertSame(
            self::transactionOf($page),
            HumanConfidenceTransactionsTests::take($this->transactions, $page->pageId())
        );
    }

    /**
     * A real sealed result is sent with the page's transaction, which is
     * then no longer kept, and gives the redeemed Value and source.
     */
    public function testARealSealedResultIsSentAndTakesThePagesTransaction(): void
    {
        $pipeline = $this->pipeline(self::answer([
            'humanconfidence' => 'High',
            'humanconfidencesource' => 'Passive',
        ]));
        $page = $this->newPage();
        $flowData = $this->process($pipeline, [], $page->pageId());
        $this->assertCount(1, $this->calls);
        $this->assertSame(self::SEALED, $this->calls[0]['humanconfidence']);
        $this->assertSame(self::transactionOf($page), $this->calls[0]['transaction']);
        $this->assertNull(HumanConfidenceTransactionsTests::take($this->transactions, $page->pageId()));
        $this->assertSame(['High', 'Passive'], self::read($flowData));
    }

    /**
     * A list has values of its own too, so a request with one isn't cached,
     * and a list of blank values is as no value.
     */
    public function testARequestWithAListOfValuesIsNotCached(): void
    {
        foreach (['humanconfidence', 'transaction', 'challenge'] as $field) {
            foreach ([[['a', 'b'], 2], [['', 'b'], 2], [['', ' '], 1]] as [$list, $calls]) {
                $this->calls = [];
                $cache = new class extends DataKeyedCache {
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
                };
                $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']), [], $cache);
                $evidence = ['query.humanconfidence' => null];
                $evidence['query.' . $field] = $list;
                $this->process($pipeline, $evidence, 'no-such-page');
                $this->process($pipeline, $evidence, 'no-such-page');
                $case = $field . ' ' . json_encode($list);
                $this->assertCount($calls, $this->calls, $case);
                $this->assertSame($calls === 1, $cache->entries !== [], $case);
                foreach ($this->calls as $call) {
                    $this->assertArrayNotHasKey($field, $call, $case);
                }
            }
        }
    }

    /**
     * A blank humanconfidence makes no request bypass the cache, as for a
     * request without a sealed result, where no transaction is kept for its
     * page.
     */
    public function testARequestWithABlankHumanConfidenceUsesTheCache(): void
    {
        foreach (self::blankValues() as $case => $blank) {
            $cache = new class extends DataKeyedCache {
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
            };
            $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']), [], $cache);
            $this->process($pipeline, ['query.humanconfidence' => $blank], 'no-such-page');
            $this->process($pipeline, ['query.humanconfidence' => $blank], 'another-page');
            $this->assertCount(1, $this->calls, $case);
            $this->assertNotSame([], $cache->entries, $case);
        }
    }

    /**
     * The texts of the errors the Flow Data holds, with their errors and
     * warnings lists, and of the entries the pipeline logged.
     *
     * @return array<string>
     */
    private function messages(FlowData $flowData): array
    {
        $texts = [];
        foreach ($flowData->errors as $error) {
            $texts[] = $error->getMessage();
            if ($error instanceof CloudRequestException) {
                $texts = array_merge($texts, $error->errors, $error->warnings);
            }
        }
        foreach ($this->logged as $entry) {
            $texts[] = $entry['message'];
        }

        return $texts;
    }

    /**
     * No message the engine builds holds any part of the License Key, on a
     * request with no sealed result too. The key is hidden whole, also
     * where the HTTP client already masked a license= value to its last
     * four characters.
     */
    public function testNoMessageHoldsAnyPartOfTheLicenseKeyWithoutASealedResult(): void
    {
        $pipeline = $this->pipeline(static function (array $fields): string {
            throw new CloudRequestException(
                LicenseKey::maskQuery('Not valid: ?license=' . $fields['license']) .
                    ' or ' . $fields['license'],
                400,
                [],
                ['Bad key ' . $fields['license']],
                ['Saw ' . $fields['license']]
            );
        });
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();

        $texts = $this->messages($flowData);
        $this->assertNotEmpty($flowData->errors);
        foreach ($texts as $text) {
            $this->assertStringNotContainsString(substr(self::LICENSE, -4), $text);
        }
        $this->assertStringContainsString('(hidden)', implode("\n", $texts));
    }

    /**
     * No message holds the sealed result, the transaction, or the License
     * Key as a form body or address would carry it, as JSON would write
     * it, or cut short, as a cloud service message might echo it.
     */
    public function testNoMessageHoldsTheSealedResultTheTransactionOrTheKeyEncodedOrInPart(): void
    {
        $sealed = 'SeAlEd+Result/With=Signs-0123456789abcdefghij';
        $pipeline = $this->pipeline(static function (array $fields): string {
            $sealed = $fields['humanconfidence'];
            $echo = 'Refused ' . rawurlencode($sealed) . ' and ' . urlencode($sealed) .
                ' and ' . substr((string) json_encode($sealed), 1, -1) .
                ' and ' . substr($sealed, 5, 20) .
                ' with ' . substr($fields['transaction'], 3, 20) .
                ' for ' . substr($fields['license'], 2, 14) . '.';
            throw new CloudRequestException($echo, 400, [], [$echo], [$echo]);
        });
        $page = $this->newPage();
        $kept = self::transactionOf($page);
        $flowData = $this->process($pipeline, ['query.humanconfidence' => $sealed], $page->pageId());

        $texts = $this->messages($flowData);
        $this->assertNotEmpty($flowData->errors);
        $this->assertStringContainsString('Refused [withheld]', implode("\n", $texts));
        $forbidden = [
            $sealed,
            rawurlencode($sealed),
            urlencode($sealed),
            substr((string) json_encode($sealed), 1, -1),
            substr($sealed, 5, 20),
            substr($kept, 3, 20),
            substr(self::LICENSE, 2, 14),
        ];
        foreach ($texts as $text) {
            foreach ($forbidden as $part) {
                $this->assertStringNotContainsString($part, $text);
            }
        }
    }

    /**
     * A humanconfidence under a key other than query.humanconfidence is
     * never sent, and no message holds it either, as in the warning about
     * conflicting Evidence where another key holds the same value.
     */
    public function testNoMessageHoldsAHumanConfidenceUnderAnotherKey(): void
    {
        $sealed = 'SEALED-UNDER-A-HEADER-0123456789';
        $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']));
        $texts = [];
        set_error_handler(static function (int $level, string $message) use (&$texts): bool {
            $texts[] = $message;

            return true;
        });
        try {
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            $flowData->evidence->set('header.humanconfidence', $sealed);
            $flowData->evidence->set('server.x-copy', 'from the server');
            $flowData->evidence->set('header.x-copy', $sealed);
            $flowData->process();
        } finally {
            restore_error_handler();
        }
        $texts = array_merge($texts, $this->messages($flowData));
        $this->assertNotEmpty($texts);
        foreach ($texts as $text) {
            $this->assertStringNotContainsString($sealed, $text);
            $this->assertStringNotContainsString(substr($sealed, 4, 14), $text);
        }
    }

    /**
     * The License Key is hidden whole with a sealed result that is part of
     * it, as each is looked for in the message as it came.
     */
    public function testTheLicenseKeyIsHiddenWithASealedResultThatIsPartOfIt(): void
    {
        $pipeline = $this->pipeline(static function (array $fields): string {
            throw new CloudRequestException('Refused ' . $fields['license'], 400);
        });
        $flowData = $this->process($pipeline, ['query.humanconfidence' => 'KEY-0123']);

        $texts = $this->messages($flowData);
        $this->assertNotEmpty($texts);
        foreach ($texts as $text) {
            $this->assertStringNotContainsString('456789ABCDEF', $text);
            $this->assertStringNotContainsString(substr(self::LICENSE, -4), $text);
        }
    }

    /**
     * The License Key is hidden whole, and a sealed result that overlaps it is
     * withheld only where the two are apart.
     */
    public function testTheLicenseKeyIsHiddenWithASealedResultThatOverlapsIt(): void
    {
        $before = 'Sorry, but this call was refused. The key is ';
        $after = ' for this account of yours, sorry';
        foreach ([
            [substr(self::LICENSE, -1) . $after, $before . '(hidden)[withheld]'],
            [$before . substr(self::LICENSE, 0, 1), '[withheld](hidden)' . $after],
            [$after, $before . '(hidden)[withheld]'],
        ] as [$sealed, $shown]) {
            $pipeline = $this->pipeline(static function (array $fields) use ($before, $after): string {
                throw new CloudRequestException($before . $fields['license'] . $after, 400);
            });
            $texts = $this->messages($this->process($pipeline, ['query.humanconfidence' => $sealed]));
            foreach ($texts as $text) {
                for ($i = 0; $i <= strlen(self::LICENSE) - 4; ++$i) {
                    $this->assertStringNotContainsString(substr(self::LICENSE, $i, 4), $text);
                }
            }
            $this->assertStringContainsString($shown, implode("\n", $texts));
        }
    }

    /** What is logged about an error of the site's own client is text with no value in it. */
    public function testTheLogEntryAboutTheClientsOwnErrorHasNoValue(): void
    {
        $own = null;
        $sent = [];
        $pipeline = $this->pipeline(static function (array $fields) use (&$own, &$sent): string {
            $sent = [$fields['license'], $fields['humanconfidence'], $fields['transaction']];
            $own = new \RuntimeException('Refused ' . implode(' ', $sent), 5, new \LogicException(implode(' ', $sent)));
            throw $own;
        });
        $flowData = $this->process($pipeline);
        $this->assertSame($own, array_values($flowData->errors)[0]);
        $arguments = array_column($own->getTrace(), 'args');
        $held = [$own->getMessage()];
        array_walk_recursive($arguments, static function ($argument) use (&$held): void {
            // An object can hold the whole test run.
            $held[] = is_string($argument) ? $argument : '';
        });
        foreach ($sent as $value) {
            $this->assertStringNotContainsString($value, implode("\n", $held));
        }
        $this->assertStringContainsString('[withheld]', implode("\n", array_slice($held, 1)));
        $this->assertSame([5, implode(' ', $sent)], [$own->getCode(), $own->getPrevious()->getMessage()]);
        $entries = array_filter(
            array_column($this->logged, 'message'),
            static fn ($entry) => strpos((string) $entry, 'Refused') !== false
        );
        $this->assertCount(1, $entries);
        foreach ($entries as $entry) {
            $this->assertIsString($entry);
            foreach ($sent as $value) {
                $this->assertStringNotContainsString($value, $entry);
            }
        }
    }

    /** An element that fails with the error given. */
    private static function failing(\Throwable $error): FlowElement
    {
        $element = new class extends FlowElement {
            public string $dataKey = 'other';

            public \Throwable $error;

            public function processInternal(FlowData $flowData): void
            {
                throw $this->error;
            }
        };
        $element->error = $error;

        return $element;
    }

    /**
     * The entry the Pipeline logs for an error of another element has no
     * License Key, sealed result, or transaction, whether the element runs
     * before the engine or after it, whether the request succeeded, and
     * where the error is added once processing has finished. The error in the
     * Flow Data is the element's own, and the page's transaction stays kept.
     */
    public function testALogEntryAboutAnyElementsErrorHasNoValue(): void
    {
        $succeeds = self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']);
        $fails = static function (array $fields): string {
            throw new CloudRequestException('No route', 0);
        };
        foreach ([\RuntimeException::class, \TypeError::class] as $type) {
            foreach (['before', 'after', 'late'] as $when) {
                foreach ([$succeeds, $fails] as $answer) {
                    $page = $this->newPage();
                    $kept = self::transactionOf($page);
                    $sealed = 'Se+Al/Ed=Re+Su/Lt=01+23/45=67+89';
                    $quoted = 'Mine ' . implode(', ', [
                        self::LICENSE, $sealed, rawurlencode($sealed), $kept, substr($kept, 3, 20),
                    ]) . '.';
                    $error = new $type($quoted, 5, new \LogicException($quoted));
                    $pipeline = $this->pipeline(
                        $answer,
                        [],
                        null,
                        null,
                        true,
                        $when === 'before' ? self::failing($error) : null,
                        $when === 'after' ? self::failing($error) : null
                    );
                    $flowData = $this->process($pipeline, ['query.humanconfidence' => $sealed], $page->pageId());
                    if ($when === 'late') {
                        // Another request comes between the two.
                        $this->process($pipeline);
                        $flowData->setError('other', $error);
                    }

                    $this->assertSame($error, $flowData->errors['other']);
                    $this->assertSame($quoted, $error->getMessage());
                    $this->assertSame($kept, $this->calls[0]['transaction']);
                    $entries = implode("\n", array_column($this->logged, 'message'));
                    $this->assertStringContainsString(
                        'Mine (hidden), ' . implode(', ', array_fill(0, 4, '[withheld]')) . '.',
                        $entries
                    );
                    foreach ([substr(self::LICENSE, 2, 14), 'Re+Su', 'Re%2BSu', substr($kept, 3, 20)] as $part) {
                        $this->assertStringNotContainsString($part, $entries, $when);
                    }
                }
            }
        }
    }

    /**
     * The License Key's places are found first in the entry about another
     * element's error, and a humanconfidence under another key is left out.
     */
    public function testTheLicenseKeyIsFoundFirstInAnyElementsLogEntry(): void
    {
        $element = self::failing(new \RuntimeException('Mine ' . self::LICENSE . ' and more, x-other-sealed.'));
        $pipeline = $this->pipeline(self::answer([]), [], null, null, true, null, $element);
        // The first overlaps the License Key, so it is hidden only apart from it.
        $this->process($pipeline, [
            'query.humanconfidence' => substr(self::LICENSE, -4) . ' and more',
            'header.humanconfidence' => 'x-other-sealed',
        ]);
        $this->assertStringContainsString(
            'Mine (hidden) and more, [withheld].',
            implode("\n", array_column($this->logged, 'message'))
        );
    }

    /**
     * A transaction that isn't sent is left out of the entry too, being the
     * one kept for the page where the engine has no License Key or its
     * discovery fails, also once it has been taken, and one the request itself
     * came with.
     */
    public function testALogEntryAboutAnyElementsErrorHasNoTransactionThatIsNotSent(): void
    {
        $answer = self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']);
        $failsDiscovery = static function (): string {
            throw new \RuntimeException('No route');
        };
        foreach ([[['licenseKey' => ''], null], [[], $failsDiscovery]] as [$settings, $evidenceKeys]) {
            $page = $this->newPage();
            $kept = self::transactionOf($page);
            $error = new \RuntimeException("Mine {$kept}.");
            $pipeline = $this->pipeline($answer, $settings, null, $evidenceKeys, true, null, self::failing($error));
            $flowData = $this->process($pipeline, [], $page->pageId());
            $this->assertSame($error, $flowData->errors['other']);
            $this->assertStringContainsString('Mine [withheld].', $this->loggedText());
            $this->assertStringNotContainsString($kept, $this->loggedText());

            // Another request for the same page takes it, and then the error is added.
            $this->process($this->pipeline($answer), [], $page->pageId());
            $this->assertSame($kept, $this->calls[0]['transaction']);
            $text = $flowData->pipeline->getElement(Constants::DATA_KEY)->errorLogText("Late {$kept}.", $flowData);
            $this->assertSame('Late [withheld].', $text);
        }

        foreach (['query.transaction', 'header.Transaction', 'CHALLENGE', 'cookie.challenge', 'other.TRANSACTION'] as $key) {
            foreach ([self::SEALED, null] as $sealed) {
                $error = new \RuntimeException('Mine the-requests-own-0123456789.');
                $pipeline = $this->pipeline($answer, [], null, null, true, null, self::failing($error));
                $this->process($pipeline, [
                    'query.humanconfidence' => $sealed,
                    $key => 'the-requests-own-0123456789',
                ]);
                $this->assertStringContainsString('Mine [withheld].', $this->loggedText(), $key);
            }
        }
    }

    /** An error of the site's own client has the transaction that isn't sent left out too. */
    public function testAnErrorOfTheClientHasNoTransactionThatIsNotSent(): void
    {
        $page = $this->newPage();
        $kept = self::transactionOf($page);
        $pipeline = $this->pipeline(static function (array $fields) use ($kept): string {
            throw new \RuntimeException("Refused {$kept}.");
        }, ['licenseKey' => '']);
        $flowData = $this->process($pipeline, [], $page->pageId());
        $this->assertSame('Refused [withheld].', array_values($flowData->errors)[0]->getMessage());
        $this->assertStringContainsString('Refused [withheld].', $this->loggedText());
    }

    /**
     * The message of the exception made from several errors under one key
     * has none of the values, and each error in it is as it was.
     */
    public function testTheMessageOfSeveralErrorsHasNoValue(): void
    {
        $page = $this->newPage();
        $quoted = 'Mine ' . self::LICENSE . ', ' . self::SEALED . ', ' . self::transactionOf($page);
        $error = new \RuntimeException($quoted);
        $pipeline = $this->pipeline(self::answer([]), [], null, null, true, null, self::failing($error));
        $flowData = $this->process($pipeline, [], $page->pageId());
        $flowData->setError('other', $error);
        $both = $flowData->errors['other'];
        $this->assertSame([$error, $error], $both->errors);
        $this->assertSame($quoted, $error->getMessage());
        $shown = 'Mine (hidden), [withheld], [withheld]';
        $this->assertSame("{$shown}\n{$shown}", $both->getMessage());
    }

    /**
     * In a Pipeline of the derived cloud engine with no Cloud Request Engine,
     * the entry about any element's error has no sealed result,
     * transaction, or challenge of the Evidence either, whichever element
     * runs first and where the error is added late.
     */
    public function testALogEntryHasNoValueWithNoCloudRequestEngine(): void
    {
        $logFile = $this->folder . '.log';
        foreach (['query.humanconfidence', 'header.HumanConfidence', 'query.transaction', 'cookie.CHALLENGE'] as $key) {
            foreach (['before', 'after', 'late'] as $when) {
                $error = new \RuntimeException('Mine ' . self::SEALED . '.');
                $elements = $when === 'late' ? [new DerivedCloudEngine()]
                    : [self::failing($error), new DerivedCloudEngine()];
                $pipeline = new Pipeline($when === 'after' ? array_reverse($elements) : $elements, [
                    'logger' => new Logger('trace', [Logger::FILE_SETTING => $logFile]),
                    'suppressProcessExceptions' => true,
                ]);
                $flowData = $pipeline->createFlowData();
                $flowData->evidence->set($key, self::SEALED);
                $flowData->process();
                if ($when === 'late') {
                    $flowData->setError('other', $error);
                }
                $log = (string) file_get_contents($logFile);
                unlink($logFile);

                $this->assertSame($error, $flowData->errors['other']);
                $this->assertStringContainsString('Mine [withheld].', $log, "{$key} {$when}");
                $this->assertStringNotContainsString(substr(self::SEALED, 5, 20), $log, "{$key} {$when}");
            }
        }
        $this->assertSame('Mine.', (new DerivedCloudEngine())->errorLogText('Mine.', null));
    }

    private function loggedText(): string
    {
        return implode("\n", array_column($this->logged, 'message'));
    }

    /**
     * With two Cloud Request Engines, each License Key is found before the
     * request's values, whichever engine runs first, in another element's
     * error and in an error of an engine's own client.
     */
    public function testEachLicenseKeyOfTwoEnginesIsFoundFirst(): void
    {
        $keys = ['FIRST-KEY-Q0123456', 'SECOND-KEY-Z9876543'];
        $refuses = static function (array $fields) use ($keys): string {
            throw new \RuntimeException('Refused ' . implode(' and ', $keys) . '.');
        };
        foreach ([$keys, array_reverse($keys)] as $order) {
            foreach (['Q', 'Z', 'e'] as $transaction) {
                $engines = [];
                foreach ($order as $key) {
                    $engines[] = $this->pipeline($refuses, ['licenseKey' => $key])->getElement(Constants::DATA_KEY);
                }
                $logger = $engines[1]->pipelines[0]->logger;
                $error = new \RuntimeException('Mine ' . implode(' and ', $keys) . '.');
                foreach ([[self::failing($error), ...$engines], [...$engines, self::failing($error)]] as $elements) {
                    $this->logged = [];
                    $flowData = (new Pipeline($elements, [
                        'logger' => $logger,
                        'suppressProcessExceptions' => true,
                    ]))->createFlowData();
                    $flowData->evidence->set('query.transaction', $transaction);
                    $flowData->process();
                    $flowData->setError('other', $error);

                    $mine = str_replace($transaction, '[withheld]', 'Mine ') . '(hidden) and (hidden).';
                    $refused = str_replace($transaction, '[withheld]', 'Refused ') . '(hidden) and (hidden).';
                    $this->assertSame("{$mine}\n{$mine}", $flowData->errors['other']->getMessage());
                    $this->assertSame(
                        [$refused, $refused],
                        array_map(
                            static fn (\Throwable $each): string => $each->getMessage(),
                            $flowData->errors[Constants::DATA_KEY]->errors
                        )
                    );
                    $this->assertSame("{$refused}\n{$refused}", $flowData->errors[Constants::DATA_KEY]->getMessage());
                    $entries = array_filter($this->logged, static fn (array $entry): bool => $entry['level'] === 'error');
                    $this->assertCount(4, $entries);
                    foreach ($entries as $entry) {
                        $this->assertMatchesRegularExpression(
                            '/ (' . preg_quote($mine, '/') . '|' . preg_quote($refused, '/') . ')$/D',
                            str_replace("\n", ' ', $entry['message'])
                        );
                    }
                }
            }
        }
    }

    /**
     * With two Cloud Request Engines that each keep their own transactions,
     * each finds the transaction the other keeps and withholds it whole,
     * whichever runs first.
     */
    public function testEachTransactionOfTwoEnginesIsFoundWhole(): void
    {
        $stores = [$this->transactions, new HumanConfidenceTransactions($this->folder . DIRECTORY_SEPARATOR . 'second')];
        try {
            foreach ([$stores, array_reverse($stores)] as $order) {
                foreach ($stores as $issuer) {
                    $page = $issuer->newPage();
                    $kept = self::transactionOf($page);
                    $refuses = static function (array $fields) use ($kept): string {
                        throw new \RuntimeException("4: {$kept}.");
                    };
                    $engines = [];
                    foreach ($order as $store) {
                        $engines[] = $this->pipeline($refuses, ['humanConfidenceTransactions' => $store])
                            ->getElement(Constants::DATA_KEY);
                    }
                    $logger = $engines[1]->pipelines[0]->logger;
                    $error = new \RuntimeException("5: {$kept}.");
                    foreach ([[self::failing($error), ...$engines], [...$engines, self::failing($error)]] as $elements) {
                        $this->logged = [];
                        $flowData = (new Pipeline($elements, [
                            'logger' => $logger,
                            'suppressProcessExceptions' => true,
                        ]))->createFlowData();
                        $flowData->evidence->set('query.humanconfidencepage', $page->pageId());
                        $flowData->evidence->set('query.transaction', substr($kept, 20, 2));
                        $flowData->evidence->set('cookie.challenge', substr($kept, 7, 2));
                        $flowData->process();
                        $flowData->setError('other', $error);

                        $this->assertSame("5: [withheld].\n5: [withheld].", $flowData->errors['other']->getMessage());
                        $own = $flowData->errors[Constants::DATA_KEY];
                        $this->assertSame("4: [withheld].\n4: [withheld].", $own->getMessage());
                        foreach ($own->errors as $each) {
                            $this->assertSame('4: [withheld].', $each->getMessage());
                        }
                        $entries = array_filter($this->logged, static fn (array $entry): bool => $entry['level'] === 'error');
                        $this->assertCount(4, $entries);
                        foreach ($entries as $entry) {
                            $this->assertMatchesRegularExpression('/\n[45]: \[withheld\]\.$/D', $entry['message']);
                        }
                    }
                }
            }
        } finally {
            foreach (glob($this->folder . DIRECTORY_SEPARATOR . 'second' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($this->folder . DIRECTORY_SEPARATOR . 'second')) {
                rmdir($this->folder . DIRECTORY_SEPARATOR . 'second');
            }
        }
    }

    /**
     * The transaction kept for the page is left out also where the request
     * has no sealed result, and it stays kept.
     */
    public function testATransactionIsHiddenWithNoSealedResultAndStaysKept(): void
    {
        $answer = self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']);
        foreach ([true, false] as $first) {
            $page = $this->newPage();
            $kept = self::transactionOf($page);
            $element = self::failing(new \RuntimeException("Mine {$kept}."));
            $pipeline = $this->pipeline($answer, [], null, null, true, $first ? $element : null, $first ? null : $element);
            $this->process($pipeline, ['query.humanconfidence' => null], $page->pageId());
            $this->assertArrayNotHasKey('transaction', $this->calls[0]);
            $this->assertStringContainsString('Mine [withheld].', $this->loggedText());

            // The page's sealed result redeems with it afterwards.
            $this->process($this->pipeline($answer), [], $page->pageId());
            $this->assertSame($kept, $this->calls[0]['transaction']);
        }
    }

    /** A fixed text is logged for an error whose message can't be searched. */
    public function testAFixedTextIsLoggedWhereAMessageCannotBeSearched(): void
    {
        $pipeline = null;
        $flowData = null;
        $pipeline = $this->pipeline(static function (array $fields) use (&$pipeline, &$flowData): string {
            // Makes what the engine searches with, and then breaks it.
            $pipeline->getElement(Constants::DATA_KEY)->errorLogText('any', $flowData);
            $last = new \ReflectionProperty(SealedHumanConfidence::class, 'lastHiddenText');
            $others = new \ReflectionProperty(HiddenText::class, 'others');
            if (PHP_VERSION_ID < 80100) {
                $last->setAccessible(true);
                $others->setAccessible(true);
            }
            $others->setValue($last->getValue()[1], [new \stdClass()]);
            throw new \RuntimeException('Refused ' . self::SEALED . '.');
        });
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('query.humanconfidence', self::SEALED);
        try {
            $flowData->process();
        } finally {
            $last = new \ReflectionProperty(SealedHumanConfidence::class, 'lastHiddenText');
            if (PHP_VERSION_ID < 80100) {
                $last->setAccessible(true);
            }
            $last->setValue(null, null);
        }
        $this->assertStringContainsString(SealedHumanConfidence::MESSAGE_NOT_LOGGED, $this->loggedText());
        $this->assertStringNotContainsString(self::SEALED, $this->loggedText());
    }

    /** The warning about conflicting Evidence withholds each value in a text. */
    public function testTheEvidenceConflictWarningWithholdsEachValue(): void
    {
        $engine = $this->pipeline(self::answer([]))->getElement(Constants::DATA_KEY);
        $copy = str_repeat('a.', 2000) . '\\\\%61';
        $evidence = [
            'query.humanconfidence' => 'a',
            'query.transaction' => 'b',
            'query.challenge' => 'c',
            'server.x-copy' => 'from the server',
            'header.x-copy' => $copy,
        ];
        $texts = [];
        set_error_handler(static function (int $level, string $message) use (&$texts): bool {
            $texts[] = $message;

            return true;
        });
        try {
            $engine->addQueryData(['x-copy' => 'from the server'], $evidence, ['header.x-copy' => $copy]);
        } finally {
            restore_error_handler();
        }
        $this->assertCount(1, $texts);
        $this->assertStringContainsString(str_repeat('[withheld].', 2000), $texts[0]);
        $this->assertStringNotContainsString('a.', $texts[0]);
    }

    /** The same value under nine names of the request is withheld. */
    public function testAValueSentUnderNineNamesIsWithheld(): void
    {
        $flowData = $this->pipeline(self::answer([]))->createFlowData();
        foreach (['query', 'header', 'cookie'] as $prefix) {
            foreach (['humanconfidence', 'transaction', 'challenge'] as $name) {
                $flowData->evidence->set($prefix . '.' . $name, 'a');
            }
        }
        $hidden = SealedHumanConfidence::hiddenText(SealedHumanConfidence::valuesIn($flowData));

        $run = str_repeat('a', 1000);
        $this->assertSame(
            '[withheld]\\[withheld]%[withheld]+[withheld]',
            $hidden->hide($run . '\\' . $run . '%' . $run . '+' . $run)
        );
    }

    /** A sealed result is withheld in the entry about a generated URL that isn't valid. */
    public function testTheEntryAboutAUrlThatIsNotValidHasNoSealedResult(): void
    {
        $engine = $this->pipeline(self::answer([]))->getElement(Constants::DATA_KEY);
        $pipeline = (new PipelineBuilder([
            'javascriptBuilderSettings' => ['endpoint' => '/json'],
            'suppressProcessExceptions' => true,
        ]))->addLogger($engine->pipelines[0]->logger)->add($engine)->add(new DerivedCloudEngine())->build();
        $sealed = str_replace('-', '+', self::SEALED) . '/Zm9v+YmFy==';
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.host', $sealed);
        $flowData->evidence->set('query.humanconfidence', $sealed);
        $flowData->process();
        $this->assertStringContainsString('The generated URL "https://[withheld]/json" is not valid', $this->loggedText());
        $this->assertStringNotContainsString('abcdefghijkl', $this->loggedText());
    }

    /**
     * The warning about conflicting Evidence withholds a humanconfidence, a
     * transaction, and a challenge, also where the content is asked for
     * outside a request.
     */
    public function testTheEvidenceConflictWarningHasNoValueOutsideARequest(): void
    {
        $pipeline = $this->pipeline(self::answer([]));
        $engine = $pipeline->getElement(Constants::DATA_KEY);
        $texts = [];
        set_error_handler(static function (int $level, string $message) use (&$texts): bool {
            $texts[] = $message;

            return true;
        });
        try {
            foreach (['query.humanconfidence', 'header.Transaction', 'cookie.challenge'] as $key) {
                $flowData = $pipeline->createFlowData();
                $flowData->evidence->set($key, self::SEALED);
                $flowData->evidence->set('server.x-copy', 'from the server');
                $flowData->evidence->set('header.x-copy', 'a copy ' . self::SEALED);
                $engine->getContent($flowData);
                $evidence = $flowData->evidence->getAllIncludingUnaccepted();
                $engine->addQueryData(['x-copy' => 'from the server'], $evidence, ['header.x-copy' => 'a copy ' . self::SEALED]);
            }
        } finally {
            restore_error_handler();
        }
        $this->assertCount(6, $texts);
        foreach ($texts as $text) {
            $this->assertStringContainsString('a copy [withheld]', $text);
            $this->assertStringNotContainsString(substr(self::SEALED, 5, 20), $text);
        }
    }

    /**
     * The text of an error is searched for the values of the Flow Data given,
     * and for the License Key of the engine asked.
     */
    public function testAnErrorIsSearchedForTheValuesOfTheFlowDataGiven(): void
    {
        $pipeline = $this->pipeline(static function (array $fields): string {
            throw new \RuntimeException('Refused THE-OTHER-REQUESTS-VALUE.');
        });
        $engine = $pipeline->getElement(Constants::DATA_KEY);
        $flowData = $this->process($pipeline);
        $text = array_values($flowData->errors)[0]->getMessage();
        $this->assertSame($text, $engine->errorLogText($text, $flowData));
        $second = $this->pipeline(self::answer([]), ['licenseKey' => 'THE-OTHER-REQUESTS-VALUE']);
        $this->assertSame(
            'Refused (hidden).',
            $second->getElement(Constants::DATA_KEY)->errorLogText($text, $flowData)
        );
        $id = spl_object_id($flowData);
        unset($flowData);
        gc_collect_cycles();

        // PHP gives the place let go of last to the next object.
        $fillers = [];
        do {
            $filler = new \stdClass();
            $fillers[] = $filler;
        } while (spl_object_id($filler) !== $id && count($fillers) < 5000);
        array_pop($fillers);
        unset($filler);
        $other = $pipeline->createFlowData();
        $this->assertSame($id, spl_object_id($other));
        $other->evidence->set('query.humanconfidence', 'THE-OTHER-REQUESTS-VALUE');
        $this->assertSame('Refused [withheld].', $engine->errorLogText($text, $other));
    }

    /**
     * The transaction the call sends is left out also where it could be read
     * only when it was taken.
     */
    public function testTheTransactionSentIsHiddenWhereItIsReadOnlyWhenItIsTaken(): void
    {
        $page = $this->newPage();
        $kept = self::transactionOf($page);
        $file = (glob($this->folder . DIRECTORY_SEPARATOR . '*.transaction') ?: [])[0];
        rename($file, $file . '.away');
        $pipeline = $this->pipeline(static function (array $fields): string {
            throw new \RuntimeException("Refused {$fields['transaction']}.");
        });
        // The conflicting Evidence raises a warning after the first reads and
        // before the transaction is taken.
        set_error_handler(static function () use ($file): bool {
            if (is_file($file . '.away')) {
                rename($file . '.away', $file);
            }

            return true;
        });
        try {
            $flowData = $this->process($pipeline, [
                'header.user-agent' => 'one',
                'server.user-agent' => 'two',
            ], $page->pageId());
        } finally {
            restore_error_handler();
        }
        $this->assertSame($kept, $this->calls[0]['transaction']);
        $this->assertSame('Refused [withheld].', array_values($flowData->errors)[0]->getMessage());
        $flowData->setError('other', new \RuntimeException("Mine {$kept}."));
        $this->assertStringContainsString('Mine [withheld].', $this->loggedText());
        $this->assertStringNotContainsString($kept, $this->loggedText());
    }

    /** Where an engine can't read the values, a fixed text is logged. */
    public function testAFixedTextIsLoggedWhereTheValuesCannotBeRead(): void
    {
        $pipeline = $this->pipeline(self::answer([]));
        foreach ([$pipeline, self::pipelineWithoutCloudRequestEngine(new DerivedCloudEngine())] as $each) {
            $flowData = $each->createFlowData();
            $flowData->evidence = new class ($flowData) extends Evidence {
                public function getAllIncludingUnaccepted(): array
                {
                    throw new \LogicException('No Evidence.');
                }
            };
            foreach ($each->flowElements as $element) {
                if ($element instanceof CloudRequestEngine || $each !== $pipeline) {
                    $this->assertSame(
                        "The message of this error isn't logged, as it could not be read.",
                        $element->errorLogText('Mine ' . self::SEALED, $flowData)
                    );
                }
            }
        }
    }

    /** A value that is part of a character leaves the answer JSON. */
    public function testANullReasonStaysJsonWhereAValueIsPartOfACharacter(): void
    {
        $json = '{"xnullreason":"Caf\u00e9 \u00a9","x":null}';
        $shown = json_decode(SealedHumanConfidence::hideInNullReasons(
            $json,
            SealedHumanConfidence::hiddenText(["\xA9"], [])
        ), true);
        $this->assertIsArray($shown);
        $this->assertStringContainsString('[withheld]', $shown['xnullreason']);
        $this->assertStringStartsWith('Caf', $shown['xnullreason']);
    }

    /**
     * The reasons in the answer have the sealed result and the transaction
     * left out, at any depth, and what is outside the reasons stays as it came.
     */
    public function testNoNullReasonHasTheSealedResultOrTheTransaction(): void
    {
        $sealed = self::SEALED . '/+"x';
        $page = $this->newPage();
        $kept = self::transactionOf($page);
        $quote = static fn (string $text): string => (string) json_encode($text);
        $body = '{ "derived" : {"humanconfidence":"Low",  "humanconfidencesource":null, %s "other": %s},' .
            ' "list":[1.50, {"deep":{"X\u004eullReason" :%s}}], "warm\/th": "\u00e9 nullreason"}';
        $answer = sprintf(
            $body,
            '"humanconfidencesourcenullreason": ' . $quote("No {$sealed}, {$kept} or " . self::LICENSE . '.') . ',',
            $quote($sealed),
            $quote('Not ' . substr($kept, 4, 20))
        );
        $shown = sprintf(
            $body,
            '"humanconfidencesourcenullreason": "No [withheld], [withheld] or (hidden).",',
            $quote($sealed),
            '"Not [withheld]"'
        );
        $pipeline = $this->pipeline(static fn (array $fields): string => $answer);
        $flowData = $this->process($pipeline, ['query.humanconfidence' => $sealed], $page->pageId());
        $this->assertSame([], $flowData->errors);
        $this->assertSame($shown, $flowData->get(Constants::DATA_KEY)->get(Constants::JSON_RESPONSE_PROPERTY));
        $this->assertSame('No [withheld], [withheld] or (hidden).', self::read($flowData)[1]);

        // An answer with none of them is as it came.
        $plain = sprintf($body, '"a\u006eullreason" : "No \u0076alue\/",', '"b"', '"\ud83d\ude00"');
        $flowData = $this->process($this->pipeline(static fn (array $fields): string => $plain));
        $this->assertSame($plain, $flowData->get(Constants::DATA_KEY)->get(Constants::JSON_RESPONSE_PROPERTY));
    }

    /**
     * The reasons leave out a transaction the request has, or that is kept
     * for its page, where it has no sealed result, so nothing was redeemed.
     */
    public function testNoNullReasonHasATransactionThatWasNotRedeemed(): void
    {
        $page = $this->newPage();
        $kept = self::transactionOf($page);
        $given = 'made-up-transaction-0123456789';
        $cases = [
            'a transaction' => [['query.transaction' => $given], $given],
            'a challenge' => [['query.challenge' => $given], $given],
            'one that is kept' => [['query.humanconfidencepage' => $page->pageId()], $kept],
        ];
        foreach ($cases as $name => [$evidence, $transaction]) {
            foreach ([null, self::listingTheTransaction()] as $listed) {
                $pipeline = $this->pipeline(self::answer([
                    'humanconfidence' => 'Low',
                    'humanconfidencesource' => null,
                    'humanconfidencesourcenullreason' => "No {$transaction}, other-text-of-its-own.",
                    'other' => $transaction,
                ]), [], null, $listed);
                $flowData = $this->process($pipeline, $evidence + ['query.humanconfidence' => null]);
                $this->assertSame([], $flowData->errors, $name);
                $this->assertSame(['Low', 'No [withheld], other-text-of-its-own.'], self::read($flowData), $name);
                // What is outside a reason stays as it came.
                $this->assertSame($transaction, $flowData->derived->other->value, $name);
            }
        }
    }

    /**
     * A request that has a sealed result, a transaction, or a challenge, or a
     * transaction kept for its page, is neither served from the cache nor
     * stored in it.
     */
    public function testARequestWithAValueOfItsOwnDoesNotUseTheCache(): void
    {
        $page = $this->newPage();
        $kept = self::transactionOf($page);
        $given = 'made-up-value-0123456789';
        $cases = [
            'a sealed result' => [['query.humanconfidence' => $given], $given],
            'one in a cookie' => [['cookie.humanconfidence' => $given], $given],
            'a transaction' => [['query.transaction' => $given], $given],
            'a transaction in a header' => [['header.Transaction' => $given], $given],
            'a challenge' => [['cookie.challenge' => $given], $given],
            'a kept transaction' => [['query.humanconfidencepage' => $page->pageId()], $kept],
        ];
        $none = ['query.humanconfidence' => null, 'query.humanconfidencepage' => null];
        foreach ($cases as $name => [$evidence, $value]) {
            $orders = ['with it first' => [true, false, false, true], 'without it first' => [false, true, false]];
            foreach ($orders as $order => $requests) {
                $cache = new class extends DataKeyedCache {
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
                };
                $pipeline = $this->pipeline(self::answer(['othernullreason' => "No {$value}.", 'other' => null]), [], $cache);
                foreach ($requests as $has) {
                    $flowData = $this->process($pipeline, ($has ? $evidence : []) + $none);
                    $this->assertSame(
                        $has ? 'No [withheld].' : "No {$value}.",
                        $flowData->derived->other->noValueMessage,
                        "{$name}, {$order}"
                    );
                }
                // The requests without it share one call, and one entry.
                $this->assertCount(count(array_filter($requests)) + 1, $this->calls, "{$name}, {$order}");
                $this->assertCount(1, $cache->entries, "{$name}, {$order}");
            }
        }
    }

    /** A failure to close an element of a Pipeline that isn't built is logged without the License Key. */
    public function testTheEntryAboutAnElementThatDoesNotCloseHasNoLicenseKey(): void
    {
        $element = new class extends FlowElement {
            public string $text = '';

            public function close(): void
            {
                throw new \RuntimeException($this->text);
            }
        };
        $element->text = 'Mine ' . self::LICENSE . '.';
        $pipeline = $this->pipeline(self::answer([]));
        $builder = new PipelineBuilder(['logger' => $pipeline->logger]);
        $close = new \ReflectionMethod(PipelineBuilder::class, 'closeBuilt');
        if (PHP_VERSION_ID < 80100) {
            $close->setAccessible(true);
        }
        $close->invoke($builder, [$element, $pipeline->getElement(Constants::DATA_KEY)]);
        $this->assertCount(1, $this->logged);
        $this->assertStringStartsWith('Could not close ', $this->logged[0]['message']);
        $this->assertStringEndsWith(': Mine (hidden).', $this->logged[0]['message']);
    }

    /** The transactions kept go with their Flow Data, and aren't among the engine's own values. */
    public function testTheEngineShowsNoTransactionItSent(): void
    {
        $kept = [];
        $pipeline = $this->pipeline(self::answer([]));
        $sent = new \ReflectionProperty(CloudRequestEngine::class, 'transactionsKept');
        if (PHP_VERSION_ID < 80100) {
            $sent->setAccessible(true);
        }
        // What the tests before this one left is not counted.
        $sent->setValue(null, []);
        for ($i = 0; $i < 3; ++$i) {
            $page = $this->newPage();
            $kept[] = self::transactionOf($page);
            $this->process($pipeline, [], $page->pageId());
        }
        gc_collect_cycles();
        $flowData = $this->process($pipeline);
        $this->assertSame([[$this->calls[3]['transaction']]], array_column($sent->getValue(), 1));
        $engine = $pipeline->getElement(Constants::DATA_KEY);
        // Its own values only, as the client and the Pipeline hold the test.
        $own = array_filter((array) $engine, static fn ($value) => !is_object($value));
        unset($own['pipelines']);
        $shown = (string) json_encode($own);
        foreach ($kept as $transaction) {
            $this->assertStringNotContainsString($transaction, $shown);
        }
        $this->assertStringNotContainsString($this->calls[3]['transaction'], $shown);
        $this->assertNotNull($flowData);
    }

    /** What replaced the key isn't searched for the sealed result. */
    public function testWhatReplacedTheLicenseKeyIsNotSearchedAgain(): void
    {
        foreach (['hidden', 'withheld', '(', 'hid', 'd)'] as $sealed) {
            $pipeline = $this->pipeline(static function (array $fields): string {
                $text = 'Is ' . $fields['license'] . '.';
                throw new CloudRequestException($text, 400, [], [$text], [$text]);
            });
            $flowData = $this->process($pipeline, ['query.humanconfidence' => $sealed]);
            $error = array_values($flowData->errors)[0];
            $this->assertInstanceOf(CloudRequestException::class, $error);
            $this->assertSame(
                ['Is (hidden).', ['Is (hidden).'], ['Is (hidden).']],
                [$error->getMessage(), $error->errors, $error->warnings]
            );
            $entries = array_filter($this->logged, static fn (array $entry): bool => $entry['level'] === 'error');
            $this->assertNotEmpty($entries);
            foreach (array_column($entries, 'message') as $entry) {
                $this->assertStringEndsWith('Is (hidden).', $entry);
            }
        }
    }

    /** The License Key is hidden in the headers of an error. */
    public function testTheLicenseKeyIsHiddenInTheHeadersOfAnError(): void
    {
        $pipeline = $this->pipeline(static function (array $fields): string {
            throw new CloudRequestException('Wait 60', 429, [
                'Retry-After' => '60',
                'X-60' => ['60', $fields['license']],
                'X-' . $fields['license'] => 'name',
            ]);
        });
        $flowData = $this->process($pipeline, ['query.humanconfidence' => '60']);
        $error = array_values($flowData->errors)[0];
        $this->assertInstanceOf(CloudRequestException::class, $error);
        $this->assertSame(429, $error->httpStatusCode);
        $this->assertSame('Wait [withheld]', $error->getMessage());
        $this->assertSame(
            ['Retry-After' => '60', 'X-60' => ['60', '(hidden)'], 'X-(hidden)' => 'name'],
            $error->responseHeaders
        );
    }

    public function testASealedResultIsHiddenInTheMessageOfAnError(): void
    {
        foreach ([str_repeat('Ab1.', 1000), str_repeat('+', 4000)] as $sealed) {
            $pipeline = $this->pipeline(static function (array $fields) use ($sealed): string {
                throw new CloudRequestException(
                    'Refused ' . strtolower($fields['license']) . " and {$sealed} end",
                    400
                );
            });
            $error = array_values($this->process($pipeline, ['query.humanconfidence' => $sealed])->errors)[0];
            $this->assertTrue($error->getMessage() === 'Refused (hidden) and [withheld] end');
        }
    }

    /** A sealed result is withheld beside a text that is like it. */
    public function testASealedResultIsHiddenBesideATextLikeIt(): void
    {
        foreach (self::resultsAndTextsLikeThem() as $name => [$sealed, $beside]) {
            $error = 'Refused ' . self::LICENSE . " and {$sealed} {$beside}";
            $shown = $this->refusalFor($sealed, [$error])->getMessage();
            // A part of the sealed result is withheld too, so all of it is.
            $this->assertSame('Refused (hidden) and [withheld] [withheld]', $shown, $name);
        }
    }

    /** A sealed result is withheld in an answer that lists errors. */
    public function testASealedResultIsHiddenInAnAnswerThatListsErrors(): void
    {
        $errors = array_map(static fn (int $i): string => "entry {$i}", range(1, 500));
        foreach ([
            str_repeat('b', 4000),
            substr(str_repeat(strrev(implode('', array_map('md5', range(1, 100)))), 2), 0, 4000),
        ] as $sealed) {
            $error = $this->refusalFor($sealed, array_merge($errors, [self::LICENSE, $sealed]));
            $this->assertSame(array_merge($errors, ['(hidden)', '[withheld]']), $error->errors);
        }
    }

    /**
     * Sealed results, each with a text like it to put beside it.
     *
     * @return array<string, array{string, string}>
     */
    private static function resultsAndTextsLikeThem(): array
    {
        $run = str_repeat('a', 400);
        $text = str_repeat('a', 3200);

        return [
            'one other letter in the middle' => ["{$run}b{$run}", $text],
            'one other letter second' => ["ab{$run}{$run}", $text],
            'one other letter last' => ["{$run}{$run}b", $text],
            'one letter alone' => [$run, $text],
            'one that repeats' => [str_repeat('ab', 400) . 'a', str_repeat('ab', 400)],
        ];
    }

    /**
     * The error for a cloud service that refuses the sealed result with the
     * errors given.
     *
     * @param array<string> $errors
     */
    private function refusalFor(string $sealed, array $errors): CloudRequestException
    {
        $pipeline = $this->pipeline(static function (array $fields) use ($errors): string {
            throw new CloudRequestException(implode(',', $errors), 400, [], $errors);
        });
        $error = array_values($this->process($pipeline, ['query.humanconfidence' => $sealed])->errors)[0];
        $this->assertInstanceOf(CloudRequestException::class, $error);

        return $error;
    }

    /**
     * The warning about conflicting Evidence hides the License Key on any
     * request, as an Evidence value can hold it.
     */
    public function testTheEvidenceConflictWarningHidesTheLicenseKey(): void
    {
        $pipeline = $this->pipeline(self::answer(['humanconfidence' => 'Low', 'humanconfidencesource' => 'Active']));
        $texts = [];
        set_error_handler(static function (int $level, string $message) use (&$texts): bool {
            $texts[] = $message;

            return true;
        });
        try {
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            $flowData->evidence->set('server.x-key', 'from the server ' . self::LICENSE);
            $flowData->evidence->set('header.x-key', self::LICENSE);
            $flowData->process();
        } finally {
            restore_error_handler();
        }
        $this->assertNotEmpty($texts);
        foreach ($texts as $text) {
            $this->assertStringNotContainsString(substr(self::LICENSE, -4), $text);
        }
    }

    public function testARequestWithoutASealedResultIsUnchanged(): void
    {
        $pipeline = $this->pipeline(self::answer([
            'humanconfidence' => 'Low',
            'humanconfidencesource' => 'Passive',
        ]), [], null, self::listingTheTransaction());
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->evidence->set('query.humanconfidence', '');
        $flowData->evidence->set('query.transaction', 'T');
        $flowData->process();
        $this->assertSame(['Low', 'Passive'], self::read($flowData));
        $this->assertSame('T', $this->calls[0]['transaction']);
        $this->assertArrayNotHasKey('values', $this->calls[0]);
    }

    /**
     * Text the cloud service gives that is not one of the Property's Values.
     *
     * @return array<string, mixed>
     */
    private static function notValues(): array
    {
        return [
            'a sealed value' => 'SEALED-VALUE-zyxwvutsrqponmlkjihgfedcba9876543210',
            'lower case' => 'high',
            'padded' => ' Low ',
            'empty' => '',
            'a number' => 2,
            'a list' => ['High'],
        ];
    }

    public function testASealedRequestGivesMediumWhereTheResponseIsNotHighMediumOrLow(): void
    {
        foreach (self::notValues() + ['Unknown' => 'Unknown'] as $case => $given) {
            $pipeline = $this->pipeline(self::answer(['humanconfidence' => $given]));
            $flowData = $this->process($pipeline);
            $this->assertSame(['Medium', self::NOT_A_LEVEL], self::read($flowData), $case);
            $this->assertSame([], $flowData->errors, $case);
        }
    }

    public function testARequestWithoutASealedResultGivesNoValueForTextOutsideTheValues(): void
    {
        $notValues = self::notValues();
        // A level in another letter case is given in its published spelling.
        unset($notValues['lower case']);
        foreach ($notValues + ['Unknown' => 'Unknown', 'null with no reason' => null] as $case => $given) {
            $pipeline = $this->pipeline(self::answer([
                'humanconfidence' => $given,
                'humanconfidencesource' => 'Active',
            ]));
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            $flowData->process();
            $this->assertSame([], $flowData->errors, $case);
            $this->assertSame('Active', $flowData->derived->humanconfidencesource->value, $case);
            $value = $flowData->derived->humanconfidence;
            $this->assertFalse($value->hasValue, $case);
            $this->assertStringStartsWith(
                sprintf(MissingPropertyMessages::PREFIX, 'humanconfidence', 'derived'),
                (string) $value->noValueMessage,
                $case
            );
        }
    }

    public function testARequestWithoutASealedResultGivesEachValueAsItIs(): void
    {
        foreach (['High', 'Medium', 'Low'] as $level) {
            $pipeline = $this->pipeline(self::answer([
                'humanconfidence' => $level,
                'humanconfidencesource' => 'Passive',
            ]));
            $flowData = $pipeline->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            $flowData->process();
            $this->assertSame([$level, 'Passive'], self::read($flowData), $level);
            $this->assertSame([], $flowData->errors, $level);
        }
    }

    /**
     * Where the response holds humanconfidencesource as null, its null
     * reason, which names the redemption's status, reaches
     * HumanConfidenceSource unchanged, HumanConfidence is Medium, and no
     * status Property is added or named in the call.
     */
    public function testTheNullReasonOfTheSourceReachesItUnchangedAndNoStatusPropertyIsAdded(): void
    {
        foreach (self::NULL_REASONS as $status => $reason) {
            $pipeline = $this->pipeline(self::answer([
                'humanconfidence' => 'Medium',
                'humanconfidencesource' => null,
                'humanconfidencesourcenullreason' => $reason,
            ]));
            $flowData = $this->process($pipeline);
            $this->assertSame(['Medium', $reason], self::read($flowData), $status);
            $this->assertSame([], $flowData->errors, $status);
            $this->assertSame(
                ['humanconfidence', 'humanconfidencesource'],
                array_keys($flowData->get('derived')->asDictionary()),
                $status
            );
            $this->assertSame(
                'derived.HumanConfidence,derived.HumanConfidenceSource',
                $this->calls[0]['values'],
                $status
            );
            foreach ($pipeline->flowElements as $element) {
                $this->assertSame([], array_filter(
                    array_keys($element->getProperties()),
                    static fn ($name): bool => stripos((string) $name, 'status') !== false
                ), $status);
            }
        }
    }

    public function testACredentialWithoutThePropertiesGivesNoValueAndTheReason(): void
    {
        // The response holds each Property as null with the remote server's
        // reason.
        $pipeline = $this->pipeline(self::answer([
            'humanconfidence' => null,
            'humanconfidencenullreason' => 'HumanConfidence is not in the credential.',
            'humanconfidencesource' => null,
            'humanconfidencesourcenullreason' => 'HumanConfidenceSource is not in the credential.',
        ]));
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();
        foreach (['humanconfidence' => 'HumanConfidence', 'humanconfidencesource' => 'HumanConfidenceSource'] as $key => $name) {
            $value = $flowData->derived->{$key};
            $this->assertFalse($value->hasValue, $key);
            $this->assertSame($name . ' is not in the credential.', $value->noValueMessage, $key);
        }

        // The response leaves each Property out, so the reason is the one
        // for a missing property.
        $absent = $this->pipeline(self::answer(['other' => 'x']));
        $flowData = $absent->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();
        foreach (['humanconfidence', 'humanconfidencesource'] as $key) {
            try {
                $flowData->derived->{$key};
                $this->fail("A read of $key gave a value.");
            } catch (\Exception $e) {
                $this->assertStringContainsStringIgnoringCase($key, $e->getMessage(), $key);
            }
        }
    }
}
