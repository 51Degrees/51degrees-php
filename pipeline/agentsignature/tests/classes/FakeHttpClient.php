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

namespace fiftyone\pipeline\agentsignature\tests\classes;

use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\Http\HttpTransfer;

/**
 * An HttpClient that answers from responses set by address, and can hold
 * every request unanswered until it is released. Where ElapsedTime is
 * stopped, a request that takes time moves it on and doesn't sleep.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var array<string, HttpResponse> */
    private array $responses = [];

    /** @var array<string> The address of each request started */
    public array $started = [];

    /** How many requests are started and not yet closed */
    public int $open = 0;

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
     * How many waits a request for an address needs before it answers,
     * however short they are, as each moves a real request on by a step.
     *
     * @var array<string, int>
     */
    public array $needsWaitsOf = [];

    /**
     * How long a request for an address takes to answer once it has had the
     * waits it needs, in milliseconds, whether or not it is waited on.
     *
     * @var array<string, int>
     */
    public array $sendsForMsOf = [];

    /**
     * How long each wait on a request for an address blocks, in
     * milliseconds, as a client that pays no heed to the time it is given
     * does. It then gives the response.
     *
     * @var array<string, int>
     */
    public array $blocksMs = [];

    /**
     * The addresses whose server closes the connection after the first wait
     * on it, so the next wait gives a failure.
     *
     * @var array<string>
     */
    public array $closes = [];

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

    /** Where set, a request throws this as soon as it is waited on. */
    public ?\Throwable $throws = null;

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
        self::pause($this->startMs);
        $client = $this;

        return new class ($client, $url, $maxBytes) implements HttpTransfer {
            private FakeHttpClient $client;
            private string $url;
            private int $maxBytes;
            private int $waits = 0;
            private int $waited = 0;
            private ?int $sendsFrom = null;

            public function __construct(FakeHttpClient $client, string $url, int $maxBytes)
            {
                $this->client = $client;
                $this->url = $url;
                $this->maxBytes = $maxBytes;
                ++$client->open;
            }

            public function __destruct()
            {
                --$this->client->open;
            }

            public function wait(int $milliseconds): ?HttpResponse
            {
                ++$this->client->waits;
                if ($this->client->throws !== null) {
                    throw $this->client->throws;
                }
                if ($this->client->startFails !== null) {
                    return HttpResponse::failed($this->url, $this->client->startFails);
                }
                if (++$this->waits > 1 && in_array($this->url, $this->client->closes, true)) {
                    return HttpResponse::failed($this->url, 'the server closed the connection');
                }
                if ($this->waits < ($this->client->needsWaitsOf[$this->url] ?? 0)) {
                    return null;
                }
                $this->sendsFrom ??= ElapsedTime::hrtime(true);
                if (ElapsedTime::hrtime(true) - $this->sendsFrom < ($this->client->sendsForMsOf[$this->url] ?? 0) * 1000000) {
                    return null;
                }
                FakeHttpClient::pause($this->client->blocksMs[$this->url] ?? 0);
                $needs = $this->client->needsMsOf[$this->url] ?? $this->client->needsMs;
                if ($this->waited < $needs) {
                    $spend = min($milliseconds, $needs - $this->waited);
                    FakeHttpClient::pause($spend);
                    $this->waited += $spend;
                    if ($this->waited < $needs) {
                        return null;
                    }
                }
                if ($this->client->held || in_array($this->url, $this->client->heldUrls, true)) {
                    FakeHttpClient::pause(min($milliseconds, 1000));

                    return null;
                }

                return $this->client->answer($this->url, $this->maxBytes);
            }
        };
    }

    /**
     * Takes the time given, which moves ElapsedTime on where it is stopped.
     */
    public static function pause(int $milliseconds): void
    {
        if (ElapsedTime::isStopped()) {
            ElapsedTime::advanceMs($milliseconds);
        } elseif ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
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
