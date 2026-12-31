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

use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\core\FlowData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A signature that another server passed on in the query Evidence, where
 * forwarded Evidence is not trusted.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
class SignaturePassedOnTests extends TestCase
{
    private const TEXT = 'sig1=("@authority");tag="web-bot-auth"';
    private const PASSED_ON = ['Unverified', 'ForwardedNotTrusted'];
    private const NONE = ['Absent', 'NoSignature'];

    /**
     * @return array<string, array{0: array<string, string>, 1: array{0: string, 1: string}}>
     */
    public static function cases(): array
    {
        $both = static fn (string $signature, string $input): array => [
            'query.signature' => $signature,
            'query.signature-input' => $input,
        ];
        $sent = $both('x', self::TEXT);

        return [
            'signature alone' => [['query.signature' => 'x'], self::NONE],
            'signature-input alone' => [['query.signature-input' => self::TEXT], self::NONE],
            'no text' => [$both('x', 'sig1=("@authority");tag="other"'), self::NONE],
            'an empty signature' => [$both('', self::TEXT), self::NONE],
            'a signature of spaces and tabs' => [$both(" \t", self::TEXT), self::NONE],
            'a signature-input of spaces' => [$both('x', '   '), self::NONE],
            'both' => [$sent, self::PASSED_ON],
            'both, with empty headers' => [
                ['header.signature' => '', 'header.signature-input' => " \t"] + $sent,
                self::PASSED_ON,
            ],
            'an input that cannot be parsed' => [$both('x', ')(;;web-bot-auth'), self::PASSED_ON],
            'the text in other letters' => [$both('x', 'sig1=();tag="Web-Bot-Auth"'), self::NONE],
            'the text in the second of two joined values' => [$both('x', 'a=1,' . self::TEXT), self::PASSED_ON],
            'keys in other letters' => [
                ['QUERY.Signature' => 'x', 'QUERY.Signature-Input' => self::TEXT],
                self::PASSED_ON,
            ],
            'one signature header' => [
                ['header.signature' => 'sig1=:AAAA:'] + $sent,
                ['Invalid', 'Malformed'],
            ],
            'both signature headers' => [
                [
                    'header.signature' => 'sig1=:AAAA:',
                    'header.signature-input' => 'sig1=("@authority");tag="other"',
                ] + $sent,
                ['Invalid', 'TagMismatch'],
            ],
        ];
    }

    /**
     * @dataProvider cases
     * @param array<string, string> $evidence
     * @param array{0: string, 1: string} $expected
     */
    #[DataProvider('cases')]
    public function testTheAnswerForEachCase(array $evidence, array $expected): void
    {
        $client = new FakeHttpClient();
        $flowData = self::check($evidence, $client);

        $this->assertSame($expected, [Harness::status($flowData), Harness::reason($flowData)]);
        $this->assertFalse(Harness::isCrawler($flowData));
        $this->assertSame([], $client->started);
    }

    public function testAnAddressAndAForm(): void
    {
        $sent = ['signature' => 'x', 'signature-input' => self::TEXT];
        foreach (['GET', 'POST'] as $method) {
            $flowData = Harness::withHumanConfidence(Harness::element(new FakeHttpClient()))->createFlowData();
            $flowData->evidence->setFromWebRequest(
                ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/page', 'HTTP_HOST' => 'site.example'],
                [],
                $sent
            );
            $flowData->process();
            $this->assertSame(self::PASSED_ON, [Harness::status($flowData), Harness::reason($flowData)]);
        }
    }

    public function testNoOtherPropertyHasAValue(): void
    {
        $data = self::check(['query.signature' => 'x', 'query.signature-input' => self::TEXT])->get('agent-signature');
        $messages = array_fill_keys(
            ['Agent', 'KeyId', 'Algorithm', 'Created', 'Expires', 'Nonce'],
            'The signature was not in the request headers, so this element did not check it.'
        ) + ['Purpose' => 'The signature was not verified so the directory was not read']
            + array_fill_keys(['Name', 'ProductToken', 'CardUrl'], 'No agent card available');
        foreach ($messages as $name => $message) {
            $value = $data->get('AgentSignature' . $name);
            $this->assertFalse($value->hasValue, $name);
            $this->assertSame($message, $value->noValueMessage, $name);
        }
    }

    public function testItIsNotTheAnswerWhereForwardedEvidenceIsTrusted(): void
    {
        $flowData = self::check(
            ['query.signature' => 'x', 'query.signature-input' => self::TEXT],
            null,
            ['TrustForwardedEvidence' => true]
        );

        $this->assertSame(['Invalid', 'Malformed'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    /**
     * @param array<string, string> $evidence
     * @param array<string, mixed> $settings
     */
    private static function check(array $evidence, ?FakeHttpClient $client = null, array $settings = []): FlowData
    {
        $element = Harness::element($client ?? new FakeHttpClient(), $settings);

        return Harness::process(Harness::withHumanConfidence($element), [], $evidence);
    }
}
