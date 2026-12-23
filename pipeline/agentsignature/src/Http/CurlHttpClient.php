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

namespace fiftyone\pipeline\agentsignature\Http;

/**
 * The HttpClient the element makes for itself, which uses curl and never
 * follows a redirect, since the address fetched is chosen by whoever sent
 * the request.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#start-up-activity
 */
final class CurlHttpClient implements HttpClient
{
    private ?string $caFile;

    /**
     * @param null|string $caFile a file of the certificate authorities to
     *   trust in place of the system's, or null for the system's
     */
    public function __construct(?string $caFile = null)
    {
        $this->caFile = $caFile;
    }

    public function start(string $url, array $headers, int $maxBytes, int $timeoutMs): HttpTransfer
    {
        return new CurlTransfer($url, $headers, $maxBytes, $timeoutMs, $this->caFile);
    }
}
