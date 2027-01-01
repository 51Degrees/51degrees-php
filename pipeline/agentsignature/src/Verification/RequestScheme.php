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

/**
 * Settles the scheme a request's signature is checked with, which decides
 * @scheme, the start of @target-uri, and the port @authority leaves out.
 *
 * RFC 9112 section 3.3 has a server use the scheme its configuration fixes,
 * or the one a trusted gateway gives, and otherwise the connection's.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#rebuilding-the-signature-base
 * @see https://www.rfc-editor.org/rfc/rfc9112#section-3.3
 */
final class RequestScheme
{
    /**
     * The Evidence that says how the request reached this server. The
     * element accepts these keys and does not list them.
     */
    public const CONNECTION_KEY = 'server.request-scheme';
    public const FORWARDED_KEY = 'header.forwarded';
    public const ORIGIN_PROTO_KEY = 'header.x-origin-proto';
    public const FORWARDED_PROTO_KEY = 'header.x-forwarded-proto';

    /** The headers a gateway gives the scheme in. */
    public const GATEWAY_KEYS = [
        self::FORWARDED_KEY,
        self::ORIGIN_PROTO_KEY,
        self::FORWARDED_PROTO_KEY,
    ];

    /**
     * One name and value of a Forwarded element, as RFC 7239 section 4 has
     * it. The value is a token or a quoted string, and nothing is allowed
     * around the equals sign.
     */
    private const FORWARDED_PAIR = '~\G([!#$%&\'*+\-.^_`|\~0-9A-Za-z]++)=' .
        '(?:([!#$%&\'*+\-.^_`|\~0-9A-Za-z]++)|' .
        '"((?:[\t \x21\x23-\x5b\x5d-\x7e\x80-\xff]++|\\\\[\t \x21-\x7e\x80-\xff])*+)")~';

    /**
     * The scheme of a request made to this server.
     *
     * @param callable(string): mixed $get gives the value of an Evidence
     *   key, or null where it is not there
     * @param null|string $fixed the scheme every request to the site has,
     *   or null where none is set
     * @param bool $trustGateway whether the gateway's headers count
     * @return null|string http or https, or null where it is not known
     */
    public static function of(callable $get, ?string $fixed, bool $trustGateway): ?string
    {
        if ($fixed !== null) {
            return $fixed;
        }
        if ($trustGateway) {
            $schemes = self::gatewaySchemes($get);
            if ($schemes !== []) {
                return count($schemes) === 1 ? $schemes[0] : null;
            }
        }
        $connection = $get(self::CONNECTION_KEY);
        if ($connection !== null) {
            return self::named($connection);
        }
        // With one of the gateway's headers there, header.protocol can be
        // what the header says, so it does not settle the scheme.
        foreach (self::GATEWAY_KEYS as $key) {
            if ($get($key) !== null) {
                return null;
            }
        }

        return self::named($get('header.protocol'));
    }

    /**
     * The scheme a header or Evidence value names, in any letter case and
     * without the white space around it.
     *
     * @param mixed $value
     * @return null|string http or https, or null where it names neither
     */
    public static function named($value): ?string
    {
        return is_string($value) ? self::exact(trim($value, SignatureBase::WHITESPACE)) : null;
    }

    /**
     * The scheme a value is, in any letter case.
     *
     * @return null|string http or https, or null where it is neither
     */
    private static function exact(string $value): ?string
    {
        $scheme = strtolower($value);

        return $scheme === 'http' || $scheme === 'https' ? $scheme : null;
    }

    /**
     * Each different scheme the gateway in front of this server gives, with
     * a null where one of its headers names none. It is empty where no
     * header gives a scheme.
     *
     * @return array<null|string>
     */
    private static function gatewaySchemes(callable $get): array
    {
        $schemes = [];
        $forwarded = $get(self::FORWARDED_KEY);
        if ($forwarded !== null) {
            $givesNone = false;
            $scheme = self::forwarded($forwarded, $givesNone);
            if (!$givesNone) {
                $schemes[] = $scheme;
            }
        }
        $originProto = $get(self::ORIGIN_PROTO_KEY);
        if ($originProto !== null) {
            // A list is neither scheme, so it names none.
            $schemes[] = self::named($originProto);
        }
        $forwardedProto = $get(self::FORWARDED_PROTO_KEY);
        if ($forwardedProto !== null) {
            // The last value of a list is the one the nearest gateway wrote.
            $comma = is_string($forwardedProto) ? strrpos($forwardedProto, ',') : false;
            $schemes[] = self::named($comma === false ? $forwardedProto : substr($forwardedProto, $comma + 1));
        }

        $different = [];
        foreach ($schemes as $scheme) {
            if (!in_array($scheme, $different, true)) {
                $different[] = $scheme;
            }
        }

        return $different;
    }

    /**
     * The scheme the last element of a Forwarded header gives. Each proxy
     * adds its element after those already there, so the last is the one the
     * nearest gateway wrote. An element that is empty is ignored, as RFC
     * 9110 section 5.6.1.2 requires.
     *
     * @param mixed $header
     * @param bool $givesNone set to true where the last element has no proto
     * @return null|string http or https, or null where the last element has
     *   no proto, or the header is empty, cannot be parsed, or names another
     *   scheme
     */
    private static function forwarded($header, bool &$givesNone): ?string
    {
        if (!is_string($header)) {
            return null;
        }
        $length = strlen($header);
        $last = null;
        $position = 0;
        while (true) {
            $position += strspn($header, SignatureBase::WHITESPACE, $position);
            $start = $position;
            $pairs = [];
            while (true) {
                if (strspn($header, " \t;,", $position, 1) === 0 &&
                    preg_match(self::FORWARDED_PAIR, $header, $match, 0, $position) === 1) {
                    $name = strtolower($match[1]);
                    if (array_key_exists($name, $pairs)) {
                        // A name given twice in an element leaves its value
                        // unsettled.
                        return null;
                    }
                    $pairs[$name] = isset($match[3])
                        ? preg_replace('~\\\\(.)~', '$1', $match[3])
                        : $match[2];
                    $position += strlen($match[0]);
                }
                if ($position >= $length || $header[$position] !== ';') {
                    break;
                }
                ++$position;
            }
            if ($position > $start) {
                $last = $pairs;
            }
            $position += strspn($header, SignatureBase::WHITESPACE, $position);
            if ($position >= $length) {
                break;
            }
            if ($header[$position] !== ',') {
                return null;
            }
            ++$position;
        }
        if ($last === null) {
            return null;
        }
        $givesNone = !array_key_exists('proto', $last);

        // White space inside the quotes is part of the value.
        return $givesNone ? null : self::exact((string) $last['proto']);
    }
}
