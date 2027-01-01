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

namespace fiftyone\pipeline\agentsignature\Keys;

/**
 * A key directory: an object with a keys list holding at least one key.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class KeyDirectory
{
    /** @var array<JsonWebKey> */
    public array $keys;
    public ?string $purpose;
    public ?string $signatureAgent;
    public bool $timesWereInMilliseconds;

    /**
     * @param array<JsonWebKey> $keys
     */
    private function __construct(array $keys, ?string $purpose, ?string $signatureAgent, bool $milliseconds)
    {
        $this->keys = $keys;
        $this->purpose = $purpose;
        $this->signatureAgent = $signatureAgent;
        $this->timesWereInMilliseconds = $milliseconds;
    }

    public static function fromJson(string $json): ?self
    {
        $root = Json::object($json);

        return $root === null ? null : self::fromObject($root);
    }

    /**
     * @param array<string, mixed> $root
     */
    public static function fromObject(array $root): ?self
    {
        $list = Json::list($root, 'keys');
        if ($list === null) {
            return null;
        }
        $keys = [];
        $milliseconds = false;
        foreach ($list as $item) {
            if (is_array($item)) {
                $key = JsonWebKey::parse($item);
                if ($key !== null) {
                    $keys[] = $key;
                    $milliseconds = $milliseconds || $key->timesWereInMilliseconds;
                }
            }
        }
        if ($keys === []) {
            return null;
        }

        return new self(
            $keys,
            Json::string($root, 'purpose'),
            Json::string($root, 'signature_agent'),
            $milliseconds
        );
    }

    /**
     * The key a keyid names, matched first against each key's thumbprint
     * and then against its kid. A key with no kty is given only where no
     * other key matches.
     */
    public function findKey(?string $keyId): ?JsonWebKey
    {
        if ($keyId === null || $keyId === '') {
            return null;
        }
        foreach ($this->keys as $key) {
            if ($key->thumbprint() === $keyId) {
                return $key;
            }
        }
        $untyped = null;
        foreach ($this->keys as $key) {
            if ($key->keyId === $keyId) {
                if ($key->keyType !== '') {
                    return $key;
                }
                $untyped ??= $key;
            }
        }

        return $untyped;
    }
}
