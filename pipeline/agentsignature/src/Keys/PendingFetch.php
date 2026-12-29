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

use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\Http\HttpTransfer;

/**
 * A fetch that has started, which runs while it is waited on. A fetch is
 * a generator that yields each FetchRequest it needs, is sent each
 * HttpResponse, and returns its result. A fetch not finished when a wait
 * ends is left as it is, so a later wait carries on with it. The time limit
 * is either on the whole fetch, from when it started, or on each request it
 * makes, where only the time that request is waited on counts. Where no wait
 * has any time, part of the time between two waits counts too, so a request
 * that gives no answer ends.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class PendingFetch
{
    /**
     * The most of the time limit that the time between two waits counts for,
     * where it counts at all, as one part in this many. A document that is
     * read one step at a time has at least this many waits for its steps.
     */
    public const PARTS = 20;

    private \Generator $fetch;
    private HttpClient $client;
    private string $userAgent;
    private int $maxBytes;
    /**
     * The time the fetch must end by, from hrtime in nanoseconds, or null
     * where each request has the time limit to itself.
     */
    private ?int $deadline;
    private int $timeoutMs;
    private ?HttpTransfer $transfer = null;
    /** What a client that threw as it started a request is taken to have answered. */
    private ?HttpResponse $startFailure = null;
    private ?FetchRequest $request = null;
    /** How long that request took to start and was waited on, in nanoseconds, each time it was started. */
    private int $usedNs = 0;
    private bool $countBetween;
    /** The time between waits that counts against that request, in nanoseconds. */
    private int $betweenNs = 0;
    /** When the last wait on that request ended, from hrtime in nanoseconds, or null where there was none. */
    private ?int $leftAt = null;

    /**
     * The time starting the fetch took before it was first waited on, in
     * nanoseconds, such as a name lookup, which the first wait counts
     * against its time.
     */
    private int $startedNs = 0;
    private bool $finished = false;
    /** @var mixed */
    private $result = null;
    /** @var callable(string, ?FetchRequest, bool, bool): mixed gives the result of a fetch that failed */
    private $onFailure;

    /**
     * @param callable(string, ?FetchRequest, bool, bool): mixed $onFailure gives
     *   the result of a fetch that threw or ran out of time, from the reason,
     *   the request it was on, or null where it had made none, whether
     *   that request was tried, and whether the reason is the message of
     *   what it threw
     * @param bool $limitEach whether each request has the time limit to
     *   itself, counted only while that request is waited on. A request that
     *   uses it all has failed, and the fetch goes on to the next.
     * @param bool $countBetween whether the time between two waits on a
     *   request counts too, up to one part in PARTS of the time limit each
     *   time, for a fetch whose waits have no time
     */
    public function __construct(
        \Generator $fetch,
        HttpClient $client,
        string $userAgent,
        int $maxBytes,
        int $timeoutMs,
        callable $onFailure,
        bool $limitEach = false,
        bool $countBetween = false
    ) {
        $this->fetch = $fetch;
        $this->client = $client;
        $this->userAgent = $userAgent;
        $this->maxBytes = $maxBytes;
        $this->timeoutMs = $timeoutMs;
        $this->deadline = $limitEach ? null : hrtime(true) + $timeoutMs * 1000000;
        $this->onFailure = $onFailure;
        $this->countBetween = $countBetween;
        $started = hrtime(true);
        $this->step(null);
        $this->startedNs = hrtime(true) - $started;
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * Whether the fetch is unfinished and past the limit on the whole of it.
     * PHP runs a fetch only while it is waited on, so one left between
     * requests can pass its limit without being waited on at all, and is then
     * started again rather than counted as a failure.
     */
    public function isExpired(): bool
    {
        return !$this->finished && $this->deadline !== null && hrtime(true) >= $this->deadline;
    }

    /**
     * Drops the request in progress, which closes its connection where the
     * element's own client made it. The fetch stays unfinished. One with a
     * limit on the whole of it is expired, so the next lookup of a directory
     * starts its fetch again, and any other starts the request again on the
     * next wait.
     */
    public function abandon(): void
    {
        if ($this->deadline !== null) {
            $this->deadline = min($this->deadline, hrtime(true));
        }
        $this->transfer = null;
        $this->startFailure = null;
    }

    /**
     * The result, once the fetch has finished.
     *
     * @return mixed
     */
    public function result()
    {
        return $this->result;
    }

    /**
     * Runs the fetch for at most the time given. The first wait counts the
     * time starting the fetch took, so a request waits no longer in all
     * than the time given, apart from a host name lookup that the client
     * runs on the request, which runs to its end once started.
     *
     * @return bool whether it has finished
     */
    public function wait(int $milliseconds): bool
    {
        return $this->waitUntil(hrtime(true) + max(0, $milliseconds) * 1000000 - $this->startedNs);
    }

    /**
     * Runs the fetch until the hrtime given, in nanoseconds, and no later.
     * A request that set that end before it started the fetch has already
     * counted the time the start took.
     *
     * @param null|callable(): bool $isEnough whether what the fetch has read
     *   so far is all this wait is for, asked after each response
     * @return bool whether it has finished
     */
    public function waitUntil(int $end, ?callable $isEnough = null): bool
    {
        $this->startedNs = 0;
        if ($this->countBetween && $this->leftAt !== null) {
            $this->betweenNs += min(hrtime(true) - $this->leftAt, intdiv($this->timeoutMs * 1000000, self::PARTS));
        }
        while (!$this->finished && $this->request !== null) {
            if ($this->startFailure !== null) {
                $this->step($this->startFailure);
                if (hrtime(true) >= $end) {
                    break;
                }

                continue;
            }
            if ($this->transfer === null) {
                if ($this->deadline !== null) {
                    break;
                }
                $this->startRequest($this->request, max(1, $this->timeoutMs));

                continue;
            }
            $now = hrtime(true);
            $left = intdiv(max(0, min($end - $now, $this->leftNs())), 1000000);
            try {
                $response = $this->transfer->wait($left);
            } catch (\Throwable $e) {
                $response = HttpResponse::failed($this->request->url, $e->getMessage());
            }
            $this->usedNs += hrtime(true) - $now;
            // The request has failed at its time limit, so what a client that
            // does not stop there gives back after it is not used.
            if ($this->leftNs() <= 0) {
                if ($this->deadline !== null) {
                    $this->fail($this->tooLong());

                    break;
                }
                $response = HttpResponse::failed($this->request->url, $this->tooLong());
            }
            // The time between waits is looked at only where the wait gave
            // nothing, so an answer that arrived in that time is used.
            if ($response === null && $this->countBetween && $this->leftNs() <= $this->betweenNs) {
                $response = HttpResponse::failed($this->request->url, $this->tooLong());
            }
            if ($response === null) {
                if (hrtime(true) >= $end) {
                    break;
                }

                continue;
            }
            $this->transfer = null;
            $this->step($response);
            // With a limit on each request there is none on the whole fetch,
            // so the next request is left for a wait that has time for it.
            if ($this->deadline === null && hrtime(true) >= $end) {
                break;
            }
            if ($isEnough !== null && $isEnough()) {
                break;
            }
        }
        $this->leftAt = $this->transfer === null ? null : hrtime(true);

        return $this->finished;
    }

    /**
     * Sends the fetch a response, or starts it, and starts the next
     * request it asks for where the time limit is on the whole fetch.
     */
    private function step(?HttpResponse $response): void
    {
        $this->startFailure = null;
        try {
            $request = $response === null ? $this->fetch->current() : $this->fetch->send($response);
            if (!$this->fetch->valid()) {
                $this->finished = true;
                $this->result = $this->fetch->getReturn();

                return;
            }
            if (!$request instanceof FetchRequest) {
                $this->fail('the fetch asked for something other than a request');

                return;
            }
            $this->request = $request;
            $this->usedNs = 0;
            $this->betweenNs = 0;
            if ($this->deadline === null) {
                // The next wait starts it.
                return;
            }
            $left = $this->leftNs();
            if ($left <= 0) {
                $this->fail($this->tooLong(), false);

                return;
            }
            $this->startRequest($request, max(1, intdiv($left, 1000000)));
        } catch (\Throwable $e) {
            $this->fail($e->getMessage(), true, true);
        }
    }

    /**
     * The time the fetch, or the request it is on, has left, in nanoseconds.
     */
    private function leftNs(): int
    {
        return $this->deadline === null
            ? $this->timeoutMs * 1000000 - $this->usedNs
            : $this->deadline - hrtime(true);
    }

    private function startRequest(FetchRequest $request, int $timeoutMs): void
    {
        $started = hrtime(true);
        try {
            $this->transfer = $this->client->start(
                $request->url,
                ['Accept' => $request->accept, 'User-Agent' => $this->userAgent],
                $this->maxBytes,
                $timeoutMs
            );
        } catch (\Throwable $e) {
            // Only this request failed, so the fetch is told and goes on.
            $this->startFailure = HttpResponse::failed($request->url, $e->getMessage());
        }
        $this->usedNs += hrtime(true) - $started;
    }

    private function tooLong(): string
    {
        return sprintf('the fetch took longer than %dms', $this->timeoutMs);
    }

    /**
     * Ends the fetch without a response. It is finished before the reason is
     * given on, so a logger that throws then leaves nothing unfinished.
     *
     * @param bool $tried whether the request the fetch was on was tried,
     *   which it is not where no time was left for it
     * @param bool $thrown whether the reason is the message of what it threw
     */
    private function fail(string $reason, bool $tried = true, bool $thrown = false): void
    {
        $this->finished = true;
        $this->transfer = null;
        $this->result = ($this->onFailure)($reason, $this->request, $tried, $thrown);
    }
}
