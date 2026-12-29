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

/**
 * A request to a host name whose addresses have been checked, which
 * connects to the first of them and, where the connection is refused,
 * moves on to the next, within the fetch's time limit. An address that
 * gives no answer is waited on until the time limit is used.
 */
final class CheckedAddressTransfer implements HttpTransfer
{
    /** @var array<string> */
    private array $addresses;

    /** @var \Closure(string, int): CurlTransfer */
    private \Closure $start;

    private WaitLimit $limit;

    private CurlTransfer $transfer;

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
        $this->transfer = ($start)((string) array_shift($this->addresses), $timeoutMs);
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
                $left = intdiv(max(0, $end - hrtime(true)), 1000000);
                $response = $this->transfer->wait($left);
                if ($response === null || !$this->transfer->couldNotConnect() || $this->addresses === []) {
                    return $response;
                }
                $remaining = intdiv($this->limit->leftNs(), 1000000);
                if ($remaining <= 0) {
                    return $response;
                }
                $this->transfer = ($this->start)((string) array_shift($this->addresses), $remaining);
            }
        } finally {
            $this->limit->end();
        }
    }
}
