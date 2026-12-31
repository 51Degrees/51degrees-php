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

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Messages;

/**
 * One registry of agent cards, and the cards it gave. It is kept for an hour
 * from the end of its fetch, and then the next signature that a card could
 * match starts another read. PHP runs a fetch only while it is waited on, so
 * a read goes on while requests wait for a card of it, across as many of
 * them as it takes, and nothing is fetched where none waits.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-card-registries.md
 */
final class CardRegistry
{
    private const LIFETIME_NS = Constants::REGISTRY_LIFETIME_MINUTES * 60 * 1000000000;

    private string $url;
    private DirectoryFetcher $fetcher;
    private DirectoryCache $cache;
    /** @var callable(string, string): void */
    private $log;
    private ?PendingFetch $read = null;

    /**
     * When the last fetch of the registry ended, or when its read started
     * where that has not ended, from hrtime in nanoseconds. Null before the
     * first read.
     */
    private ?int $fetchedAt = null;

    /** @var array<string, array{AgentCard, int}> The cards of the newest read, each with when its fetch ended, by the address of their keys */
    private array $cards = [];

    /** @var array<string, array{AgentCard, int}> The cards of the read before, while the newest one goes on */
    private array $before = [];

    /** How many cards the registry lists, or null where it has not been read */
    private ?int $listed = null;

    private int $notRead = 0;

    /**
     * @param callable(string, string): void $log writes a message at a level
     */
    public function __construct(string $url, DirectoryFetcher $fetcher, DirectoryCache $cache, callable $log)
    {
        $this->url = $url;
        $this->fetcher = $fetcher;
        $this->cache = $cache;
        $this->log = $log;
    }

    /**
     * Starts a read where there was none, or where the last fetch ended an
     * hour ago, unless one goes on already. The next wait makes its first
     * request.
     */
    public function startIfDue(): void
    {
        $now = hrtime(true);
        if ($this->isReading() || ($this->fetchedAt !== null && self::isInItsHour($this->fetchedAt, $now))) {
            return;
        }
        $this->fetchedAt = $now;
        $this->before = $this->cards;
        $this->cards = [];
        $this->listed = null;
        $this->notRead = 0;
        $this->read = $this->cache->start($this->fetch(), function (string $reason, ?FetchRequest $request, bool $tried, bool $thrown): void {
            // A fetch that fails doesn't end the read, and nor does a card
            // that can't be read, so this is about the registry's response.
            $this->registryFailed($thrown ? DirectoryFetcher::FAILED : Messages::loggable($reason));
            $this->end();
        }, true);
    }

    /**
     * The card to use now for the keys at an address. Where the newest read
     * goes on and has none in its hour, a request that can wait moves it on
     * until it has, and otherwise the card of the read before is used.
     *
     * @param int|null $end when the request's wait ends, from hrtime in
     *   nanoseconds, or null where it can't wait
     */
    public function find(string $keyUrl, ?int $end): ?AgentCard
    {
        $card = self::inItsHour($this->cards, $keyUrl);
        if ($card === null && $end !== null && $this->isReading()) {
            $this->read->waitUntil($end, fn (): bool => self::inItsHour($this->cards, $keyUrl) !== null);
            $card = self::inItsHour($this->cards, $keyUrl);
        }

        return $card ?? self::inItsHour($this->before, $keyUrl);
    }

    /**
     * Drops the request that a read is on. The read carries on with that
     * request where the element is used again.
     */
    public function close(): void
    {
        if ($this->isReading()) {
            $this->read->abandon();
        }
    }

    public function isReading(): bool
    {
        return $this->read !== null && !$this->read->isFinished();
    }

    /**
     * Fetches the registry and then every card it lists, one after another.
     * Of cards that name the same keys the first one listed stays, so every
     * request is given the same card. One that is listed again is fetched
     * once and counts once.
     *
     * @return \Generator<int, FetchRequest, \fiftyone\pipeline\agentsignature\Http\HttpResponse, null>
     */
    private function fetch(): \Generator
    {
        $response = yield new FetchRequest($this->url, 'text/plain');
        $this->fetchedAt = hrtime(true);
        $failure = $this->fetcher->responseFailure($response, $this->url, 'the registry', DirectoryFetcher::CONFIGURED, false);
        $cardUrls = $failure === null ? array_unique(DirectoryFetcher::parseRegistry((string) $response->body)) : [];
        $this->listed = $this->notRead = count($cardUrls);
        if ($failure !== null) {
            $this->registryFailed($failure);
        }
        foreach ($cardUrls as $cardUrl) {
            $card = yield from $this->fetcher->fetchCard($cardUrl);
            if ($card === null) {
                continue;
            }
            --$this->notRead;
            if ($card->jwksUri === null || $card->jwksUri === '') {
                continue;
            }
            $this->cards[$card->jwksUri] ??= [$card, hrtime(true)];
            $first = $this->cards[$card->jwksUri][0];
            if ($first !== $card) {
                ($this->log)('debug', sprintf(Messages::LOG_CARD_IGNORED, self::shown($card->clientId), self::shown($first->clientId)));
            }
        }
        $this->end();

        return null;
    }

    /**
     * Ends the read. Only the cards it gave are used from here on, and one
     * warning gives how many of the cards could not be read, if any.
     */
    private function end(): void
    {
        $this->before = [];
        if ($this->notRead > 0) {
            ($this->log)('warning', sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, $this->notRead, $this->listed, self::shown($this->url)));
        }
    }

    /**
     * The operator gave this address, so it always has a warning.
     */
    private function registryFailed(string $reason): void
    {
        ($this->log)('warning', sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, self::shown($this->url), $reason));
    }

    /**
     * An address as a log entry holds it.
     */
    private static function shown(string $url): string
    {
        return Messages::loggable(AddressCheck::shown($url));
    }

    /**
     * @param array<string, array{AgentCard, int}> $cards
     */
    private static function inItsHour(array $cards, string $keyUrl): ?AgentCard
    {
        [$card, $fetchedAt] = $cards[$keyUrl] ?? [null, 0];

        return $card !== null && self::isInItsHour($fetchedAt, hrtime(true)) ? $card : null;
    }

    private static function isInItsHour(int $fetchedAt, int $now): bool
    {
        return $now - $fetchedAt < self::LIFETIME_NS;
    }
}
