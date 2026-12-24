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

namespace fiftyone\pipeline\agentsignature\Http;

use fiftyone\pipeline\agentsignature\Keys\AddressCheck;

/**
 * The HttpClient the element makes for itself, which uses curl and never
 * follows a redirect, since the address fetched is chosen by whoever sent
 * the request.
 *
 * The client resolves the host name itself, once, checks each address it
 * gets with AddressCheck::isGloballyReachable, and has curl connect to the
 * first address that passed, then to the next where curl can't connect.
 * A name under localhost is loopback (RFC 6761 section 6.3), so it is
 * refused with no lookup. Where no address passes, the fetch fails with
 * the reason 'the address may not be fetched', and where the name has no
 * address, with 'the name has no address'. curl reads no proxy from the
 * environment, so the connection goes to the address checked, or to the
 * one the connect function given to the constructor maps it to, which
 * only the tests give.
 *
 * @see https://www.rfc-editor.org/rfc/rfc6761#section-6.3
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#start-up-activity
 */
final class CurlHttpClient implements HttpClient
{
    /** The reason a fetch fails where no address passes. */
    public const REFUSED_ADDRESS = 'the address may not be fetched';

    /** The reason a fetch fails where the host name has no address. */
    public const NO_ADDRESS = 'the name has no address';

    /** The reason a fetch fails where the name lookup used its time limit. */
    public const LOOKUP_TOO_LONG = 'the name lookup took longer than the time limit';

    private ?string $caFile;

    /** @var \Closure(string): array<string> */
    private \Closure $lookup;

    /** @var \Closure(string): string */
    private \Closure $connect;

    /**
     * @param null|string $caFile a file of the certificate authorities to
     *   trust in place of the system's, or null for the system's
     * @param null|\Closure(string): array<string> $lookup gives the
     *   addresses of a host name, or null for the system's resolver
     * @param null|\Closure(string): string $connect gives the address curl
     *   connects to for an address that passed, or null for that address.
     *   The tests use it to reach a local server.
     */
    public function __construct(?string $caFile = null, ?\Closure $lookup = null, ?\Closure $connect = null)
    {
        $this->caFile = $caFile;
        $this->lookup = $lookup ?? \Closure::fromCallable([self::class, 'lookup']);
        $this->connect = $connect ?? static fn (string $address): string => $address;
    }

    public function start(string $url, array $headers, int $maxBytes, int $timeoutMs): HttpTransfer
    {
        $parts = AddressCheck::parse($url);
        if ($parts === null) {
            return new CurlTransfer($url, $headers, $maxBytes, 1, null, null, self::REFUSED_ADDRESS);
        }
        if (strtolower((string) $parts['scheme']) !== 'https') {
            // curl refuses any scheme but HTTPS before it connects.
            return new CurlTransfer($url, $headers, $maxBytes, $timeoutMs, $this->caFile);
        }
        $host = trim((string) $parts['host'], '[]');
        $port = (int) ($parts['port'] ?? 443);
        $name = strtolower(rtrim($host, '.'));
        if ($name === 'localhost' || str_ends_with($name, '.localhost')) {
            return new CurlTransfer($url, $headers, $maxBytes, 1, null, null, self::REFUSED_ADDRESS);
        }
        $started = hrtime(true);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ?
            [$host] : ($this->lookup)($host);
        // The lookup counts against the fetch's time limit, so curl gets
        // only the time left.
        $timeoutMs -= intdiv(hrtime(true) - $started, 1000000);
        if ($timeoutMs <= 0) {
            return new CurlTransfer($url, $headers, $maxBytes, 1, null, null, self::LOOKUP_TOO_LONG);
        }
        if ($addresses === []) {
            return new CurlTransfer($url, $headers, $maxBytes, 1, null, null, self::NO_ADDRESS);
        }
        $checked = array_values(array_filter($addresses, [AddressCheck::class, 'isGloballyReachable']));
        if ($checked === []) {
            return new CurlTransfer($url, $headers, $maxBytes, 1, null, null, self::REFUSED_ADDRESS);
        }

        return new CheckedAddressTransfer(
            $checked,
            fn (string $address, int $timeLeftMs): CurlTransfer => new CurlTransfer(
                $url, $headers, $maxBytes, $timeLeftMs, $this->caFile, ($this->connect)($address) . '|' . $port
            ),
            $timeoutMs
        );
    }

    /**
     * The IPv4 and IPv6 addresses of a host name, IPv4 first, each looked
     * up once. A name that does not resolve gives none.
     *
     * @return array<string>
     */
    private static function lookup(string $host): array
    {
        $addresses = [];
        set_error_handler(static fn (): bool => true);
        try {
            $ipv4 = gethostbynamel($host);
            if (is_array($ipv4)) {
                $addresses = $ipv4;
            }
            $records = dns_get_record($host, DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ipv6'])) {
                        $addresses[] = (string) $record['ipv6'];
                    }
                }
            }
        } finally {
            restore_error_handler();
        }

        return $addresses;
    }
}
