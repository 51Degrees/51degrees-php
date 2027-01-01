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

namespace fiftyone\pipeline\agentsignature\Http;

/**
 * Makes the HTTPS requests that key directories, agent cards and
 * registries are fetched with. A request is started and then waited on
 * for as long as the caller can spare, so a request that has not finished
 * is left running for a later wait.
 *
 * An implementation looks up host names and connects by itself. It must look
 * each name up once, check every address with
 * AddressCheck::isGloballyReachable, and connect only to one that passed, or
 * send the requests through a proxy that does.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
interface HttpClient
{
    /**
     * Starts a GET request.
     *
     * @param array<string, string> $headers the request headers by name
     * @param int $maxBytes the most of the body that is read, past which
     *   the request fails
     * @param int $timeoutMs the time limit on the whole request, which
     *   counts only the time the request is waited on, and not the time
     *   between two waits. A request the client ends for its own reasons,
     *   such as a time limit it counts from the start, is a failed fetch.
     */
    public function start(string $url, array $headers, int $maxBytes, int $timeoutMs): HttpTransfer;
}
