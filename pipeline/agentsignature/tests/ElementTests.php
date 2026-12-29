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

use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\agentsignature\Verification\SignatureBase;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\PipelineBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The steps of the process, the element's properties and settings, and
 * where it goes in the Pipeline.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#process
 */
class ElementTests extends TestCase
{
    public function testARequestWithNoSignatureIsAbsentWithAReasonForEveryProperty(): void
    {
        $flowData = self::processed([]);
        $data = $flowData->get('agent-signature');

        $this->assertSame('Absent', $data->get('AgentSignature')->value);
        $this->assertSame('NoSignature', $data->get('AgentSignatureReason')->value);
        foreach (['AgentSignatureAgent', 'AgentSignatureKeyId', 'AgentSignatureCreated', 'AgentSignatureNonce'] as $name) {
            $this->assertFalse($data->get($name)->hasValue);
            $this->assertSame('No signature headers were present in the request', $data->get($name)->noValueMessage);
        }
        $this->assertSame('No agent card available', $data->get('AgentSignatureName')->noValueMessage);
    }

    public function testAVerifiedSignatureReportsWhatItCarried(): void
    {
        $data = self::processed(Harness::signed(['nonce' => 'n1']))->get('agent-signature');

        $this->assertSame('Verified', $data->get('agentsignature')->value);
        $this->assertSame('https://signature-agent.example', $data->get('AgentSignatureAgent')->value);
        $this->assertSame(RequestSigner::ED25519_THUMBPRINT, $data->get('AgentSignatureKeyId')->value);
        $this->assertSame('ed25519', $data->get('AgentSignatureAlgorithm')->value);
        $this->assertSame(RequestSigner::CREATED, $data->get('AgentSignatureCreated')->value->getTimestamp());
        $this->assertSame(RequestSigner::EXPIRES, $data->get('AgentSignatureExpires')->value->getTimestamp());
        $this->assertSame('n1', $data->get('AgentSignatureNonce')->value);
        $this->assertSame('The agent does not say what its keys are for', $data->get('AgentSignaturePurpose')->noValueMessage);
    }

    public function testANonceWrittenAsATokenIsNotReported(): void
    {
        $data = self::processed(Harness::signed(['nonce' => 'n1', 'asToken' => ['nonce']]))->get('agent-signature');

        $this->assertSame('Verified', $data->get('agentsignature')->value);
        $this->assertFalse($data->get('AgentSignatureNonce')->hasValue);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function steps(): array
    {
        return [
            'created out of range' => [['created' => '999999999999999'], 'Invalid', 'Malformed'],
            'no keyid' => [['omitKeyId' => true], 'Invalid', 'MissingParameter'],
            'created in the future' => [['created' => (string) (Harness::NOW + 120)], 'Invalid', 'NotYetValid'],
            'expired' => [['expires' => (string) (Harness::NOW - 120)], 'Invalid', 'Expired'],
            'not bound to the request' => [['coverAuthority' => false], 'Invalid', 'UnboundSignature'],
            'a header outside the accepted Evidence' => [['extra' => [['"content-type"', 'text/html']]], 'Unverified', 'ComponentUnavailable'],
            'a request line the Evidence lacks' => [['extra' => [['"@method"', 'GET']]], 'Unverified', 'ComponentUnavailable'],
            'a key the directory lacks' => [['keyId' => 'unknown'], 'Invalid', 'UnknownKey'],
            'an algorithm the key does not have' => [['algorithm' => 'rsa-pss-sha512'], 'Unverified', 'UnsupportedAlgorithm'],
            'no agent' => [['signatureAgent' => null], 'Unverified', 'NoAgent'],
            'the keyid as a Token' => [['asToken' => ['keyid']], 'Invalid', 'MissingParameter'],
            'an algorithm the key does not have, as a Token' => [['algorithm' => 'rsa-pss-sha512', 'asToken' => ['alg']], 'Verified', 'Verified'],
            'the agent key as a Token' => [['agentKeyAsToken' => true], 'Unverified', 'NoAgent'],
            'sf on the authority' => [['extra' => [['"@authority";sf', 'site.example']]], 'Unverified', 'ComponentUnavailable'],
            'bs on the authority' => [['extra' => [['"@authority";bs', 'site.example']]], 'Unverified', 'ComponentUnavailable'],
            'tr on the scheme' => [['extra' => [['"@scheme";tr', 'https']]], 'Unverified', 'ComponentUnavailable'],
            'sf set to false on the scheme' => [['extra' => [['"@scheme";sf=?0', 'https']]], 'Unverified', 'ComponentUnavailable'],
            'sf after a key' => [['extra' => [['"signature-agent";key="agent1";sf', '"https://signature-agent.example"']]], 'Unverified', 'ComponentUnavailable'],
            'bs before a key' => [['extra' => [['"signature-agent";bs;key="agent1"', '"https://signature-agent.example"']]], 'Unverified', 'ComponentUnavailable'],
            'a Signature key as a Token' => [['extra' => [['"signature";key=sig1', 'x']]], 'Unverified', 'ComponentUnavailable'],
            'a Signature-Input key as a Token' => [['extra' => [['"signature-input";key=sig1', 'x']]], 'Unverified', 'ComponentUnavailable'],
            'a Signature key as a String, rebuilt' => [['extra' => [['"signature";key="sig1"', 'x']]], 'Invalid', 'SignatureMismatch'],
            'a Signature-Input key as a String, rebuilt' => [['extra' => [['"signature-input";key="sig1"', 'x']]], 'Invalid', 'SignatureMismatch'],
        ];
    }

    /**
     * @dataProvider steps
     * @param array<string, mixed> $options
     */
    #[DataProvider('steps')]
    public function testEachStepGivesItsStatusAndReason(array $options, string $status, string $reason): void
    {
        $flowData = self::processed(Harness::signed($options));

        $this->assertSame([$status, $reason], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testTheRequestLineIsReadFromTheServerEvidence(): void
    {
        $headers = Harness::signed(['extra' => [['"@method"', 'GET'], ['"@path"', '/a'], ['"@query"', '?b=1']]]);

        $flowData = Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())]),
            $headers,
            ['server.request-method' => 'GET', 'server.request-path' => '/a', 'server.request-query' => 'b=1']
        );

        $this->assertSame('Verified', Harness::status($flowData));
    }

    /**
     * A signature over the authority or the target URI is checked against
     * the authority of a request target in absolute form, and not against
     * the Host header. An empty port is left out of both, and the host
     * Evidence keeps it.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9421#section-2.2.3
     */
    public function testAnAbsoluteTargetIsCheckedAgainstItsAuthority(): void
    {
        $pipeline = Harness::pipeline([Harness::element(Harness::answering())]);
        foreach ([
            'target.example:8080' => 'target.example:8080',
            'target.example:' => 'target.example',
            '[::1]:' => '[::1]',
        ] as $sent => $authority) {
            $results = [];
            foreach ([$authority, 'other.example'] as $host) {
                foreach (['"@authority"' => $host, '"@target-uri"' => 'http://' . $host . '/a?b=1'] as $component => $value) {
                    $server = [
                        'REQUEST_METHOD' => 'GET',
                        'REQUEST_URI' => 'http://' . $sent . '/a?b=1',
                        'HTTP_HOST' => 'other.example',
                    ];
                    foreach (Harness::signed(['coverAuthority' => false, 'extra' => [[$component, $value]]]) as $name => $header) {
                        $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $header;
                    }
                    $flowData = $pipeline->createFlowData();
                    $flowData->evidence->setFromWebRequest($server, [], []);
                    $flowData->process();
                    $results[] = Harness::reason($flowData);

                    $this->assertSame($sent, $flowData->evidence->get('header.host'));
                }
            }

            $this->assertSame(['Verified', 'Verified', 'SignatureMismatch', 'SignatureMismatch'], $results, $sent);
        }
    }

    /**
     * A target in absolute form that names no host leaves the authority and
     * the target URI out of the request, whatever the Host header says.
     */
    public function testAnAbsoluteTargetWithNoHostHasNoAuthority(): void
    {
        $pipeline = Harness::pipeline([Harness::element(Harness::answering())]);
        foreach (['http:///a?b=1', 'http://user@/a?b=1'] as $target) {
            foreach (['"@authority"' => 'other.example', '"@target-uri"' => 'http://other.example/a?b=1'] as $component => $value) {
                $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $target, 'HTTP_HOST' => 'other.example'];
                foreach (Harness::signed(['coverAuthority' => false, 'extra' => [[$component, $value]]]) as $name => $header) {
                    $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $header;
                }
                $flowData = $pipeline->createFlowData();
                $flowData->evidence->setFromWebRequest($server, [], []);
                $flowData->process();

                $this->assertSame(['Unverified', 'ComponentUnavailable'], [Harness::status($flowData), Harness::reason($flowData)], $target . ' with ' . $component);
            }
        }
    }

    /**
     * A target in absolute form with no path has an empty path in the
     * Evidence, which a signature covers as /.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9421#section-2.2.6
     */
    public function testAnEmptyPathIsCoveredAsASlash(): void
    {
        $pipeline = Harness::pipeline([Harness::element(Harness::answering())]);
        foreach (['', '?b=1'] as $query) {
            $signed = [
                ['"@path"', '/', 'Verified'],
                ['"@path"', '', 'SignatureMismatch'],
                ['"@target-uri"', 'http://target.example/' . $query, 'Verified'],
                ['"@target-uri"', 'http://target.example' . $query, 'SignatureMismatch'],
            ];
            foreach ($signed as [$component, $value, $reason]) {
                $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => 'http://target.example' . $query, 'HTTP_HOST' => 'target.example'];
                // A signature has to cover the host too, and @target-uri does.
                $extra = $component === '"@path"' ? [['"@authority"', 'target.example']] : [];
                $extra[] = [$component, $value];
                foreach (Harness::signed(['coverAuthority' => false, 'extra' => $extra]) as $name => $header) {
                    $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $header;
                }
                $flowData = $pipeline->createFlowData();
                $flowData->evidence->setFromWebRequest($server, [], []);
                $flowData->process();

                $this->assertSame('', $flowData->evidence->get('server.request-path'));
                $this->assertSame($reason, Harness::reason($flowData), $component . ' over "' . $value . '"');
            }
        }
    }

    /**
     * The base is ASCII, so a value that is not ASCII cannot be rebuilt,
     * whatever text was signed.
     */
    public function testAComponentWhoseValueIsNotAsciiCannotBeRebuilt(): void
    {
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())]);
        foreach (["/caf\u{e9}", '/caf?'] as $signed) {
            $headers = Harness::signed(['extra' => [['"@path"', $signed]]]);

            $flowData = Harness::process($pipeline, $headers, ['server.request-path' => "/caf\u{e9}"]);

            $this->assertSame(['Unverified', 'ComponentUnavailable'], [Harness::status($flowData), Harness::reason($flowData)]);
        }
    }

    /**
     * Any other character stays part of the authority, so the base differs
     * from the one signed.
     */
    public function testOnlySpacesAndTabsAreTakenOffTheHostForTheAuthority(): void
    {
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())]);
        $results = [];
        foreach ([" \t", "\n", "\r", "\x0b", "\0"] as $after) {
            $results[] = Harness::reason(Harness::process($pipeline, Harness::signed(), [], 'site.example' . $after));
        }

        $this->assertSame(['Verified', 'SignatureMismatch', 'SignatureMismatch', 'SignatureMismatch', 'SignatureMismatch'], $results);
    }

    public function testAnEmptyPortIsNoPartOfTheAuthority(): void
    {
        foreach (['http', 'https', null] as $scheme) {
            $authorities = [];
            foreach (['example.com:', '[::1]:', ':', 'example.com:8080'] as $host) {
                $authorities[] = SignatureBase::authority($host, $scheme);
            }

            $this->assertSame(['example.com', '[::1]', null, 'example.com:8080'], $authorities);
        }
    }

    /**
     * An empty port after the host is left out of the authority and the
     * target URI, as the default one is.
     */
    public function testAnEmptyPortIsLeftOutOfTheAuthorityAndTheTargetUri(): void
    {
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())]);
        foreach (['http', 'https'] as $scheme) {
            foreach (['Example.com:' => 'example.com', '[::1]:' => '[::1]', " example.com: \t" => 'example.com'] as $host => $authority) {
                foreach (['"@authority"' => $authority, '"@target-uri"' => $scheme . '://' . $authority . '/p'] as $component => $value) {
                    $headers = Harness::signed(['coverAuthority' => false, 'extra' => [[$component, $value]]]);

                    $flowData = Harness::process($pipeline, $headers, ['header.protocol' => $scheme, 'server.request-path' => '/p', 'server.request-query' => ''], $host);

                    $this->assertSame(['Verified', 'Verified'], [Harness::status($flowData), Harness::reason($flowData)], $component . ' from "' . $host . '" over ' . $scheme);
                }
            }
        }
    }

    /**
     * A Host header that starts with a colon names no host. Each component
     * is signed over the value with the default port removed and over the
     * value as sent.
     */
    public function testAHostThatStartsWithAColonGivesNoAuthorityAndNoTargetUri(): void
    {
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())]);
        foreach ([':443' => '', ':' => ':', ':8443' => ':8443', ' :443' => '', '::1' => '::1'] as $host => $rebuilt) {
            foreach ([$rebuilt, trim($host)] as $authority) {
                foreach (['"@authority"' => $authority, '"@target-uri"' => 'https://' . $authority . '/p'] as $component => $value) {
                    $headers = Harness::signed(['coverAuthority' => false, 'extra' => [[$component, $value]]]);

                    $flowData = Harness::process($pipeline, $headers, ['server.request-path' => '/p', 'server.request-query' => ''], $host);

                    $this->assertSame(['Unverified', 'ComponentUnavailable'], [Harness::status($flowData), Harness::reason($flowData)], $component . ' from "' . $host . '"');
                }
            }
        }
    }

    public function testOnlySpacesAndTabsAreTakenOffAHeaderAndTheScheme(): void
    {
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())]);
        $headers = Harness::signed(['extra' => [['"@scheme"', 'https'], ['"host"', 'site.example']]]);
        $results = [];
        foreach ([" \t", "\x0b", "\0"] as $around) {
            $protocol = Harness::process($pipeline, $headers, ['header.protocol' => $around . 'https' . $around]);
            $host = Harness::process($pipeline, $headers, ['header.host' => $around . 'site.example' . $around]);
            $results[] = [Harness::reason($protocol), Harness::reason($host)];
        }

        $this->assertSame([['Verified', 'Verified'], ['ComponentUnavailable', 'SignatureMismatch'], ['ComponentUnavailable', 'SignatureMismatch']], $results);
    }

    public function testAMaximumLifetimeMakesALongSignatureExpired(): void
    {
        $flowData = self::processed(Harness::signed(), ['MaxLifetime' => 1000]);

        $this->assertSame(['Invalid', 'Expired'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testAnInlineDirectoryIsRefusedUnlessAllowed(): void
    {
        $inline = 'data:application/http-message-signatures-directory+json;base64,' .
            base64_encode(RequestSigner::directory());
        $headers = Harness::signed(['signatureAgent' => $inline]);

        $refused = self::processed($headers);
        $allowed = self::processed($headers, ['AllowInlineDirectory' => true]);

        $this->assertSame(['Unverified', 'InlineDirectory'], [Harness::status($refused), Harness::reason($refused)]);
        $this->assertSame('Verified', Harness::status($allowed));
    }

    public function testTheLegacySignatureAgentFormIsReadUnlessTurnedOff(): void
    {
        $headers = Harness::signed(['signatureAgentLabel' => null]);

        $this->assertSame('Verified', Harness::status(self::processed($headers)));
        $off = self::processed($headers, ['AllowLegacySignatureAgent' => false]);
        $this->assertSame(['Invalid', 'Malformed'], [Harness::status($off), Harness::reason($off)]);
    }

    public function testTheFirstOfSeveralTaggedSignaturesThatVerifiesAnswers(): void
    {
        $bad = Harness::signed(['label' => 'sig0', 'keyId' => 'unknown']);
        $good = Harness::signed();

        $flowData = self::processed([
            'Signature' => $bad['Signature'] . ', ' . $good['Signature'],
            'Signature-Input' => $bad['Signature-Input'] . ', ' . $good['Signature-Input'],
            'Signature-Agent' => $good['Signature-Agent'],
        ]);

        $this->assertSame('Verified', Harness::status($flowData));
    }

    public function testNoMoreThanThreeTaggedSignaturesAreChecked(): void
    {
        $signatures = [];
        $inputs = [];
        foreach (['sig0', 'sig2', 'sig3'] as $label) {
            $bad = Harness::signed(['label' => $label, 'keyId' => 'unknown']);
            $signatures[] = $bad['Signature'];
            $inputs[] = $bad['Signature-Input'];
        }
        $good = Harness::signed();

        $flowData = self::processed([
            'Signature' => implode(', ', $signatures) . ', ' . $good['Signature'],
            'Signature-Input' => implode(', ', $inputs) . ', ' . $good['Signature-Input'],
            'Signature-Agent' => $good['Signature-Agent'],
        ]);

        $this->assertSame(['Invalid', 'UnknownKey'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testASharedSecretIsLoggedOnceForEachKey(): void
    {
        $logger = self::keepingLogger();
        $client = (new FakeHttpClient())->addDirectory(
            RequestSigner::DIRECTORY_URL,
            '{"keys":[{"kty":"oct","kid":"secret"}]}'
        );
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), Harness::element($client)], $logger);
        $headers = Harness::signed(['keyId' => 'secret', 'algorithm' => 'hmac-sha256']);

        $first = Harness::process($pipeline, $headers);
        Harness::process($pipeline, $headers);

        $this->assertSame(['Unverified', 'UnsupportedAlgorithm'], [Harness::status($first), Harness::reason($first)]);
        $this->assertCount(1, array_filter($logger->messages, fn (string $m) => strpos($m, 'shared secret') !== false));
    }

    public function testDeviceDetectionAfterTheElementWritesOneWarning(): void
    {
        $after = self::keepingLogger();
        $before = self::keepingLogger();

        Harness::pipeline([Harness::element(Harness::answering()), SourceEngine::desktopChrome()], $after);
        Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())], $before);

        $this->assertCount(1, $after->messages);
        $this->assertStringContainsString('after device detection', $after->messages[0]);
        $this->assertSame([], $before->messages);
    }

    public function testTheElementAcceptsOnlyItsEvidence(): void
    {
        $plain = new AgentSignatureElement();
        $trusting = new AgentSignatureElement(['TrustForwardedEvidence' => true]);

        foreach (['header.signature', 'header.Signature-Input', 'header.signature-agent', 'header.host',
            'header.protocol', 'server.request-method', 'server.request-path', 'server.request-query'] as $key) {
            $this->assertTrue($plain->filterEvidenceKey($key), $key);
            $this->assertTrue($trusting->filterEvidenceKey($key), $key);
        }
        foreach (['query.signature', 'query.signature-input'] as $key) {
            $this->assertTrue($plain->filterEvidenceKey($key), $key);
            $this->assertTrue($trusting->filterEvidenceKey($key), $key);
        }
        foreach (['query.signature-agent', 'query.host', 'query.request-path'] as $key) {
            $this->assertFalse($plain->filterEvidenceKey($key), $key);
            $this->assertTrue($trusting->filterEvidenceKey($key), $key);
        }
        $this->assertFalse($plain->filterEvidenceKey('header.user-agent'));
        $this->assertFalse($plain->filterEvidenceKey('header.content-type'));
        $this->assertFalse($trusting->filterEvidenceKey('query.content-type'));
    }

    public function testTheElementListsItsProperties(): void
    {
        $element = new AgentSignatureElement();

        $this->assertSame('agent-signature', $element->dataKey);
        $this->assertSame(['device'], $element->getSharedDataKeys());
        $this->assertCount(12, $element->getProperties());
        $this->assertSame('AgentSignature', $element->getProperties()['agentsignature']['name']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function badSettings(): array
    {
        return [
            'an unknown name' => [['WaitBudgetMs' => 1]],
            'a negative period' => [['WaitBudget' => -1]],
            'a period over a year' => [['CacheLifetime' => 365 * 24 * 60 * 60 * 1000 + 1]],
            'a cache of no directories' => [['CacheSize' => 0]],
            'no bytes to read' => [['MaxResponseBytes' => 0]],
            'a flag that is not one' => [['AllowInlineDirectory' => 'yes']],
            'a client that is not one' => [['HttpClient' => new \stdClass()]],
        ];
    }

    /**
     * @dataProvider badSettings
     * @param array<string, mixed> $settings
     */
    #[DataProvider('badSettings')]
    public function testABadSettingIsRefusedWhenTheElementIsBuilt(array $settings): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AgentSignatureElement($settings);
    }

    public function testTheElementIsBuiltFromAConfigurationFile(): void
    {
        $pipeline = (new PipelineBuilder())->buildFromConfig([
            'PipelineOptions' => ['Elements' => [[
                'BuilderName' => AgentSignatureElement::class,
                'BuildParameters' => ['waitBudget' => 100, 'TrustForwardedEvidence' => 'true', 'FixedScheme' => 'https', 'Registry' => 'https://registry.example/list'],
            ]]],
        ]);

        $this->assertTrue($pipeline->getElement('agent-signature')->filterEvidenceKey('query.signature'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('http or https, in lower case');
        (new PipelineBuilder())->buildFromConfig([
            'PipelineOptions' => ['Elements' => [[
                'BuilderName' => AgentSignatureElement::class,
                'BuildParameters' => ['FixedScheme' => 'HTTPS'],
            ]]],
        ]);
    }

    public function testARegistryAtAnAddressThatMayNotBeFetchedIsIgnoredWithAWarning(): void
    {
        $logger = self::keepingLogger();

        Harness::pipeline([new AgentSignatureElement(['Registry' => ['http://registry.example/list', 'https://10.0.0.1/list']])], $logger);

        $this->assertCount(2, $logger->messages);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $settings
     */
    private static function processed(array $headers, array $settings = []): FlowData
    {
        return Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering(), $settings)]),
            $headers
        );
    }

    private static function keepingLogger(): Logger
    {
        return new class ('debug') extends Logger {
            /** @var array<string> */
            public array $messages = [];

            public function logInternal(array $log): void
            {
                if ($log['level'] === 'warning') {
                    $this->messages[] = $log['message'];
                }
            }
        };
    }
}
