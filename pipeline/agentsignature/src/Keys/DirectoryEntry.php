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
    /** When it was fetched, in seconds on the element's clock. */
    public float $fetchedAt;
    public ?string $failureReason;
    /** The response's max-age in seconds, or null. */
    public ?int $maxAge;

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
}
