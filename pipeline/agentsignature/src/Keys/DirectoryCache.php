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

namespace fiftyone\pipeline\agentsignature\Keys;

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Parsing\SignatureAgentEntry;
use Psr\SimpleCache\CacheInterface;

/**
 * The key directories the element has fetched, a least recently used
 * cache keyed on the key address and the member type. A request waits for
 * a fetch only for the wait budget, and a fetch it leaves is carried on by
 * the next request that looks the address up. The cache lives as long as
 * the element, so it is shared by the requests of one PHP process that
 * use the same element. Where the application supplies a PSR-16 cache, a
 * directory is also kept there, as plain values, once a signature has
 * verified with it, so an element built for a later request finds it. A
 * failure, or a directory no signature has verified with, is not kept
 * there.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class DirectoryCache
{
    private DirectoryFetcher $fetcher;
    private HttpClient $client;
    private int $size;
    private float $lifetime;
    private float $negativeLifetime;
    private int $waitBudgetMs;
    private int $fetchTimeoutMs;
    private int $maxResponseBytes;
    private string $userAgent;
    private int $fetchCount = 0;
    /** Whether the last lookup wanted a fetch that the limit on unfinished fetches did not start. */
    private bool $refused = false;
    private ?CacheInterface $shared;

    /** @var array<string, DirectorySlot> Least recently used first */
    private array $slots = [];

    /** @var array<int, PendingFetch> The fetches started and not yet finished */
    private array $unfinished = [];

    public function __construct(
        DirectoryFetcher $fetcher,
        HttpClient $client,
        int $size,
        int $lifetimeMs,
        int $negativeLifetimeMs,
        int $waitBudgetMs,
        int $fetchTimeoutMs,
        int $maxResponseBytes,
        string $userAgent,
        ?CacheInterface $shared = null
    ) {
        $this->fetcher = $fetcher;
        $this->client = $client;
        $this->size = max(1, $size);
        $this->lifetime = $lifetimeMs / 1000;
        $this->negativeLifetime = $negativeLifetimeMs / 1000;
        $this->waitBudgetMs = $waitBudgetMs;
        $this->fetchTimeoutMs = $fetchTimeoutMs;
        $this->maxResponseBytes = $maxResponseBytes;
        $this->userAgent = $userAgent;
        $this->shared = $shared;
    }

    /**
     * How many fetches the cache has started.
     */
    public function fetchCount(): int
    {
        return $this->fetchCount;
    }

    /**
     * How many fetches are held unfinished.
     */
    public function unfinishedCount(): int
    {
        $this->dropExpired();

        return count($this->unfinished);
    }

    /**
     * The directory for an agent, or null where its fetch had not finished
     * when the wait budget ran out. Where $waitEnd is given, the wait ends
     * then, at that hrtime in nanoseconds.
     */
    public function lookup(SignatureAgentEntry $agent, ?int $waitEnd = null): ?DirectoryEntry
    {
        if ($agent->inlineDirectory !== null) {
            return $this->fetcher->readInline($agent->value, $agent->inlineDirectory);
        }
        $this->dropExpired();
        $this->refused = false;

        return $this->slot((string) $agent->keyUrl, $agent->type)->resolve($waitEnd);
    }

    /**
     * Whether the last lookup gave no directory because the limit on
     * unfinished fetches did not let its fetch start.
     */
    public function lastLookupRefused(): bool
    {
        return $this->refused;
    }

    /**
     * Keeps a directory in the shared cache, once a signature has verified
     * with it, where the application supplied one. Each directory is
     * written once for each time it is fetched.
     */
    public function confirm(SignatureAgentEntry $agent, DirectoryEntry $entry): void
    {
        if ($this->shared === null || !$entry->success || $agent->inlineDirectory !== null) {
            return;
        }
        $key = DirectoryFetcher::documentKey($agent->type, (string) $agent->keyUrl);
        $slot = $this->slots[$key] ?? null;
        if ($slot === null || $slot->sharedFetchedAt === $entry->fetchedAt) {
            return;
        }
        $slot->sharedFetchedAt = $entry->fetchedAt;
        $this->save($key, $entry);
    }

    /**
     * Starts a fetch made of the generator given, with the cache's client
     * and limits.
     *
     * @param bool $limitEach whether each request of the fetch has the fetch
     *   timeout to itself, counted only while that request is waited on
     */
    public function start(\Generator $fetch, callable $onFailure, bool $limitEach = false): PendingFetch
    {
        return new PendingFetch(
            $fetch,
            $this->client,
            $this->userAgent,
            $this->maxResponseBytes,
            $this->fetchTimeoutMs,
            $onFailure,
            $limitEach,
            $limitEach && $this->waitBudgetMs === 0
        );
    }

    public function waitBudgetMs(): int
    {
        return $this->waitBudgetMs;
    }

    private function slot(string $url, string $type): DirectorySlot
    {
        $key = DirectoryFetcher::documentKey($type, $url);
        if (isset($this->slots[$key])) {
            $slot = $this->slots[$key];
            unset($this->slots[$key]);
            $this->slots[$key] = $slot;

            return $slot;
        }
        $slot = new DirectorySlot(
            function () use ($url, $type): ?PendingFetch {
                if (count($this->unfinished) >= Constants::MAX_UNFINISHED_FETCHES) {
                    $this->refused = true;

                    return null;
                }
                ++$this->fetchCount;
                $started = $this->fetcher->texts()->request();
                $logged = $this->fetcher->texts()->text($url);
                $fetch = $this->start(
                    $this->fetcher->fetch($url, $type, $logged),
                    // A card's keys have an address and type of their own.
                    fn (string $reason, ?FetchRequest $request, bool $tried, bool $thrown) => $this->fetcher->failed(
                        $request->url ?? $url,
                        $request->type ?? $type,
                        $thrown ? $this->fetcher->answered($reason, $started, DirectoryFetcher::FAILED) : $reason,
                        $tried,
                        $request->logged ?? $logged
                    )
                );
                if (!$fetch->isFinished()) {
                    $this->unfinished[spl_object_id($fetch)] = $fetch;
                }

                return $fetch;
            },
            $this->lifetime,
            $this->negativeLifetime,
            $this->waitBudgetMs,
            $this->shared === null ? null : fn (): ?DirectoryEntry => $this->load($key)
        );
        $this->slots[$key] = $slot;
        while (count($this->slots) > $this->size) {
            unset($this->slots[array_key_first($this->slots)]);
        }

        return $slot;
    }

    /**
     * Forgets the fetches that have finished, and drops the connection of
     * each that has passed its time limit, which a later lookup of its
     * address starts again.
     */
    public function dropExpired(): void
    {
        foreach ($this->unfinished as $id => $fetch) {
            if ($fetch->isFinished()) {
                unset($this->unfinished[$id]);
            } elseif ($fetch->isExpired()) {
                $fetch->abandon();
                unset($this->unfinished[$id]);
            }
        }
    }

    /**
     * Ends every fetch that has not finished. The directories fetched are
     * kept, and a later lookup starts an ended fetch again.
     */
    public function close(): void
    {
        foreach ($this->unfinished as $fetch) {
            $fetch->abandon();
        }
        $this->unfinished = [];
    }

    /**
     * The key in the shared cache, made only of the characters every PSR-16
     * cache takes, and no longer than 64 of them.
     */
    private static function sharedKey(string $key): string
    {
        return 'agentsignature.' . substr(hash('sha256', $key), 0, 40);
    }

    /**
     * The entry the shared cache holds, or null. A cache that fails is
     * left out, as the element's own cache still answers.
     */
    private function load(string $key): ?DirectoryEntry
    {
        try {
            return DirectoryEntry::fromArray($this->shared->get(self::sharedKey($key)));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Keeps a directory in the shared cache for two lifetimes, as keys held
     * answer for one more lifetime while refreshes fail.
     */
    private function save(string $key, DirectoryEntry $entry): void
    {
        try {
            $this->shared->set(self::sharedKey($key), $entry->toArray(), max(1, (int) ceil(2 * $this->lifetime)));
        } catch (\Throwable $e) {
            return;
        }
    }
}
