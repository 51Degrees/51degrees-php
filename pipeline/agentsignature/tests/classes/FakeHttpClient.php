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

namespace fiftyone\pipeline\agentsignature\tests\classes;

use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\Http\HttpTransfer;

/**
 * An HttpClient that answers from responses set by address, and can hold
 * every request unanswered until it is released.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var array<string, HttpResponse> */
    private array $responses = [];

    /** @var array<string> The address of each request started */
    public array $started = [];

    /** How many times a request has been waited on */
    public int $waits = 0;

    public bool $held = false;

    /** @var array<string> The addresses held as every address is where $held is set */
    public array $heldUrls = [];

    /**
     * How long a request takes, in milliseconds spent waiting on it. As
     * with curl, a request moves on only while it is waited on, so one
     * waited on for less time than this gives no response yet.
     */
    public int $needsMs = 0;

    /** @var array<string, int> The same for one address, in place of $needsMs */
    public array $needsMsOf = [];

    /**
     * How long each wait on a request for an address blocks, in
     * milliseconds, as a client that pays no heed to the time it is given
     * does. It then gives the response.
     *
     * @var array<string, int>
     */
    public array $blocksMs = [];

    /**
     * How long starting a request takes, in milliseconds, as a name lookup
     * does before curl starts.
     */
    public int $startMs = 0;

    /**
     * Where set, every request fails with this reason as soon as it is
     * waited on, as a request whose name lookup used the whole time limit
     * does.
     */
    public ?string $startFails = null;

    public function addDirectory(string $url, string $json, string $mediaType = 'application/http-message-signatures-directory+json', array $headers = []): self
    {
        return $this->add($url, new HttpResponse(200, array_merge(['content-type' => [$mediaType]], $headers), $json, $url));
    }

    public function addStatus(string $url, int $status): self
    {
        return $this->add($url, new HttpResponse($status, [], '', $url));
    }

    public function add(string $url, HttpResponse $response): self
    {
        $this->responses[$url] = $response;

        return $this;
    }

    public function start(string $url, array $headers, int $maxBytes, int $timeoutMs): HttpTransfer
    {
        $this->started[] = $url;
        if ($this->startMs > 0) {
            usleep($this->startMs * 1000);
        }
        $client = $this;

        return new class ($client, $url, $maxBytes, $timeoutMs) implements HttpTransfer {
            private FakeHttpClient $client;
            private string $url;
            private int $maxBytes;
            private int $deadline;
            private int $waited = 0;

            public function __construct(FakeHttpClient $client, string $url, int $maxBytes, int $timeoutMs)
            {
                $this->client = $client;
                $this->url = $url;
                $this->maxBytes = $maxBytes;
                $this->deadline = hrtime(true) + $timeoutMs * 1000000;
            }

            public function wait(int $milliseconds): ?HttpResponse
            {
                ++$this->client->waits;
                if ($this->client->startFails !== null) {
                    return HttpResponse::failed($this->url, $this->client->startFails);
                }
                // As curl does, a transfer waited on after its time limit
                // fails, however long it was left between waits.
                if (hrtime(true) >= $this->deadline) {
                    return HttpResponse::failed($this->url, 'the time limit passed');
                }
                usleep(($this->client->blocksMs[$this->url] ?? 0) * 1000);
                $needs = $this->client->needsMsOf[$this->url] ?? $this->client->needsMs;
                if ($this->waited < $needs) {
                    $spend = min($milliseconds, $needs - $this->waited);
                    usleep($spend * 1000);
                    $this->waited += $spend;
                    if ($this->waited < $needs) {
                        return null;
                    }
                }
                if ($this->client->held || in_array($this->url, $this->client->heldUrls, true)) {
                    usleep(min($milliseconds, 1000) * 1000);

                    return null;
                }

                return $this->client->answer($this->url, $this->maxBytes);
            }
        };
    }

    public function answer(string $url, int $maxBytes): HttpResponse
    {
        $response = $this->responses[$url] ?? new HttpResponse(404, [], '', $url);
        if ($response->body !== null && strlen($response->body) > $maxBytes) {
            return new HttpResponse($response->status, $response->headers, null, $response->url);
        }

        return $response;
    }
}
