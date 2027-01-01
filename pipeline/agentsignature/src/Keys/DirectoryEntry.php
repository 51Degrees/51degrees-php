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
 * The result of fetching a key directory, a success or a failure, with
 * when it was fetched.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class DirectoryEntry
{
    public bool $success;
    public ?KeyDirectory $directory;
    public ?AgentCard $card;
    /** When it was fetched, by now(). */
    public float $fetchedAt;
    public ?string $failureReason;
    /** The response's max-age in seconds, or null. */
    public ?int $maxAge;
    /** The directory document as fetched, or null where the card held the keys. */
    public ?string $directoryJson = null;

    private function __construct(bool $success, ?KeyDirectory $directory, ?AgentCard $card, float $fetchedAt, ?string $failureReason, ?int $maxAge)
    {
        $this->success = $success;
        $this->directory = $directory;
        $this->card = $card;
        $this->fetchedAt = $fetchedAt;
        $this->failureReason = $failureReason;
        $this->maxAge = $maxAge;
    }

    public static function succeeded(KeyDirectory $directory, ?AgentCard $card, float $fetchedAt, ?int $maxAge): self
    {
        return new self(true, $directory, $card, $fetchedAt, null, $maxAge);
    }

    public static function failed(float $fetchedAt, string $reason): self
    {
        return new self(false, null, null, $fetchedAt, $reason, null);
    }

    /**
     * The time in seconds that the age of an entry is measured by, which
     * setting the system time does not change.
     */
    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * How long ago it was fetched, in seconds.
     */
    public function age(): float
    {
        return self::now() - $this->fetchedAt;
    }

    /**
     * The entry as plain values, for a shared cache, holding the documents
     * as they were fetched and no objects. It gives when it was fetched as
     * the system time, for another host, and by now() with the ID of the
     * clock that reads, for another process on this one.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'fetchedAt' => microtime(true) - $this->age(),
            'elapsedAt' => $this->fetchedAt,
            'clockId' => HostClock::id(),
            'reason' => $this->failureReason,
            'maxAge' => $this->maxAge,
            'directory' => $this->directoryJson,
            'card' => $this->card === null ? null : $this->card->json,
            'cardUrl' => $this->card === null ? null : $this->card->clientId,
        ];
    }

    /**
     * The entry toArray gave, read again, or null where the values cannot
     * be read as one. Its age is worked out here once, and then grows with
     * now().
     *
     * @param mixed $values
     */
    public static function fromArray($values): ?self
    {
        if (!is_array($values) || !is_bool($values['success'] ?? null) ||
            (!is_int($values['fetchedAt'] ?? null) && !is_float($values['fetchedAt'] ?? null))) {
            return null;
        }
        $fetchedAt = self::now() - self::ageOf($values);
        if (!$values['success']) {
            return self::failed($fetchedAt, is_string($values['reason'] ?? null) ? $values['reason'] : 'the fetch failed');
        }
        $card = null;
        if (is_string($values['card'] ?? null) && is_string($values['cardUrl'] ?? null)) {
            $card = AgentCard::parse($values['card'], $values['cardUrl']);
            if ($card === null) {
                return null;
            }
        }
        $json = is_string($values['directory'] ?? null) ? $values['directory'] : null;
        $directory = $json === null ? ($card === null ? null : $card->jwks) : KeyDirectory::fromJson($json);
        if ($directory === null) {
            return null;
        }
        $maxAge = $values['maxAge'] ?? null;
        $entry = self::succeeded($directory, $card, $fetchedAt, is_int($maxAge) ? $maxAge : null);
        $entry->directoryJson = $json;

        return $entry;
    }

    /**
     * How long ago the values toArray gave were fetched, in seconds, and
     * never below zero. It is measured by now() where the values were made
     * on the clock this process reads, and otherwise by the system time.
     *
     * @param array<mixed> $values
     */
    private static function ageOf(array $values): float
    {
        $elapsedAt = $values['elapsedAt'] ?? null;
        $clockId = $values['clockId'] ?? null;
        $age = (is_int($elapsedAt) || is_float($elapsedAt)) && is_string($clockId) && $clockId === HostClock::id()
            ? self::now() - $elapsedAt
            : microtime(true) - $values['fetchedAt'];

        return max(0.0, (float) $age);
    }
}
