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

namespace fiftyone\pipeline\agentsignature\tests\classes;

/**
 * Signs requests with the RFC 9421 test keys, as an agent would, for the
 * tests. Its options and defaults are those of the .NET tests' signer, so
 * the two give the same headers.
 */
final class RequestSigner
{
    public const AGENT_ORIGIN = 'https://signature-agent.example';
    public const DIRECTORY_URL = self::AGENT_ORIGIN . '/.well-known/http-message-signatures-directory';
    public const ED25519_THUMBPRINT = 'poqkLGiymh_W0uP6PZFw-dvez3QJT5SolqXBCW38r0U';
    public const CREATED = 1735689600;
    public const EXPIRES = 4889289600;
    public const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 ' .
        '(KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

    /**
     * Signs a request, giving the Signature, Signature-Input and
     * Signature-Agent header values and the base.
     *
     * @param array<string, mixed> $options label, host, signatureAgent,
     *   signatureAgentLabel, created, expires, keyId, algorithm, tag,
     *   nonce, omitKeyId, coverAuthority, agentParameters, the parameters
     *   of the Signature-Agent member, extra, a list of
     *   [identifier, value] pairs, asToken, the names among keyid, alg and
     *   nonce written as a Token, and agentKeyAsToken
     * @return array{signature: string, input: string, agent: ?string, base: string}
     */
    public static function sign(array $options = []): array
    {
        $o = array_merge([
            'label' => 'sig1',
            'host' => 'site.example',
            'signatureAgent' => self::AGENT_ORIGIN,
            'signatureAgentLabel' => 'agent1',
            'created' => (string) self::CREATED,
            'expires' => (string) self::EXPIRES,
            'keyId' => self::ED25519_THUMBPRINT,
            'algorithm' => 'ed25519',
            'tag' => 'web-bot-auth',
            'nonce' => null,
            'omitKeyId' => false,
            'coverAuthority' => true,
            'extra' => [],
            'agentParameters' => '',
            'asToken' => [],
            'agentKeyAsToken' => false,
        ], $options);
        $quote = static function (string $name, string $value) use ($o): string {
            return in_array($name, $o['asToken'], true) ? $value : '"' . $value . '"';
        };

        $components = [];
        if ($o['coverAuthority']) {
            $components[] = ['"@authority"', strtolower($o['host'])];
        }
        $agentHeader = null;
        if ($o['signatureAgent'] !== null) {
            $quoted = '"' . $o['signatureAgent'] . '"' . $o['agentParameters'];
            if ($o['signatureAgentLabel'] === null) {
                $agentHeader = $quoted;
                $components[] = ['"signature-agent"', $quoted];
            } else {
                $agentHeader = $o['signatureAgentLabel'] . '=' . $quoted;
                $key = $o['agentKeyAsToken'] ? $o['signatureAgentLabel'] : '"' . $o['signatureAgentLabel'] . '"';
                $components[] = ['"signature-agent";key=' . $key, $quoted];
            }
        }
        foreach ($o['extra'] as $extra) {
            $components[] = $extra;
        }
        $params = '(' . implode(' ', array_column($components, 0)) . ')' .
            ';created=' . $o['created'] . ';expires=' . $o['expires'];
        if (!$o['omitKeyId']) {
            $params .= ';keyid=' . $quote('keyid', $o['keyId']);
        }
        if ($o['algorithm'] !== null) {
            $params .= ';alg=' . $quote('alg', $o['algorithm']);
        }
        if ($o['nonce'] !== null) {
            $params .= ';nonce=' . $quote('nonce', $o['nonce']);
        }
        if ($o['tag'] !== null) {
            $params .= ';tag="' . $o['tag'] . '"';
        }
        $base = '';
        foreach ($components as [$identifier, $value]) {
            $base .= $identifier . ': ' . $value . "\n";
        }
        $base .= '"@signature-params": ' . $params;

        return [
            'signature' => $o['label'] . '=:' . base64_encode(self::signBytes($base)) . ':',
            'input' => $o['label'] . '=' . $params,
            'agent' => $agentHeader,
            'base' => $base,
        ];
    }

    public static function signBytes(string $content): string
    {
        $key = self::key();
        $seed = self::decode($key['d']);
        $pair = sodium_crypto_sign_seed_keypair($seed);

        return sodium_crypto_sign_detached($content, sodium_crypto_sign_secretkey($pair));
    }

    /**
     * The public part of the test key as a key directory.
     */
    public static function directory(): string
    {
        $key = self::key();
        unset($key['d']);

        return (string) json_encode(['keys' => [$key]]);
    }

    /**
     * A key directory holding another Ed25519 key, not the test key, as a
     * directory reads once the test key is withdrawn.
     */
    public static function directoryWithoutTheKey(): string
    {
        return (string) json_encode(['keys' => [[
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => rtrim(strtr(base64_encode(str_repeat("\x42", 32)), '+/', '-_'), '='),
        ]]]);
    }

    /**
     * @return array<string, string>
     */
    private static function key(): array
    {
        return (array) json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ed25519.json'), true);
    }

    private static function decode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);

        return (string) base64_decode($padded, true);
    }
}
