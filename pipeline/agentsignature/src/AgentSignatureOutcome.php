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

namespace fiftyone\pipeline\agentsignature;

/**
 * What the process found for one request, before it is written to the
 * element's data.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#process
 */
final class AgentSignatureOutcome
{
    public string $status = Constants::STATUS_INVALID;
    public string $reason = Constants::REASON_MALFORMED;
    public string $missingMessage = Messages::NO_VALUE_NOT_SENT;
    public ?string $agent = null;
    public ?string $keyId = null;
    public ?string $algorithm = null;
    public ?int $created = null;
    public ?int $expires = null;
    public ?string $nonce = null;
    public ?string $purpose = null;
    public bool $directoryWasRead = false;
    public ?string $name = null;
    public ?string $productToken = null;
    public ?string $cardUrl = null;

    /**
     * The key address whose card the registries may give, looked for once
     * the request's outcome is decided.
     */
    public ?string $cardKeyUrl = null;

    public function fail(string $status, string $reason, string $missingMessage): self
    {
        $this->status = $status;
        $this->reason = $reason;
        $this->missingMessage = $missingMessage;

        return $this;
    }
}
