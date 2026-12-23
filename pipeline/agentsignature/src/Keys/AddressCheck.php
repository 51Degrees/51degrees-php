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
     * The parts of an absolute address with a host, or null.
     *
     * @return null|array<string, int|string>
     */
    public static function parse(string $address): ?array
    {
        if (preg_match('~[\x00-\x20\x7f]~', $address) === 1) {
            return null;
        }
        $parts = parse_url($address);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) ||
            $parts['host'] === '') {
            return null;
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
     * and not written as an IP address in a range that only appears inside
     * a network.
     */
    public static function isSafe(string $address): bool
    {
        $parts = self::parse($address);
        if ($parts === null ||
            strtolower((string) $parts['scheme']) !== 'https' ||
            array_key_exists('user', $parts) ||
            array_key_exists('pass', $parts)) {
            return false;
        }
        $host = trim((string) $parts['host'], '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return !self::isPrivateAddress($host);
        }

        return !self::isOtherAddressForm($host);
    }

    /**
     * Whether a host that is not an IP address in its usual form could still
     * be read as one when the connection is made, so cannot be checked. An
     * IPv4 address can be written with fewer than four parts, as one number,
     * or with parts in hexadecimal or octal, as 127.1, 2130706433 or
     * 0x7f.0.0.1, and a name never ends in a label of digits alone. A zone
     * after a percent sign, as in fe80::1%eth0, names an interface, and a
     * percent sign has no place in a host name.
     */
    private static function isOtherAddressForm(string $host): bool
    {
        if (strpos($host, '%') !== false) {
            return true;
        }
        $labels = explode('.', rtrim($host, '.'));
        $last = strtolower((string) end($labels));

        return ($last !== '' && ctype_digit($last)) || strncmp($last, '0x', 2) === 0;
    }

    private static function isPrivateAddress(string $address): bool
    {
        $bytes = inet_pton($address);
        if ($bytes === false) {
            return true;
        }
        if (strlen($bytes) === 4) {
            $octets = array_values(unpack('C4', $bytes));

            return $octets[0] === 0 ||
                $octets[0] === 10 ||
                $octets[0] === 127 ||
                ($octets[0] === 172 && $octets[1] >= 16 && $octets[1] <= 31) ||
                ($octets[0] === 192 && $octets[1] === 168) ||
                ($octets[0] === 169 && $octets[1] === 254) ||
                ($octets[0] === 100 && $octets[1] >= 64 && $octets[1] <= 127);
        }
        $octets = array_values(unpack('C16', $bytes));
        // The unspecified address and the loopback address.
        if (substr($bytes, 0, 15) === str_repeat("\0", 15) &&
            ($octets[15] === 0 || $octets[15] === 1)) {
            return true;
        }
        // Link local fe80::/10, site local fec0::/10 and unique local
        // fc00::/7.
        if (($octets[0] === 0xfe && ($octets[1] & 0xc0) === 0x80) ||
            ($octets[0] === 0xfe && ($octets[1] & 0xc0) === 0xc0) ||
            ($octets[0] & 0xfe) === 0xfc) {
            return true;
        }
        // An IPv4 address mapped to IPv6.
        if (substr($bytes, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return self::isPrivateAddress((string) inet_ntop(substr($bytes, 12)));
        }

        return false;
    }
}
