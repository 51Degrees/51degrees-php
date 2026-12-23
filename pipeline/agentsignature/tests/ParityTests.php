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
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the shared parity corpus, the requests the .NET Agent Signature
 * Element was given and what it answered, and checks this element gives
 * the same status, reason and IsCrawler for each. Where the rule this
 * package follows gives another answer, the case names it.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#setting-iscrawler
 */
class ParityTests extends TestCase
{
    private const AGENT_ORIGIN = 'https://signature-agent.example';
    private const DIRECTORY_URL = self::AGENT_ORIGIN . '/.well-known/http-message-signatures-directory';

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $cases = [];
        $corpus = json_decode((string) file_get_contents(__DIR__ . '/fixtures/web-bot-auth-corpus.json'), true);
        foreach ((array) $corpus as $case) {
            $cases[(string) $case['name']] = [$case];
        }

        return $cases;
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testTheElementGivesWhatDotNetGives(array $case): void
    {
        $flowData = self::processCase($case);

        $expected = [
            $case['ruleAgentSignature'] ?? $case['agentSignature'],
            $case['ruleAgentSignatureReason'] ?? $case['agentSignatureReason'],
            $case['ruleIsCrawler'] ?? $case['isCrawler'],
        ];
        $this->assertSame([], $flowData->errors);
        $this->assertSame($expected, [
            Harness::status($flowData),
            Harness::reason($flowData),
            Harness::isCrawler($flowData),
        ], (string) $case['description']);
    }

    public function testTheCorpusHoldsTheFourOutcomesAndOneRuledDifference(): void
    {
        $statuses = [];
        $ruled = [];
        foreach (self::cases() as $name => [$case]) {
            if ($case['isCrawler'] === true) {
                $statuses[$case['agentSignature']] = true;
            }
            if (isset($case['rule'])) {
                $ruled[] = $name;
            }
        }
        ksort($statuses);

        $this->assertSame(['Invalid', 'Timeout', 'Unverified', 'Verified'], array_keys($statuses));
        $this->assertSame(['tag-as-token'], $ruled);
    }

    /**
     * Runs a case as the .NET runner does: a device source with IsCrawler
     * false, the element with a fixed clock, and each header's lines joined
     * with a comma and a space after the spaces and tabs around each line
     * are taken off, as an HTTP server gives them.
     *
     * @param array<string, mixed> $case
     */
    private static function processCase(array $case): FlowData
    {
        $client = new FakeHttpClient();
        $key = json_decode((string) file_get_contents(__DIR__ . '/fixtures/ed25519.json'), true);
        unset($key['d']);
        $ordered = [];
        foreach (['kty', 'kid', 'use', 'alg', 'crv', 'x', 'y', 'n', 'e'] as $name) {
            if (isset($key[$name])) {
                $ordered[$name] = $key[$name];
            }
        }
        if ($case['directory'] === 'error') {
            $client->addStatus(self::DIRECTORY_URL, 500);
        } else {
            $client->addDirectory(self::DIRECTORY_URL, (string) json_encode(['keys' => [$ordered]]));
        }
        $client->held = $case['directory'] === 'held';
        $element = Harness::element($client, [
            'WaitBudget' => $case['directory'] === 'held' ? 200 : 5000,
        ]);
        $pipeline = Harness::pipeline(
            [new SourceEngine('device', ['IsCrawler' => false]), $element],
            new Logger(null)
        );
        $headers = [];
        foreach ((array) $case['headers'] as $name => $lines) {
            $headers[(string) $name] = implode(', ', array_map(
                static fn (string $line): string => trim($line, " \t"),
                (array) $lines
            ));
        }

        // The corpus was signed by .NET over the host example.com.
        return Harness::process($pipeline, $headers, [], 'example.com');
    }
}
