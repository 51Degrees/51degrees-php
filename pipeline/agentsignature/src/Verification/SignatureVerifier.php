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

namespace fiftyone\pipeline\agentsignature\Verification;

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Keys\JsonWebKey;

/**
 * Settles the algorithm from the key and the alg parameter, and checks a
 * signature with it. Ed25519 is checked with sodium, and RSA-PSS and ECDSA
 * with OpenSSL.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#algorithms
 */
final class SignatureVerifier
{
    private const RSA_ENCRYPTION_OID = "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01";
    private const EC_PUBLIC_KEY_OID = "\x2a\x86\x48\xce\x3d\x02\x01";
    private const P256_OID = "\x2a\x86\x48\xce\x3d\x03\x01\x07";
    private const SHA512_BYTES = 64;

    /**
     * The algorithm, as [name, supported]. A key with no kty cannot be read,
     * so where nothing names an algorithm for it the name is empty, and
     * verify() gives false.
     *
     * @return array{0: string, 1: bool}
     */
    public static function resolveAlgorithm(JsonWebKey $key, ?string $signatureAlgorithm): array
    {
        $fromKey = self::fromKey($key);
        $fromSignature = $signatureAlgorithm === null || $signatureAlgorithm === ''
            ? null
            : strtolower($signatureAlgorithm);
        if ($fromKey !== null && $fromSignature !== null && $fromKey !== $fromSignature) {
            return [$fromSignature, false];
        }
        $chosen = $fromSignature ?? $fromKey;
        if ($chosen === null && $key->keyType === '') {
            return ['', true];
        }
        if ($chosen === null) {
            return [$key->algorithm ?? $key->keyType, false];
        }

        return [$chosen, self::isSupported($chosen)];
    }

    public static function isSupported(string $algorithm): bool
    {
        return $algorithm === Constants::ALGORITHM_ED25519 ||
            $algorithm === Constants::ALGORITHM_RSA_PSS_SHA512 ||
            $algorithm === Constants::ALGORITHM_ECDSA_P256_SHA256;
    }

    /**
     * Whether the signature checks out. A key that cannot be read, or that
     * is not of the type the algorithm uses, counts as a signature that does
     * not. The names of key types and curves are case-sensitive.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7517#section-4.1
     * @see https://www.rfc-editor.org/rfc/rfc7518#section-6
     * @see https://www.rfc-editor.org/rfc/rfc8037#section-2
     */
    public static function verify(string $algorithm, JsonWebKey $key, string $base, string $signature): bool
    {
        try {
            switch ($algorithm) {
                case Constants::ALGORITHM_ED25519:
                    return self::verifyEd25519($key, $base, $signature);
                case Constants::ALGORITHM_RSA_PSS_SHA512:
                    return self::verifyRsaPss($key, $base, $signature);
                case Constants::ALGORITHM_ECDSA_P256_SHA256:
                    return self::verifyEcdsa($key, $base, $signature);
                default:
                    return false;
            }
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function fromKey(JsonWebKey $key): ?string
    {
        if ($key->algorithm !== null && $key->algorithm !== '') {
            switch (strtoupper($key->algorithm)) {
                case 'EDDSA':
                    return Constants::ALGORITHM_ED25519;
                case 'PS512':
                    return Constants::ALGORITHM_RSA_PSS_SHA512;
                case 'ES256':
                    return Constants::ALGORITHM_ECDSA_P256_SHA256;
                case 'HS256':
                    return Constants::ALGORITHM_HMAC_SHA256;
                default:
                    return strtolower($key->algorithm);
            }
        }
        switch ($key->keyType) {
            case 'OKP':
                return $key->curve === 'Ed25519'
                    ? Constants::ALGORITHM_ED25519
                    : ($key->curve === null ? null : strtolower($key->curve));
            case 'EC':
                // The name in another case still says which algorithm the key
                // is for, and verifyEcdsa does not read a key written so.
                $curve = $key->curve === null ? null : strtolower($key->curve);

                return $curve === 'p-256' ? Constants::ALGORITHM_ECDSA_P256_SHA256 : $curve;
            case 'oct':
                return Constants::ALGORITHM_HMAC_SHA256;
            default:
                return null;
        }
    }

    private static function verifyEd25519(JsonWebKey $key, string $base, string $signature): bool
    {
        $publicKey = Base64Url::decode($key->x);
        if ($key->keyType !== 'OKP' || $key->curve !== 'Ed25519' ||
            $publicKey === null ||
            strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ||
            strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, $base, $publicKey);
    }

    /**
     * RSASSA-PSS with SHA-512, MGF1 with SHA-512 and a 64 byte salt, as RFC
     * 9421 section 3.3.1 specifies. OpenSSL gives the raw RSA operation, and
     * the EMSA-PSS check of RFC 8017 section 9.1.2 is made here.
     */
    private static function verifyRsaPss(JsonWebKey $key, string $base, string $signature): bool
    {
        $modulus = Base64Url::decode($key->modulus);
        $exponent = Base64Url::decode($key->exponent);
        // RFC 7518 section 6.3.1.1 writes the modulus in the fewest octets
        // that hold it, so one that starts with a zero octet is not read.
        if ($key->keyType !== 'RSA' || $modulus === null || $exponent === null ||
            strncmp($modulus, "\0", 1) === 0) {
            return false;
        }
        $exponent = ltrim($exponent, "\0");
        $bits = self::bitLength($modulus);
        if ($bits < Constants::MIN_RSA_MODULUS_BITS || $bits > Constants::MAX_RSA_MODULUS_BITS || $exponent === '') {
            return false;
        }
        $length = strlen($modulus);
        if (strlen($signature) !== $length || strcmp($signature, $modulus) >= 0) {
            return false;
        }
        $der = self::sequence(
            self::sequence(self::oid(self::RSA_ENCRYPTION_OID) . "\x05\x00") .
            self::bitString(self::sequence(self::integer($modulus) . self::integer($exponent)))
        );
        $publicKey = openssl_pkey_get_public(self::pem($der));
        if ($publicKey === false) {
            return false;
        }
        $encoded = '';
        if (!openssl_public_decrypt($signature, $encoded, $publicKey, OPENSSL_NO_PADDING)) {
            return false;
        }
        $encoded = str_pad($encoded, $length, "\0", STR_PAD_LEFT);

        return self::emsaPssVerify($base, $encoded, $bits - 1);
    }

    private static function emsaPssVerify(string $message, string $encoded, int $emBits): bool
    {
        $hashLength = self::SHA512_BYTES;
        $saltLength = self::SHA512_BYTES;
        $emLength = intdiv($emBits + 7, 8);
        // The encoded message is the last emLength bytes, and any byte
        // before them is zero.
        $leading = substr($encoded, 0, strlen($encoded) - $emLength);
        if (trim($leading, "\0") !== '') {
            return false;
        }
        $em = substr($encoded, -$emLength);
        if ($emLength < $hashLength + $saltLength + 2 || substr($em, -1) !== "\xbc") {
            return false;
        }
        $maskedDb = substr($em, 0, $emLength - $hashLength - 1);
        $hash = substr($em, $emLength - $hashLength - 1, $hashLength);
        $unusedBits = 8 * $emLength - $emBits;
        $topMask = (0xff << (8 - $unusedBits)) & 0xff;
        if ((ord($maskedDb[0]) & $topMask) !== 0) {
            return false;
        }
        $db = $maskedDb ^ self::mgf1($hash, strlen($maskedDb));
        $db[0] = chr(ord($db[0]) & (0xff >> $unusedBits));
        $padding = $emLength - $hashLength - $saltLength - 2;
        if (trim(substr($db, 0, $padding), "\0") !== '' || $db[$padding] !== "\x01") {
            return false;
        }
        $salt = substr($db, -$saltLength);
        $expected = hash('sha512', str_repeat("\0", 8) . hash('sha512', $message, true) . $salt, true);

        return hash_equals($expected, $hash);
    }

    private static function mgf1(string $seed, int $length): string
    {
        $mask = '';
        for ($counter = 0; strlen($mask) < $length; ++$counter) {
            $mask .= hash('sha512', $seed . pack('N', $counter), true);
        }

        return substr($mask, 0, $length);
    }

    /**
     * ECDSA on P-256 with SHA-256, whose signature is the 64 byte pairing
     * of r and s that RFC 9421 section 3.3.4 specifies.
     */
    private static function verifyEcdsa(JsonWebKey $key, string $base, string $signature): bool
    {
        $x = Base64Url::decode($key->x);
        $y = Base64Url::decode($key->y);
        if ($key->keyType !== 'EC' || $key->curve !== 'P-256' ||
            $x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32 ||
            strlen($signature) !== 64) {
            return false;
        }
        $der = self::sequence(
            self::sequence(self::oid(self::EC_PUBLIC_KEY_OID) . self::oid(self::P256_OID)) .
            self::bitString("\x04" . $x . $y)
        );
        $publicKey = openssl_pkey_get_public(self::pem($der));
        if ($publicKey === false) {
            return false;
        }
        $derSignature = self::sequence(
            self::integer(substr($signature, 0, 32)) . self::integer(substr($signature, 32))
        );

        return openssl_verify($base, $derSignature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function bitLength(string $value): int
    {
        $value = ltrim($value, "\0");
        if ($value === '') {
            return 0;
        }
        $bits = (strlen($value) - 1) * 8;
        for ($top = ord($value[0]); $top !== 0; $top >>= 1) {
            ++$bits;
        }

        return $bits;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" .
            chunk_split(base64_encode($der), 64, "\n") .
            "-----END PUBLIC KEY-----\n";
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function sequence(string $content): string
    {
        return "\x30" . self::length(strlen($content)) . $content;
    }

    private static function oid(string $content): string
    {
        return "\x06" . self::length(strlen($content)) . $content;
    }

    private static function bitString(string $content): string
    {
        return "\x03" . self::length(strlen($content) + 1) . "\0" . $content;
    }

    /**
     * An unsigned big-endian number as a DER INTEGER.
     */
    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0" . $bytes;
        }

        return "\x02" . self::length(strlen($bytes)) . $bytes;
    }
}
