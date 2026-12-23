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
    /** @var callable(): float */
    private $clock;
    private float $lifetime;
    private float $negativeLifetime;
    private int $waitBudgetMs;
    private ?PendingFetch $current = null;
    private ?DirectoryEntry $lastSuccess = null;
    /** @var null|callable(): ?DirectoryEntry reads the shared cache */
    private $load;
    /** @var null|callable(DirectoryEntry): void writes the shared cache */
    private $save;
    /** The fetch whose result was last written to the shared cache. */
    private ?PendingFetch $saved = null;

    /**
     * @param callable(): ?PendingFetch $loader starts a fetch, or gives null
     *   where no more fetches may start
     * @param callable(): float $clock
     * @param null|callable(): ?DirectoryEntry $load reads the shared cache
     * @param null|callable(DirectoryEntry): void $save writes it
     */
    public function __construct(
        callable $loader,
        callable $clock,
        float $lifetime,
        float $negativeLifetime,
        int $waitBudgetMs,
        ?callable $load = null,
        ?callable $save = null
    ) {
        $this->loader = $loader;
        $this->clock = $clock;
        $this->lifetime = $lifetime;
        $this->negativeLifetime = $negativeLifetime;
        $this->waitBudgetMs = $waitBudgetMs;
        $this->load = $load;
        $this->save = $save;
    }

    /**
     * The directory, or null where the fetch had not finished in the wait
     * budget.
     */
    public function resolve(): ?DirectoryEntry
    {
        if ($this->current === null) {
            // Where this element has fetched nothing yet, a result another
            // element kept in the shared cache answers while it is fresh.
            $stored = $this->load === null ? null : ($this->load)();
            if ($stored !== null) {
                $this->remember($stored);
                if ($this->isFresh($stored)) {
                    return $this->answer($stored);
                }
            }
            $this->current = ($this->loader)();
        }
        // A fetch left by an earlier request that has passed its time limit
        // was not waited on for most of it, so it starts again.
        if ($this->current !== null && $this->current->isExpired()) {
            $this->current = ($this->loader)();
        }
        $current = $this->current;
        if ($current === null) {
            return $this->stillUsable($this->lastSuccess) ? $this->lastSuccess : null;
        }
        // A fetch left running by an earlier request is carried on without
        // waiting, so its result is seen as soon as it has arrived.
        if (!$current->isFinished() && !$current->wait(0)) {
            return $this->wait($current);
        }
        $entry = self::resultOf($current);
        $this->remember($entry);
        $this->share($current, $entry);
        if ($this->isFresh($entry)) {
            return $this->answer($entry);
        }

        // Older than its lifetime, so a fresh fetch starts, and the copy
        // held answers while it runs.
        $this->current = ($this->loader)() ?? $current;
        if ($entry->success) {
            return $entry;
        }
        if ($this->stillUsable($this->lastSuccess)) {
            return $this->lastSuccess;
        }

        return $this->current === $current ? $this->answer($entry) : $this->wait($this->current);
    }

    private function wait(PendingFetch $fetch): ?DirectoryEntry
    {
        if ($this->stillUsable($this->lastSuccess)) {
            return $this->lastSuccess;
        }
        if (!$fetch->wait($this->waitBudgetMs)) {
            return null;
        }
        $entry = self::resultOf($fetch);
        $this->remember($entry);
        $this->share($fetch, $entry);

        return $this->answer($entry);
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

        return ($this->clock)() - $entry->fetchedAt < $limit;
    }

    /**
     * Writes the result of a fetch to the shared cache, once.
     */
    private function share(PendingFetch $fetch, DirectoryEntry $entry): void
    {
        if ($this->save !== null && $this->saved !== $fetch) {
            $this->saved = $fetch;
            ($this->save)($entry);
        }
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
            ($this->clock)() - $known->fetchedAt < $this->lifetime + $this->lifetime;
    }
}
