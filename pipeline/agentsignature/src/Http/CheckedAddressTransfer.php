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

namespace fiftyone\pipeline\agentsignature\Http;

/**
 * A request to a host name whose addresses have been checked, which tries
 * each of them in turn within the fetch's time limit. Each address has an
 * equal share of the time left among the addresses still to try, and the
 * last has all that is left. An address that takes no connection in its
 * share is given up like one that refuses it, and its request is closed
 * before the next one starts. The share is for the connection alone, so once
 * an address has answered, TLS and the response have the time left.
 */
final class CheckedAddressTransfer implements HttpTransfer
{
    /** @var array<string> the addresses still to try after this one */
    private array $addresses;

    /** @var \Closure(string, int): CurlTransfer */
    private \Closure $start;

    private WaitLimit $limit;

    private CurlTransfer $transfer;

    /**
     * The time the share ends, from hrtime in nanoseconds, or null where the
     * address has the time left, being the last or having answered. It ends
     * by the clock, as an address takes a connection between two waits too.
     */
    private ?int $shareEnd = null;

    /**
     * @param array<string> $addresses the checked addresses, at least one,
     *   in the order to try them
     * @param \Closure(string, int): CurlTransfer $start starts a request
     *   to an address, with the time limit in milliseconds
     */
    public function __construct(array $addresses, \Closure $start, int $timeoutMs)
    {
        $this->limit = new WaitLimit($timeoutMs);
        $this->start = $start;
        $this->addresses = $addresses;
        $this->transfer = $this->startNext($timeoutMs);
    }

    /**
     * Closes the connection of a request dropped before it finished.
     */
    public function __destruct()
    {
        $this->transfer->close();
    }

    public function wait(int $milliseconds): ?HttpResponse
    {
        $end = hrtime(true) + max(0, $milliseconds) * 1000000;
        $this->limit->begin();
        try {
            while (true) {
                $shareFirst = $this->shareEnd !== null && $this->shareEnd < $end;
                // Rounded up where the share ends first, so the wait never
                // ends just short of it.
                $left = max(0, ($shareFirst ? $this->shareEnd : $end) - hrtime(true)) + ($shareFirst ? 999999 : 0);
                $response = $this->transfer->wait(intdiv($left, 1000000));
                if ($response === null) {
                    if ($this->transfer->hasAnswered()) {
                        $this->shareEnd = null;
                    }
                    if ($this->shareEnd === null || hrtime(true) < $this->shareEnd) {
                        if (!$shareFirst) {
                            return null;
                        }
                        continue;
                    }
                } elseif (!$this->transfer->couldNotConnect() || $this->addresses === []) {
                    return $response;
                }
                $remaining = intdiv($this->limit->leftNs(), 1000000);
                if ($remaining <= 0) {
                    if ($response !== null) {
                        return $response;
                    }
                    // The request ends at the same time limit.
                    $this->shareEnd = null;
                    continue;
                }
                $this->transfer->close();
                $this->transfer = $this->startNext($remaining);
            }
        } finally {
            $this->limit->end();
        }
    }

    /**
     * Starts the request to the next address, and its share of the time.
     */
    private function startNext(int $timeoutMs): CurlTransfer
    {
        $share = intdiv($timeoutMs * 1000000, count($this->addresses));
        $address = (string) array_shift($this->addresses);
        $this->shareEnd = $this->addresses === [] ? null : hrtime(true) + $share;

        return ($this->start)($address, $timeoutMs);
    }
}
