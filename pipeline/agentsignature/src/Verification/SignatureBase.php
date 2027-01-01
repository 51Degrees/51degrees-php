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
use fiftyone\pipeline\agentsignature\Parsing\SfItem;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldSerializer;

/**
 * Builds the RFC 9421 signature base, the text the agent signed.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#rebuilding-the-signature-base
 */
final class SignatureBase
{
    public const SIGNATURE_PARAMS = '@signature-params';

    /**
     * What is taken off the ends of a header value, which RFC 9110 section
     * 5.6.3 has as spaces and tabs only.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9110#section-5.6.3
     */
    public const WHITESPACE = " \t";

    /** A base was built. */
    public const BUILT = 0;

    /** A component could not be rebuilt, or one is listed twice. */
    public const UNAVAILABLE = 1;

    /** The base would hold more than MAX_SIGNATURE_BASE_BYTES. */
    public const TOO_LARGE = 2;

    /**
     * Whether the covered components name one identifier more than once,
     * compared in their strict serialization, which RFC 9421 section 2.1
     * does not allow.
     *
     * @param array<SfItem> $components
     */
    public static function hasRepeatedIdentifier(array $components): bool
    {
        $seen = [];
        foreach ($components as $component) {
            try {
                $name = StructuredFieldSerializer::itemByName($component);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            if (isset($seen[$name])) {
                return true;
            }
            $seen[$name] = true;
        }

        return false;
    }

    /**
     * Builds the base, adding up its length in bytes as each value is
     * found, and stopping as soon as it passes the limit, before the base
     * is built.
     *
     * @param array<SfItem> $components
     * @param callable(string, SfItem): ?string $resolve gives the value of
     *   a component, or null where it cannot be rebuilt. A value that is
     *   not ASCII cannot be rebuilt either.
     * @param null|string $text the base, where it was built
     * @return int BUILT, UNAVAILABLE or TOO_LARGE
     */
    public static function build(
        array $components,
        string $signatureParams,
        callable $resolve,
        ?string &$text,
        int $limit = Constants::MAX_SIGNATURE_BASE_BYTES
    ): int {
        $text = null;
        $paramsLine = '"' . self::SIGNATURE_PARAMS . '": ' . $signatureParams;
        $length = strlen($paramsLine);
        $lines = [];
        $seen = [];
        foreach ($components as $component) {
            if (!is_string($component->value)) {
                return self::UNAVAILABLE;
            }
            try {
                $identifier = StructuredFieldSerializer::item($component);
                $name = StructuredFieldSerializer::itemByName($component);
            } catch (\InvalidArgumentException $e) {
                return self::UNAVAILABLE;
            }
            if (isset($seen[$name])) {
                return self::UNAVAILABLE;
            }
            $seen[$name] = true;
            $value = $resolve($component->value, $component);
            // The base is ASCII, so a value with any other character in it
            // cannot be part of one.
            if ($value === null || preg_match('~[\x80-\xff]~', $value) === 1) {
                return self::UNAVAILABLE;
            }
            $length += strlen($identifier) + 2 + strlen($value) + 1;
            if ($length > $limit) {
                return self::TOO_LARGE;
            }
            $lines[] = $identifier . ': ' . $value . "\n";
        }
        // With no component, the signature params line is the whole base.
        if ($length > $limit) {
            return self::TOO_LARGE;
        }
        $text = implode('', $lines) . $paramsLine;

        return self::BUILT;
    }

    /**
     * The @authority component: the host in lower case, without a port
     * that is empty or the default one for the scheme. A host in square
     * brackets keeps them, and only a port after the closing bracket is
     * removed. Where the scheme is not known, neither is its default port,
     * so a host with the default port of either scheme gives null.
     *
     * @see https://www.rfc-editor.org/rfc/rfc3986#section-6.2.3
     * @see https://www.rfc-editor.org/rfc/rfc9110#section-4.2.3
     */
    public static function authority(?string $host, ?string $scheme): ?string
    {
        $authority = $host === null ? '' : strtolower(trim($host, self::WHITESPACE));
        if ($authority === '') {
            return null;
        }
        // A value that starts with a colon has no host before the port.
        if ($authority[0] === ':') {
            return null;
        }
        $bracket = strrpos($authority, ']');
        $separator = strpos($authority, ':', $bracket === false ? 0 : $bracket);
        $port = $separator === false ? null : substr($authority, $separator);
        if ($scheme === null && ($port === ':80' || $port === ':443')) {
            return null;
        }
        if ($port === ':' || $port === ($scheme === 'http' ? ':80' : ':443')) {
            return substr($authority, 0, (int) $separator);
        }

        return $authority;
    }
}
