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

use InvalidArgumentException;
use RuntimeException;

/**
 * The Human Confidence class library. Redeems a sealed Human Confidence
 * result on the server, outside a Pipeline, as {@see DidClient} redeems a
 * sealed creator context result, and returns a typed
 * {@see HumanConfidenceRedeemResult}.
 *
 * The page hands the sealed result to its server with the page id, and the
 * server gives the client the sealed result and the transaction it issued
 * for that page. The client sends both exactly as given and never makes a
 * transaction of its own.
 *
 * Every input goes in the form body of one POST to `hc/redeem`, and none in
 * the URL. The client sends it through the same transport as
 * {@see DidClient}, reports the same Redemption outcome,
 * {@see RedeemStatus}, and throws as {@see DidClient::redeem()} does, with
 * the License Key, the sealed result and the transaction hidden in every
 * error.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#the-human-confidence-class-library
 */
final class HumanConfidenceClient
{
    /** The cloud API base used when no endpoint is given or set. */
    public const DEFAULT_ENDPOINT = DidClient::DEFAULT_ENDPOINT;

    /**
     * The environment variable read for the API base when the constructor
     * argument is absent, the same one the Cloud Request Engine and
     * {@see DidClient} read.
     */
    public const CLOUD_ENDPOINT_VARIABLE = DidClient::CLOUD_ENDPOINT_VARIABLE;

    /** The path of the redeem endpoint under the API base. */
    public const REDEEM_PATH = 'hc/redeem';

    private string $licenseKey;
    private string $endpoint;
    private CloudCaller $cloud;

    /**
     * @param string $licenseKey The account's License Key, server side
     *     only, valid for Human Confidence.
     * @param string|null $endpoint The API base including `/api/v4/`. When
     *     null the `_51DEGREES_CLOUD_ENDPOINT` environment variable is read,
     *     then {@see HumanConfidenceClient::DEFAULT_ENDPOINT}. A value with
     *     or without a trailing slash is normalised to end in exactly one.
     * @param callable|null $transport An HTTP transport for tests, called as
     *     {@see DidClient} calls its own.
     *
     * @throws InvalidArgumentException when the License Key is empty.
     */
    public function __construct(
        string $licenseKey,
        ?string $endpoint = null,
        ?callable $transport = null
    ) {
        if (trim($licenseKey) === '') {
            throw new InvalidArgumentException('A License Key is required.');
        }
        $this->licenseKey = $licenseKey;
        $this->endpoint = CloudCaller::endpointFrom($endpoint);
        $this->cloud = new CloudCaller(
            $this->endpoint,
            $this->licenseKey,
            $transport
        );
    }

    /**
     * Leaves the License Key out of what var_dump() and print_r() show.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['endpoint' => $this->endpoint];
    }

    /** The API base, ending in one slash. */
    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * Redeems a sealed Human Confidence result with one POST to
     * `{endpoint}hc/redeem`, whose form body holds `sealedResult`,
     * `transaction` and `license`. The request is made once and never
     * repeated, because a sealed result redeems once.
     *
     * @param string $sealedResult The sealed result exactly as the page
     *     received it.
     * @param string|null $transaction The transaction the page was given,
     *     sent exactly as given. Null, the default, is sent as empty.
     *
     * @return HumanConfidenceRedeemResult For a 200, and for a 503, which
     *     is always {@see RedeemStatus::Unconfirmed}.
     *
     * @throws InvalidArgumentException when the cloud answered 400,
     *     carrying the cloud's message.
     * @throws NotSupportedException when the remote server does not offer
     *     Human Confidence redemption (404), naming the redeem URL.
     * @throws CloudException for any other status.
     * @throws RuntimeException when the cloud cannot be reached or the
     *     request does not complete.
     */
    public function redeem(
        string $sealedResult,
        ?string $transaction = null
    ): HumanConfidenceRedeemResult {
        $transaction ??= '';
        return $this->cloud->redeem(
            self::REDEEM_PATH,
            [
                'sealedResult' => $sealedResult,
                'transaction' => $transaction,
                'license' => $this->licenseKey,
            ],
            [$sealedResult, $transaction],
            'Human Confidence redemption',
            HumanConfidenceRedeemResult::fromResponse(...)
        );
    }
}
