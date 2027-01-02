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

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Verification\JwkThumbprint;

/**
 * A JSON Web Key from a key directory.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class JsonWebKey
{
    /** The kty, or an empty string where the key has none that is text. */
    public string $keyType;
    public ?string $keyId = null;
    public ?string $use = null;
    public ?string $algorithm = null;
    public ?string $curve = null;
    public ?string $x = null;
    public ?string $y = null;
    public ?string $modulus = null;
    public ?string $exponent = null;
    public ?int $notBefore = null;
    public ?int $expires = null;
    public bool $timesWereInMilliseconds = false;
    private ?string $thumbprint = null;

    private function __construct(string $keyType)
    {
        $this->keyType = $keyType;
    }

    /**
     * The key. One with no kty is given too, and no signature checks out
     * with it.
     *
     * @param array<string, mixed> $source
     */
    public static function parse(array $source): ?self
    {
        $key = new self(Json::string($source, 'kty') ?? '');
        $key->keyId = Json::string($source, 'kid');
        $key->use = Json::string($source, 'use');
        $key->algorithm = Json::string($source, 'alg');
        $key->curve = Json::string($source, 'crv');
        $key->x = Json::string($source, 'x');
        $key->y = Json::string($source, 'y');
        $key->modulus = Json::string($source, 'n');
        $key->exponent = Json::string($source, 'e');
        $key->notBefore = $key->readTime(Json::number($source, 'nbf'));
        $key->expires = $key->readTime(Json::number($source, 'exp'));

        return $key;
    }

    /**
     * The RFC 7638 thumbprint, or an empty string for a key that has none.
     */
    public function thumbprint(): string
    {
        if ($this->thumbprint === null) {
            $this->thumbprint = JwkThumbprint::compute($this) ?? '';
        }

        return $this->thumbprint;
    }

    /**
     * Whether the key was valid at a time, in Unix seconds.
     */
    public function isValidAt(int $when): bool
    {
        return !($this->notBefore !== null && $when < $this->notBefore) &&
            !($this->expires !== null && $when > $this->expires);
    }

    /**
     * A time in seconds, or a time in milliseconds divided by 1,000, as at
     * least one published directory serves milliseconds. It is null where the
     * time is out of the range from MIN_UNIX_SECONDS to MAX_UNIX_SECONDS.
     *
     * @param null|int|float $value
     */
    private function readTime($value): ?int
    {
        if ($value === null) {
            return null;
        }
        if ($value > Constants::MILLISECOND_THRESHOLD) {
            $this->timesWereInMilliseconds = true;

            $value = is_int($value) ? intdiv($value, 1000) : $value / 1000;
        }

        return $value < Constants::MIN_UNIX_SECONDS || $value > Constants::MAX_UNIX_SECONDS
            ? null
            : (int) $value;
    }
}
