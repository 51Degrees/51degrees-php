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
 * A request whose host name is being looked up in a process of its own.
 * Each wait reads the lookup for no longer than the time given, so a slow
 * lookup holds no request past it. Once the addresses arrive, the request
 * goes on as the client starts it, and where the fetch's time limit ends
 * first, the lookup is stopped and the fetch fails.
 */
final class LookupTransfer implements HttpTransfer
{
    private ?ChildLookup $lookup;

    /** @var \Closure(null|array<string>, int): HttpTransfer */
    private \Closure $next;

    private ?HttpTransfer $transfer = null;

    /** The time the fetch must end by, from hrtime in nanoseconds. */
    private int $deadline;

    /**
     * @param \Closure(null|array<string>, int): HttpTransfer $next starts
     *   the request from the addresses and the time left, or gives the
     *   failure where the addresses are null because the time ran out
     */
    public function __construct(ChildLookup $lookup, \Closure $next, int $timeoutMs)
    {
        $this->deadline = hrtime(true) + $timeoutMs * 1000000;
        $this->lookup = $lookup;
        $this->next = $next;
    }

    public function wait(int $milliseconds): ?HttpResponse
    {
        $end = hrtime(true) + max(0, $milliseconds) * 1000000;
        if ($this->transfer === null && $this->lookup !== null) {
            // Rounded up to the next whole millisecond, so the lookup is read
            // until the time limit has passed and never ends just short of it.
            $left = intdiv(max(0, min($end, $this->deadline) - hrtime(true)) + 999999, 1000000);
            $addresses = $this->lookup->poll($left);
            if ($addresses === null) {
                if (hrtime(true) < $this->deadline) {
                    return null;
                }
                $this->lookup->stop();
                $this->lookup = null;
                $this->transfer = ($this->next)(null, 0);
            } else {
                $this->lookup = null;
                $remaining = intdiv($this->deadline - hrtime(true), 1000000);
                $this->transfer = ($this->next)($remaining > 0 ? $addresses : null, max(0, $remaining));
            }
        }
        if ($this->transfer === null) {
            return null;
        }

        return $this->transfer->wait(intdiv(max(0, $end - hrtime(true)), 1000000));
    }
}
