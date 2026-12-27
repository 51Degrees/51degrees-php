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
 * A request to a host name whose addresses have been checked, which tries
 * each of them in turn within the fetch's time limit. Each address has an
 * equal share of the time left among the addresses still to try, and the
 * last has all that is left. An address that takes no connection in its
 * share is given up like one that refuses it. The share is for the
 * connection alone, so once an address has answered, TLS and the response
 * have the time left.
 *
 * A quarter of the way into a share, or when the request stops waiting if
 * that is sooner, a ConnectionCheck asks whether the address answers. No
 * check is made where the request has ended by then, or for the last address.
 */
final class CheckedAddressTransfer implements HttpTransfer
{
    /** @var array<string> the addresses still to try after this one */
    private array $addresses;

    /** @var \Closure(string, int): CurlTransfer */
    private \Closure $start;

    /** The time the fetch must end by, from hrtime in nanoseconds. */
    private int $deadline;

    private CurlTransfer $transfer;

    /** The time the address is asked whether it answers, from hrtime in nanoseconds. */
    private int $checkAt = 0;

    /**
     * The time the share ends, from hrtime in nanoseconds, or null where the
     * address has the time left, being the last or having answered.
     */
    private ?int $shareEnd = null;

    private ?ConnectionCheck $check = null;

    /**
     * @param array<string> $addresses the checked addresses, at least one,
     *   in the order to try them
     * @param \Closure(string, int): CurlTransfer $start starts a request
     *   to an address, with the time limit in milliseconds
     */
    public function __construct(array $addresses, \Closure $start, int $timeoutMs)
    {
        $this->deadline = hrtime(true) + $timeoutMs * 1000000;
        $this->start = $start;
        $this->addresses = $addresses;
        $this->transfer = $this->startNext($timeoutMs);
    }

    public function wait(int $milliseconds): ?HttpResponse
    {
        $end = hrtime(true) + max(0, $milliseconds) * 1000000;
        while (true) {
            $next = $this->shareEnd === null || $this->check !== null ? $this->shareEnd : $this->checkAt;
            $endsFirst = $next === null || $end <= $next;
            // Rounded up where the share ends first, so the wait never ends
            // just short of it.
            $left = max(0, ($endsFirst ? $end : $next) - hrtime(true)) + ($endsFirst ? 0 : 999999);
            $response = $this->transfer->wait(intdiv($left, 1000000));
            if ($response === null && !$this->isShareUsed()) {
                if ($endsFirst) {
                    return null;
                }
                continue;
            }
            if ($response !== null && (!$this->transfer->couldNotConnect() || $this->addresses === [])) {
                return $response;
            }
            $remaining = intdiv($this->deadline - hrtime(true), 1000000);
            if ($remaining <= 0) {
                if ($response !== null) {
                    return $response;
                }
                // curl ends the request at the same time limit.
                $this->shareEnd = null;
                continue;
            }
            $this->transfer = $this->startNext($remaining);
        }
    }

    /**
     * Starts the request to the next address, and its share of the time.
     */
    private function startNext(int $timeoutMs): CurlTransfer
    {
        $share = intdiv($timeoutMs * 1000000, count($this->addresses));
        $address = (string) array_shift($this->addresses);
        $now = hrtime(true);
        $this->check = null;
        $this->checkAt = $now + intdiv($share, 4);
        $this->shareEnd = $this->addresses === [] ? null : $now + $share;

        return ($this->start)($address, $timeoutMs);
    }

    /**
     * Whether the address has used its share and not answered. It starts the
     * check where there is none, and ends the share where the address has
     * answered.
     */
    private function isShareUsed(): bool
    {
        if ($this->shareEnd === null) {
            return false;
        }
        $now = hrtime(true);
        if ($this->check === null) {
            $this->check = new ConnectionCheck((string) $this->transfer->connectTo());
            // A request that comes back late still gives the check its time.
            $this->shareEnd = max($this->shareEnd, $now + $this->shareEnd - $this->checkAt);

            return false;
        }
        if (!$this->check->isSilent()) {
            $this->check = null;
            $this->shareEnd = null;

            return false;
        }

        return $now >= $this->shareEnd;
    }
}
