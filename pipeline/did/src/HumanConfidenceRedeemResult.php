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

namespace fiftyone\pipeline\did;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The typed answer to {@see HumanConfidenceClient::redeem()}, built from the
 * body `hc/redeem` sent with a 200 or a 503.
 *
 * {@see HumanConfidenceRedeemResult::$status} is the Redemption outcome, as
 * the 51Did client's {@see RedeemStatus}, with the same values. Where it is
 * {@see RedeemStatus::Success}, {@see HumanConfidenceRedeemResult::$humanConfidence}
 * is the Value the sealed result carries and
 * {@see HumanConfidenceRedeemResult::$humanConfidenceSource} the source it
 * carries. Wherever it is not, the Value is Medium and the source is null.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#the-human-confidence-class-library
 */
final class HumanConfidenceRedeemResult
{
    /** The format the cloud writes `verifiedAt` in, ISO 8601 UTC to the second. */
    public const VERIFIED_AT_FORMAT = RedeemResult::VERIFIED_AT_FORMAT;

    /** The Values a sealed result redeems to. */
    private const LEVELS = ['High', 'Medium', 'Low'];

    /**
     * What happened to the sealed result, from `status`. A 503 is always
     * {@see RedeemStatus::Unconfirmed}, whatever the body says. A body that
     * is not a JSON object, or holds no `status`, and a word this build
     * does not know, read as {@see RedeemStatus::Unreadable}. So does a
     * `success` whose Value or source is not one this build knows. Where it
     * is not {@see RedeemStatus::Success}, HumanConfidence is Medium and
     * HumanConfidenceSource is null.
     */
    public readonly RedeemStatus $status;

    /**
     * The `status` string exactly as the cloud sent it, so a word read as
     * {@see RedeemStatus::Unreadable} because it is not known is still
     * visible. Null where the body was not read or held no `status`.
     */
    public readonly ?string $rawStatus;

    /**
     * The Value the sealed result carries, High, Medium or Low.
     */
    public readonly HumanConfidence $humanConfidence;

    /**
     * The source the sealed result carries, Passive or Active.
     */
    public readonly ?HumanConfidenceSource $humanConfidenceSource;

    /** When the result was sealed, UTC, or null. */
    public readonly ?DateTimeImmutable $verifiedAt;

    /** Whole seconds between sealing and redemption, or null. */
    public readonly ?int $secondsSinceVerified;

    /** The HTTP status, 200 or 503. */
    public readonly int $statusCode;

    /**
     * The response body as received, except that a License Key the client
     * holds is hidden in it, and the sealed result and the transaction sent
     * are hidden in its `humanConfidenceNullReason`.
     */
    public readonly string $raw;

    public function __construct(
        RedeemStatus $status,
        ?string $rawStatus,
        HumanConfidence $humanConfidence,
        ?HumanConfidenceSource $humanConfidenceSource,
        ?DateTimeImmutable $verifiedAt,
        ?int $secondsSinceVerified,
        int $statusCode,
        string $raw
    ) {
        $this->status = $status;
        $this->rawStatus = $rawStatus;
        $this->humanConfidence = $humanConfidence;
        $this->humanConfidenceSource = $humanConfidenceSource;
        $this->verifiedAt = $verifiedAt;
        $this->secondsSinceVerified = $secondsSinceVerified;
        $this->statusCode = $statusCode;
        $this->raw = $raw;
    }

    /**
     * Builds the result from a redeem response, as
     * {@see HumanConfidenceRedeemResult::$status} describes.
     */
    public static function fromResponse(int $statusCode, string $body): self
    {
        if ($statusCode === 503) {
            return self::notRedeemed(RedeemStatus::Unconfirmed, null, $statusCode, $body);
        }
        // Only a JSON object is an answer.
        $json = json_decode($body, true);
        if (!is_array($json) || !(json_decode($body) instanceof \stdClass)) {
            return self::notRedeemed(RedeemStatus::Unreadable, null, $statusCode, $body);
        }
        $rawStatus = isset($json['status']) && is_string($json['status'])
            ? $json['status']
            : null;
        $status = RedeemStatus::fromCloud($rawStatus) ?? RedeemStatus::Unreadable;

        $verifiedAt = null;
        if (isset($json['verifiedAt']) && is_string($json['verifiedAt'])) {
            $parsed = DateTimeImmutable::createFromFormat(
                self::VERIFIED_AT_FORMAT,
                $json['verifiedAt'],
                new DateTimeZone('UTC')
            );
            $verifiedAt = $parsed === false ? null : $parsed;
        }
        $seconds = isset($json['secondsSinceVerified'])
            && is_numeric($json['secondsSinceVerified'])
            ? (int) $json['secondsSinceVerified']
            : null;

        $level = $json['humanConfidence'] ?? null;
        $source = isset($json['humanConfidenceSource']) && is_string($json['humanConfidenceSource'])
            ? HumanConfidenceSource::tryFrom($json['humanConfidenceSource'])
            : null;
        if (
            $status !== RedeemStatus::Success ||
            !is_string($level) ||
            !in_array($level, self::LEVELS, true) ||
            $source === null
        ) {
            return new self(
                $status === RedeemStatus::Success ? RedeemStatus::Unreadable : $status,
                $rawStatus,
                HumanConfidence::Medium,
                null,
                $verifiedAt,
                $seconds,
                $statusCode,
                $body
            );
        }

        return new self(
            $status,
            $rawStatus,
            HumanConfidence::from($level),
            $source,
            $verifiedAt,
            $seconds,
            $statusCode,
            $body
        );
    }

    /**
     * A result whose body was not read, or held no answer.
     */
    private static function notRedeemed(
        RedeemStatus $status,
        ?string $rawStatus,
        int $statusCode,
        string $body
    ): self {
        return new self(
            $status,
            $rawStatus,
            HumanConfidence::Medium,
            null,
            null,
            null,
            $statusCode,
            $body
        );
    }
}
