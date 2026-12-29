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

namespace fiftyone\pipeline\devicedetection\tests;

use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\Http\HttpTransfer;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\devicedetection\DeviceDetectionOnPremise;
use PHPUnit\Framework\TestCase;

/**
 * Device detection from the data file with the agent signature element in the
 * same Pipeline, before it or after it. The device data is what device
 * detection gives without the element, for each outcome of the signature. The
 * signature is made with the RFC 9421 Appendix B.1.4 test key.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
class AgentSignatureTests extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 ' .
        '(KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
    private const DIRECTORY = 'https://signature-agent.example/.well-known/http-message-signatures-directory';
    private const KEY_ID = 'poqkLGiymh_W0uP6PZFw-dvez3QJT5SolqXBCW38r0U';
    private const SEED = 'n4Ni-HpISpVObnQMW0wOhCKROaIKqKtW_2ZYb2p9KcU';
    public const PUBLIC_KEY = 'JrQLj5P_89iXES9-vFgrIy29clF9CC_oPPsw3c5D0bs';
    private const CREATED = 1735689600;
    private const NOW = 1735689700;

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function outcomes(): array
    {
        $cases = [];
        foreach (['Absent', 'Invalid', 'Unverified', 'Timeout', 'Verified'] as $status) {
            $cases[$status . ', after device detection'] = [$status, false];
            $cases[$status . ', before device detection'] = [$status, true];
        }

        return $cases;
    }

    /**
     * @dataProvider outcomes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
    public function testTheDeviceDataIsAsDeviceDetectionGivesIt(string $status, bool $first): void
    {
        $evidence = $status === 'Absent'
            ? []
            : self::signed($status === 'Invalid' ? self::CREATED + 10 : 4889289600);
        $element = $this->element(['Unverified' => 'error', 'Timeout' => 'hold'][$status] ?? 'answer');
        $device = new DeviceDetectionOnPremise();

        $without = self::process(self::pipeline([new DeviceDetectionOnPremise()]), $evidence);
        $with = self::process(self::pipeline($first ? [$element, $device] : [$device, $element]), $evidence);

        $this->assertSame([], $with->errors);
        $this->assertSame($status, $with->get('agent-signature')->get('AgentSignature')->value);
        $this->assertSame('Chrome', $with->get('device')->get('BrowserName')->value);
        $this->assertSame(self::deviceValues($without), self::deviceValues($with));
    }

    /**
     * Each device Property the data file has, with its value or the message
     * of one without, and what reading IsCrawler gives, which the free data
     * file does not have.
     *
     * @return array<string, mixed>
     */
    private static function deviceValues(FlowData $flowData): array
    {
        $values = [];
        foreach ($flowData->pipeline->getElement('device')->getProperties() as $property) {
            // What one process of the engine did, and not what it found.
            if (($property['category'] ?? '') === 'Device Metrics') {
                continue;
            }
            $value = $flowData->get('device')->get($property['name']);
            $values[$property['name']] = $value->hasValue ? $value->value : $value->noValueMessage;
        }
        try {
            $values['read IsCrawler'] = $flowData->get('device')->get('IsCrawler')->value;
        } catch (\Exception $e) {
            $values['read IsCrawler'] = $e->getMessage();
        }

        return $values;
    }

    /**
     * @param array<\fiftyone\pipeline\core\FlowElement> $elements
     */
    private static function pipeline(array $elements): Pipeline
    {
        return new Pipeline($elements, ['logger' => new Logger(null), 'suppressProcessExceptions' => true]);
    }

    /**
     * @param array<string, string> $evidence
     */
    private static function process(Pipeline $pipeline, array $evidence): FlowData
    {
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.user-agent', self::CHROME);
        $flowData->evidence->set('header.host', 'site.example');
        $flowData->evidence->set('header.protocol', 'https');
        foreach ($evidence as $key => $value) {
            $flowData->evidence->set($key, $value);
        }
        $flowData->process();

        return $flowData;
    }

    /**
     * The agent signature element, whose key directory answers, fails or
     * never answers.
     */
    private function element(string $directory): AgentSignatureElement
    {
        $client = new class ($directory) implements HttpClient {
            private string $directory;

            public function __construct(string $directory)
            {
                $this->directory = $directory;
            }

            public function start(string $url, array $headers, int $maxBytes, int $timeoutMs): HttpTransfer
            {
                $directory = $this->directory;

                return new class ($url, $directory) implements HttpTransfer {
                    private string $url;
                    private string $directory;

                    public function __construct(string $url, string $directory)
                    {
                        $this->url = $url;
                        $this->directory = $directory;
                    }

                    public function wait(int $milliseconds): ?HttpResponse
                    {
                        if ($this->directory === 'hold') {
                            usleep(min($milliseconds, 1000) * 1000);

                            return null;
                        }
                        if ($this->directory === 'error') {
                            return new HttpResponse(500, [], '', $this->url);
                        }

                        return new HttpResponse(
                            200,
                            ['content-type' => ['application/http-message-signatures-directory+json']],
                            (string) json_encode(['keys' => [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => AgentSignatureTests::PUBLIC_KEY]]]),
                            $this->url
                        );
                    }
                };
            }
        };

        return new AgentSignatureElement([
            'HttpClient' => $client,
            'Clock' => static fn (): float => (float) self::NOW,
            'WaitBudget' => 100,
        ]);
    }

    /**
     * The three headers of a request signed with the test key, as Evidence.
     *
     * @return array<string, string>
     */
    private static function signed(int $expires): array
    {
        $agent = '"https://signature-agent.example"';
        $params = '("@authority" "signature-agent";key="agent1");created=' . self::CREATED .
            ';expires=' . $expires . ';keyid="' . self::KEY_ID . '";alg="ed25519";tag="web-bot-auth"';
        $base = '"@authority": site.example' . "\n" .
            '"signature-agent";key="agent1": ' . $agent . "\n" .
            '"@signature-params": ' . $params;
        $seed = (string) base64_decode(strtr(self::SEED, '-_', '+/') . '=', true);
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));

        return [
            'header.signature' => 'sig1=:' . base64_encode(sodium_crypto_sign_detached($base, $secret)) . ':',
            'header.signature-input' => 'sig1=' . $params,
            'header.signature-agent' => 'agent1=' . $agent,
        ];
    }
}
