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

/**
 * The fetches of one key address. The last successful result answers
 * while a refresh runs, and for at most one further lifetime while
 * refreshes keep failing.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class DirectorySlot
{
    /** @var callable(): ?PendingFetch gives null where no more fetches may start */
    private $loader;
    private float $lifetime;
    private float $negativeLifetime;
    private int $waitBudgetMs;
    private ?PendingFetch $current = null;
    private ?DirectoryEntry $lastSuccess = null;
    /** @var null|callable(): ?DirectoryEntry reads the shared cache */
    private $load;
    /** The entry last read from the shared cache, used while it is fresh. */
    private ?DirectoryEntry $held = null;
    /** When the entry the shared cache holds for this address was fetched. */
    public ?float $sharedFetchedAt = null;

    /**
     * @param callable(): ?PendingFetch $loader starts a fetch, or gives null
     *   where no more fetches may start
     * @param null|callable(): ?DirectoryEntry $load reads the shared cache
     */
    public function __construct(
        callable $loader,
        float $lifetime,
        float $negativeLifetime,
        int $waitBudgetMs,
        ?callable $load = null
    ) {
        $this->loader = $loader;
        $this->lifetime = $lifetime;
        $this->negativeLifetime = $negativeLifetime;
        $this->waitBudgetMs = $waitBudgetMs;
        $this->load = $load;
    }

    /**
     * The directory, or null where no fetch had finished in the wait budget
     * and no directory fetched earlier may answer. A request that gives
     * $waitEnd, the hrtime in nanoseconds its wait budget ends, waits until
     * then, so every wait it makes shares the one budget.
     */
    public function resolve(?int $waitEnd = null): ?DirectoryEntry
    {
        $startedHere = false;
        if ($this->current === null) {
            // Where this element has fetched nothing yet, a directory kept
            // in the shared cache answers while it is fresh.
            if ($this->held !== null && $this->isFresh($this->held)) {
                return $this->held;
            }
            $stored = $this->load === null ? null : ($this->load)();
            if ($stored !== null) {
                $this->sharedFetchedAt = $stored->fetchedAt;
                $this->remember($stored);
                $this->held = $stored;
                if ($this->isFresh($stored)) {
                    return $stored;
                }
            }
            $this->current = ($this->loader)();
            $startedHere = true;
        }
        // A fetch left by an earlier request that has passed its time limit
        // was not waited on for most of it, so it starts again. One this
        // request has just started is waited on instead, so that its start,
        // such as a name lookup, isn't made twice.
        if (!$startedHere && $this->current !== null && $this->current->isExpired()) {
            $this->current = ($this->loader)();
            $startedHere = true;
        }
        $current = $this->current;
        if ($current === null) {
            return $this->fallBack();
        }
        if (!$current->isFinished()) {
            return $this->wait($current, $waitEnd);
        }
        $entry = self::resultOf($current);
        $this->remember($entry);
        // A fetch this request started can finish at once, as where its
        // address is refused. It answers the request that started it, even
        // where nothing is remembered.
        if ($startedHere || $this->isFresh($entry)) {
            return $this->answer($entry);
        }

        // Older than its lifetime, so a fresh fetch starts. A fetch runs
        // only while it is waited on, so it is waited on for the wait
        // budget. Where it has not finished or has failed, the last
        // directory fetched answers while it may.
        $fresh = ($this->loader)();
        if ($fresh === null) {
            // No fetch could start, so the last directory fetched answers
            // while it may, for twice the lifetime, whether this entry is
            // that directory or a failed refresh of it. With none that may
            // answer, the request gives no answer, as for any request that
            // would start one more fetch.
            return $this->fallBack();
        }
        $this->current = $fresh;

        return $this->wait($fresh, $waitEnd);
    }

    /**
     * Waits on a fetch for the wait budget, and gives its result, or where
     * it has not finished, the directory fetched earlier while it may still
     * answer.
     */
    private function wait(PendingFetch $fetch, ?int $waitEnd): ?DirectoryEntry
    {
        $finished = $waitEnd === null ? $fetch->wait($this->waitBudgetMs) : $fetch->waitUntil($waitEnd);
        if (!$finished) {
            return $this->fallBack();
        }
        $entry = self::resultOf($fetch);
        $this->remember($entry);

        return $this->answer($entry);
    }

    private function fallBack(): ?DirectoryEntry
    {
        return $this->stillUsable($this->lastSuccess) ? $this->lastSuccess : null;
    }

    /**
     * Whether an entry is younger than its lifetime, being the shorter of
     * the configured lifetime and the response's max-age for a success, and
     * the negative lifetime for a failure.
     */
    private function isFresh(DirectoryEntry $entry): bool
    {
        $limit = $entry->success
            ? ($entry->maxAge !== null && $entry->maxAge < $this->lifetime ? (float) $entry->maxAge : $this->lifetime)
            : $this->negativeLifetime;

        return $entry->age() < $limit;
    }

    private static function resultOf(PendingFetch $fetch): DirectoryEntry
    {
        $result = $fetch->result();

        return $result instanceof DirectoryEntry
            ? $result
            : DirectoryEntry::failed(PHP_INT_MIN, 'the fetch did not complete');
    }

    private function remember(DirectoryEntry $entry): void
    {
        if ($entry->success) {
            $this->lastSuccess = $entry;
        }
    }

    private function answer(DirectoryEntry $entry): DirectoryEntry
    {
        if ($entry->success) {
            return $entry;
        }

        return $this->stillUsable($this->lastSuccess) ? $this->lastSuccess : $entry;
    }

    /**
     * Whether a directory fetched earlier may still answer, which it may
     * for twice the lifetime, so a withdrawn key stops answering.
     */
    private function stillUsable(?DirectoryEntry $known): bool
    {
        return $known !== null &&
            $known->age() < $this->lifetime + $this->lifetime;
    }
}
