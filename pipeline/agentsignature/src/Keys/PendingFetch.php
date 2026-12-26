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
 * ends is left as it is, so a later wait carries on with it.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class PendingFetch
{
    private \Generator $fetch;
    private HttpClient $client;
    private string $userAgent;
    private int $maxBytes;
    /** The time the fetch must end by, from hrtime in nanoseconds. */
    private int $deadline;
    private int $timeoutMs;
    private ?HttpTransfer $transfer = null;
    /** What a client that threw as it started a request is taken to have answered. */
    private ?HttpResponse $startFailure = null;
    private ?FetchRequest $request = null;
    /** Whether that request has been started a second time. */
    private bool $retried = false;

    /**
     * The time starting the fetch took before it was first waited on, in
     * nanoseconds, such as a name lookup, which the first wait counts
     * against its time.
     */
    private int $startedNs = 0;
    private bool $finished = false;
    /** @var mixed */
    private $result = null;
    /** @var callable(string, ?FetchRequest, bool): mixed gives the result of a fetch that failed */
    private $onFailure;

    /**
     * @param callable(string, ?FetchRequest, bool): mixed $onFailure gives
     *   the result of a fetch that threw or ran out of time, from the reason,
     *   the request it was on, or null where it had made none, and whether
     *   that request was tried
     */
    public function __construct(
        \Generator $fetch,
        HttpClient $client,
        string $userAgent,
        int $maxBytes,
        int $timeoutMs,
        callable $onFailure
    ) {
        $this->fetch = $fetch;
        $this->client = $client;
        $this->userAgent = $userAgent;
        $this->maxBytes = $maxBytes;
        $this->timeoutMs = $timeoutMs;
        $this->deadline = hrtime(true) + $timeoutMs * 1000000;
        $this->onFailure = $onFailure;
        $started = hrtime(true);
        $this->step(null);
        $this->startedNs = hrtime(true) - $started;
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * Whether the fetch is unfinished and past its time limit. PHP runs a
     * fetch only while it is waited on, so one left between requests can
     * pass its limit without being waited on at all, and is then started
     * again or resumed rather than counted as a failure.
     */
    public function isExpired(): bool
    {
        return !$this->finished && hrtime(true) >= $this->deadline;
    }

    /**
     * Drops the request in progress, closing its connection. The fetch
     * stays unfinished.
     */
    public function abandon(): void
    {
        $this->transfer = null;
        $this->startFailure = null;
    }

    /**
     * Gives an expired fetch its whole time limit again, from the request it
     * stopped on, which is started once more. Where that request has had its
     * second try, the fetch is told that it failed and goes on to the next,
     * so each call brings the fetch nearer its end.
     */
    public function resume(): void
    {
        $this->deadline = hrtime(true) + $this->timeoutMs * 1000000;
        // A client that threw has answered, so the next wait passes that on.
        if ($this->finished || $this->request === null || $this->startFailure !== null) {
            return;
        }
        $this->transfer = null;
        if ($this->retried) {
            $this->step(HttpResponse::failed($this->request->url, $this->tooLong()));

            return;
        }
        $this->retried = true;
        $this->startRequest($this->request, $this->timeoutMs);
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
     * @return bool whether it has finished
     */
    public function waitUntil(int $end): bool
    {
        $this->startedNs = 0;
        while (!$this->finished && $this->request !== null) {
            if ($this->startFailure !== null) {
                $this->step($this->startFailure);
                if (hrtime(true) >= $end) {
                    break;
                }

                continue;
            }
            if ($this->transfer === null) {
                break;
            }
            $now = hrtime(true);
            $left = intdiv(max(0, min($end, $this->deadline) - $now), 1000000);
            try {
                $response = $this->transfer->wait($left);
            } catch (\Throwable $e) {
                $response = HttpResponse::failed($this->request->url, $e->getMessage());
            }
            // The fetch has failed at its time limit, so what a client that
            // does not stop there gives back after it is not used.
            if (hrtime(true) >= $this->deadline) {
                $this->fail($this->tooLong());

                break;
            }
            if ($response === null) {
                if (hrtime(true) >= $end) {
                    break;
                }

                continue;
            }
            $this->transfer = null;
            $this->step($response);
        }

        return $this->finished;
    }

    /**
     * Sends the fetch a response, or starts it, and starts the next
     * request it asks for.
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
            $this->retried = false;
            $left = $this->deadline - hrtime(true);
            if ($left <= 0) {
                $this->fail($this->tooLong(), false);

                return;
            }
            $this->startRequest($request, max(1, intdiv($left, 1000000)));
        } catch (\Throwable $e) {
            $this->fail($e->getMessage());
        }
    }

    private function startRequest(FetchRequest $request, int $timeoutMs): void
    {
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
     */
    private function fail(string $reason, bool $tried = true): void
    {
        $this->finished = true;
        $this->transfer = null;
        $this->result = ($this->onFailure)($reason, $this->request, $tried);
    }
}
