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

namespace fiftyone\pipeline\agentsignature\Verification;

use fiftyone\pipeline\agentsignature\Keys\JsonWebKey;

/**
 * The RFC 7638 thumbprint of a key, which the keyid signature parameter
 * carries.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class JwkThumbprint
{
    public static function compute(JsonWebKey $key): ?string
    {
        $canonical = self::canonicalJson($key);

        return $canonical === null
            ? null
            : Base64Url::encode(hash('sha256', $canonical, true));
    }

    /**
     * The required members of the key in name order, with no spaces.
     */
    public static function canonicalJson(JsonWebKey $key): ?string
    {
        switch ($key->keyType) {
            case 'OKP':
                $members = ['crv' => $key->curve, 'kty' => $key->keyType, 'x' => $key->x];
                break;
            case 'EC':
                $members = ['crv' => $key->curve, 'kty' => $key->keyType, 'x' => $key->x, 'y' => $key->y];
                break;
            case 'RSA':
                $members = ['e' => $key->exponent, 'kty' => $key->keyType, 'n' => $key->modulus];
                break;
            default:
                return null;
        }
        $parts = [];
        foreach ($members as $name => $value) {
            if ($value === null || $value === '') {
                return null;
            }
            $parts[] = '"' . $name . '":"' . self::escape($value) . '"';
        }

        return '{' . implode(',', $parts) . '}';
    }

    private static function escape(string $value): string
    {
        $text = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $character = $value[$i];
            if ($character === '"' || $character === '\\') {
                $text .= '\\' . $character;
            } elseif (ord($character) < 0x20) {
                $text .= sprintf('\\u%04x', ord($character));
            } else {
                $text .= $character;
            }
        }

        return $text;
    }
}
