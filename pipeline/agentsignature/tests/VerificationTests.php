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

use fiftyone\pipeline\agentsignature\Keys\JsonWebKey;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldParser;
use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\agentsignature\Verification\Base64Url;
use fiftyone\pipeline\agentsignature\Verification\JwkThumbprint;
use fiftyone\pipeline\agentsignature\Verification\SignatureVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each algorithm the element verifies checks out against the worked
 * examples of RFC 9421 Appendix B.2, and a changed base does not.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#algorithms
 */
class VerificationTests extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function examples(): array
    {
        $examples = [];
        foreach ((array) json_decode((string) file_get_contents(__DIR__ . '/fixtures/rfc9421_appendix_b.json'), true) as $example) {
            $examples[$example['section'] . ' ' . $example['algorithm']] = [$example];
        }

        return $examples;
    }

    /**
     * @dataProvider examples
     * @param array<string, mixed> $example
     */
    #[DataProvider('examples')]
    public function testEachAppendixBExampleChecksOutWhereItsAlgorithmIsSupported(array $example): void
    {
        $key = JsonWebKey::parse($example['key']);
        $this->assertNotNull($key);
        $signature = StructuredFieldParser::parseDictionary($example['signature_header'])[$example['label']]->bytes();
        [$algorithm, $supported] = SignatureVerifier::resolveAlgorithm($key, $example['algorithm']);

        $this->assertSame($example['algorithm'], $algorithm);
        $this->assertSame($example['supported'], $supported);
        $this->assertSame($supported, SignatureVerifier::verify($algorithm, $key, $example['signature_base'], (string) $signature));
        $this->assertFalse(SignatureVerifier::verify($algorithm, $key, $example['signature_base'] . ' ', (string) $signature));
    }

    public function testAnRsaKeyOfUpTo8192BitsIsUsedAndALongerOneIsNot(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/rsapss-limit.json'), true);
        $results = [];
        foreach ($fixture['keys'] as $entry) {
            $key = JsonWebKey::parse($entry['key']);
            $results[$entry['bits']] = SignatureVerifier::verify(
                'rsa-pss-sha512',
                $key,
                $fixture['base'],
                (string) base64_decode($entry['signature'])
            );
        }

        $this->assertSame([8192 => true, 8256 => false], $results);
    }

    public function testAnRsaKeyOfFewerThan2048BitsIsNotUsed(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/rsapss-minimum.json'), true);
        $results = [];
        foreach ($fixture['keys'] as $entry) {
            $key = JsonWebKey::parse($entry['key']);
            $results[$entry['bits']] = SignatureVerifier::verify(
                'rsa-pss-sha512',
                $key,
                $fixture['base'],
                (string) base64_decode($entry['signature'])
            );
        }

        $this->assertSame([1536 => false, 2047 => false, 2048 => true], $results);
    }

    public function testAnRsaModulusThatStartsWithAZeroOctetIsNotRead(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/rsapss-minimum.json'), true);
        $entry = array_values(array_filter($fixture['keys'], static fn (array $entry): bool => $entry['bits'] === 2048))[0];
        $results = [];
        foreach (['', "\0"] as $before) {
            $jwk = $entry['key'];
            $jwk['n'] = Base64Url::encode($before . Base64Url::decode($jwk['n']));
            $results[] = SignatureVerifier::verify(
                'rsa-pss-sha512',
                JsonWebKey::parse($jwk),
                $fixture['base'],
                (string) base64_decode($entry['signature'])
            );
        }

        $this->assertSame([true, false], $results);
    }

    public function testAKeyIsOfATypeOnlyWhereItsKtyAndCrvSaySoExactly(): void
    {
        $checked = [];
        foreach (self::examples() as $name => [$example]) {
            if (!$example['supported']) {
                continue;
            }
            $signature = (string) StructuredFieldParser::parseDictionary($example['signature_header'])[$example['label']]->bytes();
            $changes = [['kty' => strtolower($example['key']['kty'])], ['kty' => 'oct']];
            if (isset($example['key']['crv'])) {
                $changes[] = ['crv' => null];
                $changes[] = ['crv' => strtolower($example['key']['crv'])];
            }
            foreach ($changes as $change) {
                $key = JsonWebKey::parse(array_merge($example['key'], $change));

                $this->assertFalse(
                    SignatureVerifier::verify($example['algorithm'], $key, $example['signature_base'], $signature),
                    $name . ' ' . json_encode($change)
                );
            }
            $checked[$example['algorithm']] = true;
        }
        ksort($checked);

        $this->assertSame(['ecdsa-p256-sha256', 'ed25519', 'rsa-pss-sha512'], array_keys($checked));
    }

    /**
     * A key on another curve is for another algorithm than the one the
     * signature names, so the algorithm is unsupported.
     */
    public function testAnEcKeyWithItsCurveInAnotherCaseGivesAMismatchAndOneOnAnotherCurveIsUnsupported(): void
    {
        $results = [];
        foreach (['p-256', 'P-384'] as $curve) {
            $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, (string) json_encode(['keys' => [[
                'kty' => 'EC',
                'crv' => $curve,
                'x' => 'DIbIFztEMPD1C7DV2C-ACWnA_qELyoQZi8wj7r1dUUk',
                'y' => '6OvRC6QScFkweId2jgM8dI5S4mo6l6VTxY0VyC3l6gA',
                'kid' => 'k',
            ]]]));

            $flowData = Harness::process(
                Harness::pipeline([SourceEngine::desktopChrome(), Harness::element($client)]),
                Harness::signed(['keyId' => 'k', 'algorithm' => 'ecdsa-p256-sha256'])
            );

            $results[$curve] = [Harness::status($flowData), Harness::reason($flowData)];
        }

        $this->assertSame([
            'p-256' => ['Invalid', 'SignatureMismatch'],
            'P-384' => ['Unverified', 'UnsupportedAlgorithm'],
        ], $results);
    }

    public function testAKeyWithNoCurveOrOneInAnotherCaseGivesAMismatchAndTheAlgorithmSigned(): void
    {
        $key = json_decode(RequestSigner::directory(), true)['keys'][0];
        $key['kid'] = 'k';
        foreach ([['crv' => null], ['crv' => 'ed25519'], ['kty' => 'okp']] as $change) {
            $client = (new FakeHttpClient())->addDirectory(
                RequestSigner::DIRECTORY_URL,
                (string) json_encode(['keys' => [array_merge($key, $change)]])
            );

            $flowData = Harness::process(
                Harness::pipeline([SourceEngine::desktopChrome(), Harness::element($client)]),
                Harness::signed(['keyId' => 'k'])
            );

            $this->assertSame(
                ['Invalid', 'SignatureMismatch', 'ed25519'],
                [Harness::status($flowData), Harness::reason($flowData), $flowData->get('agent-signature')->get('AgentSignatureAlgorithm')->value],
                (string) json_encode($change)
            );
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: ?string, 2: array{0: string, 1: string, 2: ?string}}>
     */
    public static function keysWithNoType(): array
    {
        $mismatch = ['Invalid', 'SignatureMismatch'];

        return [
            'the signature names the algorithm' => [[], 'ed25519', [...$mismatch, 'ed25519']],
            'the key names it' => [['alg' => 'EdDSA'], null, [...$mismatch, 'ed25519']],
            'neither names it' => [[], null, [...$mismatch, null]],
            'an empty kty' => [['kty' => ''], null, [...$mismatch, null]],
            'a kty that is not text' => [['kty' => 1], 'ed25519', [...$mismatch, 'ed25519']],
            'a shared secret algorithm' => [[], 'hmac-sha256', ['Unverified', 'UnsupportedAlgorithm', 'hmac-sha256']],
            'the two name different ones' => [['alg' => 'PS512'], 'ed25519', ['Unverified', 'UnsupportedAlgorithm', 'ed25519']],
        ];
    }

    /**
     * A key with no kty cannot be read, so a signature that names it does
     * not check out.
     *
     * @dataProvider keysWithNoType
     * @param array<string, mixed> $change
     * @param array{0: string, 1: string, 2: ?string} $expected
     */
    #[DataProvider('keysWithNoType')]
    public function testAKeyWithNoTypeGivesAMismatch(array $change, ?string $algorithm, array $expected): void
    {
        $key = json_decode(RequestSigner::directory(), true)['keys'][0];
        unset($key['kty']);
        $key = array_merge($key, ['kid' => 'k'], $change);

        $this->assertSame($expected, self::answer([$key], ['keyId' => 'k', 'algorithm' => $algorithm]));
    }

    public function testAKeyWithATypeIsFoundBeforeOneWithNone(): void
    {
        $key = json_decode(RequestSigner::directory(), true)['keys'][0];
        $key['kid'] = 'k';
        $untyped = $key;
        unset($untyped['kty']);

        foreach ([[$untyped, $key], [$key, $untyped]] as $keys) {
            $this->assertSame(['Verified', 'Verified', 'ed25519'], self::answer($keys, ['keyId' => 'k']));
        }
    }

    /**
     * The status, the reason, and the algorithm of a request signed with the
     * options, where the key directory holds the keys.
     *
     * @param array<array<string, mixed>> $keys
     * @param array<string, mixed> $options
     * @return array{0: string, 1: string, 2: ?string}
     */
    private static function answer(array $keys, array $options): array
    {
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, (string) json_encode(['keys' => $keys]));
        $flowData = Harness::process(Harness::pipeline([Harness::element($client)]), Harness::signed($options));
        $algorithm = $flowData->get('agent-signature')->get('AgentSignatureAlgorithm');

        return [Harness::status($flowData), Harness::reason($flowData), $algorithm->hasValue ? $algorithm->value : null];
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function thumbprints(): array
    {
        $vectors = [];
        foreach ((array) json_decode((string) file_get_contents(__DIR__ . '/fixtures/jwk_thumbprint_vectors.json'), true) as $vector) {
            $vectors[(string) $vector['name']] = [$vector];
        }

        return $vectors;
    }

    /**
     * @dataProvider thumbprints
     * @param array<string, mixed> $vector
     */
    #[DataProvider('thumbprints')]
    public function testTheThumbprintIsThatOfRfc7638(array $vector): void
    {
        $key = JsonWebKey::parse((array) json_decode($vector['jwk'], true));

        $this->assertSame($vector['precompute'], bin2hex((string) JwkThumbprint::canonicalJson($key)));
        $this->assertSame($vector['thumbprint'], JwkThumbprint::compute($key));
    }

    public function testTheAlgorithmTheKeyAndTheSignatureNameMustAgree(): void
    {
        $key = JsonWebKey::parse(['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'AAAA']);

        $this->assertSame(['ed25519', true], SignatureVerifier::resolveAlgorithm($key, null));
        $this->assertSame(['ed25519', true], SignatureVerifier::resolveAlgorithm($key, 'ED25519'));
        $this->assertSame(['rsa-pss-sha512', false], SignatureVerifier::resolveAlgorithm($key, 'rsa-pss-sha512'));
        $this->assertSame(['RSA', false], SignatureVerifier::resolveAlgorithm(JsonWebKey::parse(['kty' => 'RSA']), null));
        $this->assertSame(['hmac-sha256', false], SignatureVerifier::resolveAlgorithm(JsonWebKey::parse(['kty' => 'oct']), null));
    }
}
