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

namespace fiftyone\pipeline\agentsignature\tests;

use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\core\FlowData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The element gives its own properties and leaves the device data as device
 * detection gave it, whatever the signature headers hold, so Human
 * Confidence is what it is without the element.
 */
class DeviceDataTests extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function outcomes(): array
    {
        return [
            'Invalid' => ['Invalid', 'Expired'],
            'Unverified' => ['Unverified', 'DirectoryUnavailable'],
            'Timeout' => ['Timeout', 'DirectoryPending'],
            'Verified' => ['Verified', 'Verified'],
        ];
    }

    /**
     * @dataProvider outcomes
     */
    #[DataProvider('outcomes')]
    public function testASignedRequestLeavesTheDeviceDataForEachOutcome(string $status, string $reason): void
    {
        $client = Harness::answering();
        $options = [];
        $settings = [];
        switch ($status) {
            case 'Invalid':
                $options['expires'] = (string) (RequestSigner::CREATED + 10);
                break;
            case 'Unverified':
                $client = (new FakeHttpClient())->addStatus(RequestSigner::DIRECTORY_URL, 500);
                break;
            case 'Timeout':
                $client->held = true;
                $settings['WaitBudget'] = 100;
                break;
        }
        $pipeline = Harness::withHumanConfidence(Harness::element($client, $settings));

        $flowData = Harness::process($pipeline, Harness::signed($options));

        $this->assertSame([], $flowData->errors);
        $this->assertSame($status, Harness::status($flowData));
        $this->assertSame($reason, Harness::reason($flowData));
        self::assertDeviceData($flowData);
    }

    /**
     * An engine with a results cache serves its cached result beside the
     * element, which gives each request its own answer.
     */
    public function testAnEngineWithACacheServesItsResultBesideTheElement(): void
    {
        $cache = new class () extends \fiftyone\pipeline\engines\DataKeyedCache {
            /** @var array<string, mixed> */
            public array $results = [];

            public int $served = 0;

            public function get($cacheKey)
            {
                $key = serialize($cacheKey);
                $this->served += isset($this->results[$key]) ? 1 : 0;

                return $this->results[$key] ?? null;
            }

            public function set($cacheKey, $value): void
            {
                $this->results[serialize($cacheKey)] = $value;
            }
        };
        $engine = SourceEngine::desktopChrome();
        $engine->setCache($cache);
        $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering()), [$engine]);

        foreach (['Verified' => Harness::signed(), 'Absent' => []] as $status => $headers) {
            $flowData = Harness::process($pipeline, $headers);

            $this->assertSame([], $flowData->errors);
            $this->assertSame($status, Harness::status($flowData));
            self::assertDeviceData($flowData);
        }
        $this->assertSame(1, $cache->served);
        $this->assertCount(1, $cache->results);
    }

    public function testARequestWithNoSignatureIsLeftAsDeviceDetectionGaveIt(): void
    {
        $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering()));

        $flowData = Harness::process($pipeline, []);

        $this->assertSame([], $flowData->errors);
        $this->assertSame('Absent', Harness::status($flowData));
        self::assertDeviceData($flowData);
    }

    public function testThePipelineWithoutTheElementGivesTheSameHumanConfidence(): void
    {
        $pipeline = Harness::pipeline([
            SourceEngine::desktopChrome(),
            SourceEngine::broadband(),
            (new \fiftyone\pipeline\derivedproperty\DerivedPropertyElementBuilder())->addBuiltInScript('HumanConfidence')->build(),
        ]);

        $flowData = Harness::process($pipeline, Harness::signed());

        self::assertDeviceData($flowData);
    }

    /**
     * Requests that do not carry a Web Bot Auth signature, by the headers
     * they carry.
     *
     * @return array<string, array{0: array<string, string>}>
     */
    public static function withoutSignature(): array
    {
        $s = Harness::signed();
        $untagged = Harness::signed(['tag' => null]);
        $other = Harness::signed(['tag' => 'other']);
        $agent = $s['Signature-Agent'];

        return [
            'no signature headers' => [[]],
            'Signature alone' => [['Signature' => $s['Signature'], 'Signature-Agent' => $agent]],
            'Signature-Input alone' => [['Signature-Input' => $s['Signature-Input'], 'Signature-Agent' => $agent]],
            'Signature-Agent alone' => [['Signature-Agent' => $agent]],
            'an unreadable Signature' => [['Signature' => $s['Signature'] . ',(', 'Signature-Input' => $s['Signature-Input']]],
            'an unreadable Signature-Input' => [['Signature' => $s['Signature'], 'Signature-Input' => $s['Signature-Input'] . ',(']],
            'another tag' => [$other],
            'no tag' => [$untagged],
            'the tag as a Token' => [['Signature' => $s['Signature'], 'Signature-Input' => str_replace('tag="web-bot-auth"', 'tag=web-bot-auth', $s['Signature-Input'])]],
            'a bare item, not an Inner List' => [['Signature' => $s['Signature'], 'Signature-Input' => 'sig1=?1;tag="web-bot-auth"']],
            'a Signature member that is a Boolean' => [['Signature' => 'sig1=?1', 'Signature-Input' => $s['Signature-Input']]],
            'a Signature member that is a Token' => [['Signature' => 'sig1=abc', 'Signature-Input' => $s['Signature-Input']]],
            'the tagged label missing from Signature' => [['Signature' => str_replace('sig1=', 'sig2=', $s['Signature']), 'Signature-Input' => $s['Signature-Input']]],
        ];
    }

    /**
     * @dataProvider withoutSignature
     * @param array<string, string> $headers
     */
    #[DataProvider('withoutSignature')]
    public function testARequestWithoutAWebBotAuthSignatureLeavesTheDeviceData(array $headers): void
    {
        $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering()));

        $flowData = Harness::process($pipeline, $headers);

        $this->assertSame([], $flowData->errors);
        self::assertDeviceData($flowData);
    }

    public function testOnlyAnInnerListIsASignatureInput(): void
    {
        $s = Harness::signed();
        $untagged = Harness::signed(['tag' => null]);

        $bare = $this->processed(['Signature' => $s['Signature'], 'Signature-Input' => 'sig1=?1;tag="web-bot-auth"']);
        $tagged = $this->processed($s);
        $innerUntagged = $this->processed(['Signature' => $s['Signature'], 'Signature-Input' => $untagged['Signature-Input']]);

        $this->assertSame('Invalid', Harness::status($bare));
        $this->assertSame('Verified', Harness::status($tagged));
        $this->assertSame('Invalid', Harness::status($innerUntagged));
    }

    public function testOnlyAByteSequenceIsASignature(): void
    {
        $s = Harness::signed();

        $this->assertSame('Verified', Harness::status($this->processed($s)));
        $this->assertSame('Invalid', Harness::status($this->processed(['Signature' => 'sig1=?1', 'Signature-Input' => $s['Signature-Input']])));
        $this->assertSame('Invalid', Harness::status($this->processed(['Signature' => 'sig1=abc', 'Signature-Input' => $s['Signature-Input']])));
    }

    public function testASignatureThatDoesNotCheckOutIsInvalid(): void
    {
        $s = Harness::signed();

        $flowData = $this->processed(['Signature' => 'sig1=:AAAA:', 'Signature-Input' => $s['Signature-Input'], 'Signature-Agent' => $s['Signature-Agent']]);

        $this->assertSame('Invalid', Harness::status($flowData));
        $this->assertSame('SignatureMismatch', Harness::reason($flowData));
        self::assertDeviceData($flowData);
    }

    public function testARepeatedComponentIsMalformed(): void
    {
        $flowData = $this->processed(Harness::signed(['extra' => [['"@authority"', 'site.example']]]));

        $this->assertSame('Invalid', Harness::status($flowData));
        $this->assertSame('Malformed', Harness::reason($flowData));
        $this->assertSame(
            'The signature headers could not be read',
            $flowData->get('agent-signature')->get('AgentSignatureCreated')->noValueMessage
        );
        self::assertDeviceData($flowData);
    }

    public function testABaseOverTheLimitIsNotChecked(): void
    {
        $extra = static function (int $count): array {
            $components = [];
            for ($i = 1; $i <= $count; ++$i) {
                $components[] = ['"host";x=' . $i, 'site.example'];
            }

            return ['extra' => $components];
        };

        $under = $this->processed(Harness::signed($extra(1000)));
        $over = $this->processed(Harness::signed($extra(3000)));

        $this->assertSame('Verified', Harness::status($under));
        self::assertDeviceData($under);
        $this->assertSame('Unverified', Harness::status($over));
        $this->assertSame('BaseTooLarge', Harness::reason($over));
        $this->assertSame(
            'The signature did not carry this information',
            $over->get('agent-signature')->get('AgentSignatureNonce')->noValueMessage
        );
        self::assertDeviceData($over);
    }

    public function testAnUnreadableSignatureAgentIsMalformed(): void
    {
        $s = Harness::signed();
        $s['Signature-Agent'] = '(';

        $flowData = $this->processed($s);

        $this->assertSame('Invalid', Harness::status($flowData));
        $this->assertSame('Malformed', Harness::reason($flowData));
        self::assertDeviceData($flowData);
    }

    public function testNoSignatureAgentIsUnverified(): void
    {
        $flowData = $this->processed(Harness::signed(['signatureAgent' => null]));

        $this->assertSame('Unverified', Harness::status($flowData));
        $this->assertSame('NoAgent', Harness::reason($flowData));
        self::assertDeviceData($flowData);
    }

    /**
     * The Signature and the Signature-Input, null where the header is not
     * sent, and whether the request is read as one with no signature. Two
     * empty lines are a comma, which is not empty.
     *
     * @return array<string, array{0: string, 1: null|string, 2: null|string, 3: bool}>
     */
    public static function emptyHeaders(): array
    {
        $s = Harness::signed();
        $cases = [];
        foreach (['header.', 'query.'] as $prefix) {
            foreach (['no characters' => '', 'a space and a tab' => " \t"] as $what => $empty) {
                foreach ([
                    'both empty' => [$empty, $empty, true],
                    'Signature empty, no Signature-Input' => [$empty, null, true],
                    'no Signature, Signature-Input empty' => [null, $empty, true],
                    'Signature empty, Signature-Input good' => [$empty, $s['Signature-Input'], false],
                    'Signature good, Signature-Input empty' => [$s['Signature'], $empty, false],
                    'Signature a comma, Signature-Input good' => [',' . $empty, $s['Signature-Input'], false],
                    'Signature a comma, Signature-Input empty' => [',' . $empty, $empty, false],
                    'Signature a comma, no Signature-Input' => [',' . $empty, null, false],
                    'both a comma' => [',' . $empty, ',' . $empty, false],
                ] as $name => $case) {
                    $cases[$prefix . ' ' . $what . ', ' . $name] = array_merge([$prefix], $case);
                }
            }
        }

        return $cases;
    }

    /**
     * A Signature or a Signature-Input whose whole value is empty, once the
     * spaces and tabs at its ends are taken off, is read as if it was not
     * sent, under the header keys and under trusted query keys.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9651#section-3.2
     * @dataProvider emptyHeaders
     */
    #[DataProvider('emptyHeaders')]
    public function testAnEmptySignatureHeaderIsReadAsNotSent(string $prefix, ?string $signature, ?string $input, bool $absent): void
    {
        $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering(), ['TrustForwardedEvidence' => $prefix === 'query.']));
        $evidence = array_filter([
            $prefix . 'signature' => $signature,
            $prefix . 'signature-input' => $input,
            $prefix . 'signature-agent' => Harness::signed()['Signature-Agent'],
        ], 'is_string');

        $flowData = Harness::process($pipeline, [], $evidence);

        $this->assertSame([], $flowData->errors);
        if ($absent) {
            $this->assertSame(['Absent', 'NoSignature'], [Harness::status($flowData), Harness::reason($flowData)]);
            $this->assertSame(self::properties(Harness::process($pipeline, [])), self::properties($flowData));
        } else {
            $this->assertSame(['Invalid', 'Malformed'], [Harness::status($flowData), Harness::reason($flowData)]);
        }
        self::assertDeviceData($flowData);
    }

    /**
     * An empty Signature-Agent gives what a request without one gives.
     */
    public function testAnEmptySignatureAgentIsReadAsNotSent(): void
    {
        foreach (['header.', 'query.'] as $prefix) {
            $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering(), ['TrustForwardedEvidence' => $prefix === 'query.']));
            $evidence = [$prefix . 'host' => 'site.example', $prefix . 'protocol' => 'https'];
            foreach (Harness::signed() as $name => $value) {
                $evidence[$prefix . strtolower($name)] = $value;
            }
            unset($evidence[$prefix . 'signature-agent']);
            $without = Harness::process($pipeline, [], $evidence);
            foreach (['', " \t"] as $empty) {
                $flowData = Harness::process($pipeline, [], [$prefix . 'signature-agent' => $empty] + $evidence);

                $this->assertSame(['Unverified', 'NoAgent'], [Harness::status($flowData), Harness::reason($flowData)]);
                $this->assertSame(self::properties($without), self::properties($flowData));
                self::assertDeviceData($flowData);
            }
        }
    }

    /**
     * Empty query keys leave the request to the header keys, and one query
     * key that is not empty does not.
     */
    public function testEmptyQueryKeysLeaveTheHeaderKeys(): void
    {
        $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering(), ['TrustForwardedEvidence' => true]));
        $s = Harness::signed();
        foreach (['', " \t"] as $empty) {
            $neither = Harness::process($pipeline, $s, ['query.signature' => $empty, 'query.signature-input' => $empty]);
            $one = Harness::process($pipeline, $s, ['query.signature' => $empty, 'query.signature-input' => $s['Signature-Input']]);

            $this->assertSame(['Verified', 'Invalid'], [Harness::status($neither), Harness::status($one)]);
        }
    }

    /**
     * Each Property's value, with a date as text, or its message where it has
     * none.
     *
     * @return array<string, mixed>
     */
    private static function properties(FlowData $flowData): array
    {
        $data = $flowData->get('agent-signature');
        $values = [];
        foreach ($flowData->pipeline->getElement('agent-signature')->getProperties() as $property) {
            $value = $data->get($property['name']);
            $given = $value->hasValue ? $value->value : null;
            if ($given instanceof \DateTimeInterface) {
                $given = $given->format(DATE_ATOM);
            }
            $values[$property['name']] = $value->hasValue ? [$given] : $value->noValueMessage;
        }

        return $values;
    }

    public function testASignatureUnderTrustedQueryKeysIsChecked(): void
    {
        $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering(), ['TrustForwardedEvidence' => true]));
        $evidence = [];
        foreach (Harness::signed() as $name => $value) {
            $evidence['query.' . strtolower($name)] = $value;
        }
        $evidence['query.host'] = 'site.example';
        $evidence['query.protocol'] = 'https';

        $flowData = Harness::process($pipeline, [], $evidence);

        $this->assertSame('Verified', Harness::status($flowData));
        self::assertDeviceData($flowData);
    }

    public function testASignatureUnderQueryKeysIsNotReadUnlessTrusted(): void
    {
        $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering()));
        $evidence = [];
        foreach (Harness::signed() as $name => $value) {
            $evidence['query.' . strtolower($name)] = $value;
        }

        $flowData = Harness::process($pipeline, [], $evidence);

        $this->assertSame('Unverified', Harness::status($flowData));
        $this->assertSame('ForwardedNotTrusted', Harness::reason($flowData));
        self::assertDeviceData($flowData);
    }

    /**
     * The element can be anywhere in the Pipeline, and nothing is logged
     * about the order.
     */
    public function testTheElementRunsBeforeOrAfterDeviceDetection(): void
    {
        foreach ([true, false] as $first) {
            $logger = self::keepingLogger();
            $element = Harness::element(Harness::answering());
            $device = SourceEngine::desktopChrome();
            $pipeline = Harness::pipeline(array_merge(
                $first ? [$element, $device] : [$device, $element],
                [
                    SourceEngine::broadband(),
                    (new \fiftyone\pipeline\derivedproperty\DerivedPropertyElementBuilder())->addBuiltInScript('HumanConfidence')->build(),
                ]
            ), $logger);

            $flowData = Harness::process($pipeline, Harness::signed());

            $this->assertSame([], $flowData->errors);
            $this->assertSame([], $logger->messages);
            $this->assertSame('Verified', Harness::status($flowData));
            self::assertDeviceData($flowData);
        }
    }

    /**
     * A results cache on an engine under the device key holds the values the
     * engine gave, whatever signatures the requests carry.
     */
    public function testRequestsShareTheCachedDeviceValues(): void
    {
        $other = Harness::signed(['expires' => (string) (RequestSigner::CREATED + 10)]);
        foreach ([[Harness::signed(), $other, []], [[], $other, Harness::signed()]] as $requests) {
            $device = SourceEngine::desktopChrome();
            $cache = new class () extends \fiftyone\pipeline\engines\DataKeyedCache {
                public int $hits = 0;

                /** @var array<string, mixed> */
                private array $held = [];

                public function get($cacheKey)
                {
                    $value = $this->held[serialize($cacheKey)] ?? null;
                    $this->hits += $value === null ? 0 : 1;

                    return $value;
                }

                public function set($cacheKey, $value): void
                {
                    $this->held[serialize($cacheKey)] = $value;
                }
            };
            $device->setCache($cache);
            $pipeline = Harness::withHumanConfidence(Harness::element(Harness::answering()), [$device]);
            foreach ($requests as $headers) {
                $flowData = Harness::process($pipeline, $headers);
                $this->assertSame([], $flowData->errors);
                self::assertDeviceData($flowData);
            }
            $this->assertSame(2, $cache->hits);
        }
    }

    public function testWithoutDeviceDetectionTheElementAddsNoErrorAndGivesItsProperties(): void
    {
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([Harness::element(Harness::answering())], $logger);

        $flowData = Harness::process($pipeline, Harness::signed());

        $this->assertSame([], $flowData->errors);
        $this->assertSame([], $logger->messages);
        $this->assertNull($flowData->tryGet('device'));
        $this->assertSame('Verified', Harness::status($flowData));
    }

    private static function keepingLogger(): \fiftyone\pipeline\core\Logger
    {
        return new class ('debug') extends \fiftyone\pipeline\core\Logger {
            /** @var array<string> */
            public array $messages = [];

            public function logInternal(array $log): void
            {
                if ($log['level'] === 'warning' || $log['level'] === 'error') {
                    $this->messages[] = $log['message'];
                }
            }
        };
    }

    /**
     * The device data holds the values the stand-in for device detection
     * gives, and Human Confidence reads them as High.
     */
    private static function assertDeviceData(FlowData $flowData): void
    {
        $given = [];
        foreach ($flowData->get('device')->asDictionary() as $name => $value) {
            $given[$name] = $value->value;
        }
        self::assertSame([
            'iscrawler' => false,
            'haswebdriver' => false,
            'isheadless' => false,
            'isvisible' => true,
            'browserreleaseyear' => 2026,
            'browserreleaseage' => 1,
            'browserpreviewyear' => 0,
            'browserpreviewage' => 0,
            'browsername' => 'Chrome',
        ], $given);
        self::assertSame('High', Harness::humanConfidence($flowData));
    }

    /**
     * @param array<string, string> $headers
     */
    private function processed(array $headers): FlowData
    {
        $flowData = Harness::process(
            Harness::withHumanConfidence(Harness::element(Harness::answering())),
            $headers
        );
        $this->assertSame([], $flowData->errors);

        return $flowData;
    }
}
