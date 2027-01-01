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
 * Reads and checks the addresses that keys, cards and registries are
 * fetched from. Every address comes from a header the sender wrote, or a
 * document fetched because of one, so each is checked before a request is
 * made.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class AddressCheck
{
    /** The characters RFC 3986 section 2 allows in any part of an address, and a percent-encoded byte. */
    private const CHARACTERS = '[A-Za-z0-9._\~!$&\'()*+,;=:-]++|%[0-9A-Fa-f]{2}';

    /** A label of a name: a letter or a digit, then up to 62 of those, hyphens and underscores. */
    private const LABEL = '[A-Za-z0-9][A-Za-z0-9_-]{0,62}+';

    /**
     * An absolute address with a host, as RFC 3986 appendix A writes one,
     * where the host is an address in square brackets or a name made of
     * LABEL, with one dot between labels and an optional one at the end.
     */
    private const ADDRESS = '~^(?<scheme>[A-Za-z][A-Za-z0-9+.-]*+)://' .
        '(?:(?<user>(?:' . self::CHARACTERS . ')*+)@)?' .
        '(?<host>\[[0-9A-Fa-f:.]++\]|' . self::LABEL . '(?:\.' . self::LABEL . ')*+\.?+)' .
        '(?::(?<port>[0-9]*+))?' .
        '(?<path>(?:/(?:' . self::CHARACTERS . '|@)*+)*+)' .
        '(?:\?(?<query>(?:' . self::CHARACTERS . '|[@/?])*+))?' .
        '(?:\#(?<fragment>(?:' . self::CHARACTERS . '|[@/?])*+))?$~D';

    private const MAX_PORT = 65535;

    /**
     * The scheme of an absolute address in lower case, or null where the
     * text is not one.
     */
    public static function scheme(string $address): ?string
    {
        if (preg_match('~^([A-Za-z][A-Za-z0-9+.-]*):~', $address, $match) !== 1) {
            return null;
        }

        return strtolower($match[1]);
    }

    /**
     * The parts of an absolute address with a host, under the names
     * parse_url gives them, or null where the text is not one. It is read
     * here because parse_url takes characters no address holds. An empty
     * port is read as none.
     *
     * @return null|array<string, int|string>
     */
    public static function parse(string $address): ?array
    {
        if (preg_match(self::ADDRESS, $address, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $parts = [];
        foreach (['scheme', 'user', 'host', 'path', 'query', 'fragment'] as $name) {
            if (isset($match[$name])) {
                $parts[$name] = $match[$name];
            }
        }
        $host = (string) $match['host'];
        if ($host[0] === '[' &&
            filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
        $port = $match['port'] ?? '';
        if ($port !== '') {
            $digits = ltrim($port, '0');
            if (strlen($digits) > 5 || (int) $digits > self::MAX_PORT) {
                return null;
            }
            $parts['port'] = (int) $digits;
        }

        return $parts;
    }

    /**
     * The scheme, host in lower case, and a port other than the default,
     * of parts parse() gave.
     *
     * @param array<string, int|string> $parts
     */
    public static function origin(array $parts): string
    {
        $scheme = strtolower((string) $parts['scheme']);
        $origin = $scheme . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port']) &&
            !($scheme === 'https' && (int) $parts['port'] === 443) &&
            !($scheme === 'http' && (int) $parts['port'] === 80)) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }

    /**
     * Whether an address may be fetched: HTTPS, with no user information,
     * and, where it is written as an IP address, one that
     * isGloballyReachable allows.
     */
    public static function isSafe(string $address): bool
    {
        $parts = self::parse($address);
        if ($parts === null ||
            strtolower((string) $parts['scheme']) !== 'https' ||
            array_key_exists('user', $parts)) {
            return false;
        }
        $host = trim((string) $parts['host'], '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isGloballyReachable($host);
        }

        return !self::isOtherAddressForm($host);
    }

    /**
     * Whether a host that is not an IP address in its usual form is refused:
     * one whose last label is all digits or starts 0x. A host name does not
     * end in a label of digits.
     */
    private static function isOtherAddressForm(string $host): bool
    {
        $labels = explode('.', rtrim($host, '.'));
        $last = strtolower((string) end($labels));

        return ($last !== '' && ctype_digit($last)) || strncmp($last, '0x', 2) === 0;
    }

    /**
     * Every block the IANA IPv4 and IPv6 Special-Purpose Address Registries
     * mark False in the Globally Reachable column, with the blocks marked
     * N/A, or left blank, read as False too. RFC 6890 sections 2.2.2 and
     * 2.2.3 hold the two registries' entries, and RFC 8190 section 2.1
     * defines globally reachable. The versions used are the IPv4 registry
     * updated 2026-12-08 and the IPv6 registry updated 2025-10-09. The table
     * holds only the blocks the registries list.
     *
     * @see https://www.iana.org/assignments/iana-ipv4-special-registry/
     * @see https://www.iana.org/assignments/iana-ipv6-special-registry/
     */
    private const NOT_GLOBALLY_REACHABLE = [
        '0.0.0.0/8', '0.0.0.0/32', '10.0.0.0/8', '100.64.0.0/10',
        '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.0.0/29', '192.0.0.8/32', '192.0.0.170/32', '192.0.0.171/32',
        '192.0.2.0/24', '192.88.99.0/24', '192.88.99.2/32', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '240.0.0.0/4',
        '255.255.255.255/32',
        '::1/128', '::/128', '::ffff:0:0/96', '64:ff9b:1::/48', '100::/64',
        '100:0:0:1::/64', '2001::/23', '2001::/32', '2001:2::/48',
        '2001:10::/28', '2001:db8::/32', '2002::/16', '3fff::/20',
        '5f00::/16', 'fc00::/7', 'fe80::/10',
    ];

    /**
     * The blocks the same registries mark True that lie inside a block
     * above. The registries say those larger blocks hold no usable address
     * except by a more specific entry, so these stay reachable.
     */
    private const GLOBALLY_REACHABLE_WITHIN = [
        '192.0.0.9/32', '192.0.0.10/32', '2001:1::1/128', '2001:1::2/128',
        '2001:1::3/128', '2001:3::/32', '2001:4:112::/48', '2001:20::/28',
        '2001:30::/28',
    ];

    /** The IPv4 and IPv6 multicast blocks. */
    private const MULTICAST = ['224.0.0.0/4', 'ff00::/8'];

    /**
     * The IPv6 site-local block, which RFC 3879 deprecates and the
     * registries do not list.
     *
     * @see https://www.rfc-editor.org/rfc/rfc3879#section-4
     */
    private const SITE_LOCAL = ['fec0::/10'];

    /**
     * Whether an address written as an IP address may be connected to. It
     * may not where it is multicast or site-local, or where the registries
     * mark it as not globally reachable. An IPv6 address that carries an
     * IPv4 address may not where the IPv4 address it carries may not.
     *
     * @see https://www.rfc-editor.org/rfc/rfc6890#section-2.2.2
     * @see https://www.rfc-editor.org/rfc/rfc6890#section-2.2.3
     * @see https://www.rfc-editor.org/rfc/rfc8190#section-2.1
     */
    public static function isGloballyReachable(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $bytes = (string) inet_pton($address);
        if (self::inAny(self::MULTICAST, $bytes) ||
            self::inAny(self::SITE_LOCAL, $bytes) ||
            (self::inAny(self::NOT_GLOBALLY_REACHABLE, $bytes) &&
             !self::inAny(self::GLOBALLY_REACHABLE_WITHIN, $bytes))) {
            return false;
        }
        $carried = self::carriedIPv4($bytes);

        return $carried === null || self::isGloballyReachable((string) inet_ntop($carried));
    }

    /**
     * The IPv4 address that an IPv4-mapped address (RFC 4291 section
     * 2.5.5.2) carries, or the address given where it is not one.
     *
     * @see https://www.rfc-editor.org/rfc/rfc4291#section-2.5.5.2
     */
    public static function withoutMapping(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $address;
        }
        $bytes = (string) inet_pton($address);

        return self::inBlock('::ffff:0:0/96', $bytes) ? (string) inet_ntop(substr($bytes, 12)) : $address;
    }

    /**
     * The IPv4 address an IPv6 address carries, being an IPv4-mapped or
     * IPv4-compatible address (RFC 4291 section 2.5.5), a NAT64 address
     * (RFC 6052 section 2.2) or a 6to4 address (RFC 3056 section 2), as four
     * bytes, or null.
     */
    private static function carriedIPv4(string $bytes): ?string
    {
        if (strlen($bytes) !== 16) {
            return null;
        }
        if (self::inBlock('::ffff:0:0/96', $bytes) || self::inBlock('::/96', $bytes) ||
            self::inBlock('64:ff9b::/96', $bytes)) {
            return substr($bytes, 12, 4);
        }
        if (self::inBlock('64:ff9b:1::/48', $bytes)) {
            // A /48 prefix puts the first two octets in bits 48 to 63, and
            // the last two after the eight reserved bits 64 to 71.
            return substr($bytes, 6, 2) . substr($bytes, 9, 2);
        }
        if (self::inBlock('2002::/16', $bytes)) {
            return substr($bytes, 2, 4);
        }

        return null;
    }

    /**
     * An address an operator gave, or a registry lists, as a log entry shows
     * it, without its user information, query, and fragment. One that is no
     * HTTP or HTTPS address, and has an "@", is shown with no more than its
     * scheme.
     */
    public static function shown(string $url): string
    {
        $parts = self::parse($url);
        if ($parts !== null && in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
        }
        if (strpos($url, '@') !== false) {
            return (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url, $scheme) === 1 ? $scheme[0] : '') . '...';
        }

        return substr($url, 0, strcspn($url, '?#'));
    }

    /**
     * @param array<string> $blocks
     */
    private static function inAny(array $blocks, string $bytes): bool
    {
        foreach ($blocks as $block) {
            if (self::inBlock($block, $bytes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an address, as the bytes inet_pton gives, is in a block
     * written as an address and a prefix length.
     */
    private static function inBlock(string $block, string $bytes): bool
    {
        [$address, $length] = explode('/', $block);
        $prefix = (string) inet_pton($address);
        if (strlen($prefix) !== strlen($bytes)) {
            return false;
        }
        $whole = intdiv((int) $length, 8);
        if (substr($prefix, 0, $whole) !== substr($bytes, 0, $whole)) {
            return false;
        }
        $bits = (int) $length % 8;
        if ($bits === 0) {
            return true;
        }
        $mask = (0xff << (8 - $bits)) & 0xff;

        return (ord($prefix[$whole]) & $mask) === (ord($bytes[$whole]) & $mask);
    }
}
