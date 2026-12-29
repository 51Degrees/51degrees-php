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
 * The messages of the agent signature element.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#element-data
 */
final class Messages
{
    public const NO_VALUE_ABSENT = 'No signature headers were present in the request';
    public const NO_VALUE_MALFORMED = 'The signature headers could not be read';
    public const NO_VALUE_WRONG_TAG = 'No signature in the request was made for automated agent traffic';
    public const NO_VALUE_NO_AGENT = 'The signature named no agent, so there was nowhere to fetch a key from';
    public const NO_VALUE_UNBOUND = 'The signature covered nothing that ties it to this request, so it was not checked.';
    public const NO_VALUE_INLINE_DIRECTORY = 'The agent sent its key with the request rather than publishing it, which this element does not accept.';
    public const NO_VALUE_PASSED_ON = 'The signature was not in the request headers, so this element did not check it.';
    public const NO_VALUE_NOT_SENT = 'The signature did not carry this information';
    public const NO_VALUE_PURPOSE_NOT_READ = 'The signature was not verified so the directory was not read';
    public const NO_VALUE_PURPOSE_NOT_STATED = 'The agent does not say what its keys are for';
    public const NO_VALUE_NO_CARD = 'No agent card available';

    public const LOG_IS_CRAWLER_POSITION = 'The agent signature element sets IsCrawler in the device detection data, so it has to come after device detection. In this Pipeline device detection comes after it, so a signed request keeps the IsCrawler value device detection gives it.';
    public const LOG_DIRECTORY_FETCH_FAILED = "The key directory at '%s' could not be read because %s. The request reports the Unverified status, which is not evidence against the agent.";
    public const LOG_DIRECTORY_PENDING = "The key directory at '%s' had not been fetched after %dms, so this request reports the Timeout status. The next request from this agent that uses this element carries the fetch on, and starts it again once its time limit has passed.";
    public const LOG_FETCH_LIMIT = "The key directory at '%s' was not fetched, because this element already holds %d fetches unfinished, so this request reports the Timeout status.";
    public const LOG_CARD_FETCH_FAILED = "The agent card at '%s' could not be read because %s. The signature status is unaffected.";
    public const LOG_REGISTRY_FETCH_FAILED = "The agent card registry at '%s' could not be read because %s. The signature status is unaffected.";
    public const LOG_CARD_IGNORED = "The agent card at '%s' is ignored, because the agent card at '%s' names the same keys and was read first.";
    public const LOG_REGISTRY_CARDS_NOT_READ = "%d of the %d agent cards in the registry at '%s' could not be read.";
    public const LOG_REGISTRY_IGNORED = "The agent card registry at '%s' is ignored. The element reads a registry only at an HTTPS address that carries no user information and is not written as an address that is not globally reachable. The signature status is unaffected.";
    public const LOG_MILLISECOND_KEY_TIMES = "The key directory at '%s' carried key times in milliseconds where the standard uses seconds, so the times were divided by 1,000.";
    public const LOG_SHARED_SECRET = "A request was signed with the shared secret algorithm '%s' using key id '%s'. The Web Bot Auth protocol forbids shared secrets, so the signature was not verified. This points at a misconfigured agent and is worth an operator's attention.";

    public const SETTING_UNKNOWN = "The agent signature element has no setting '%s'. Its settings are %s.";
    public const SETTING_PERIOD = "The agent signature setting '%s' is a period in milliseconds, which must be a whole number from 0 to %d.";
    public const SETTING_COUNT = "The agent signature setting '%s' must be a whole number of at least 1.";
    public const SETTING_BOOLEAN = "The agent signature setting '%s' must be true or false.";
    public const SETTING_TYPE = "The agent signature setting '%s' must be %s.";
    public const CORE_VERSION = 'The agent signature element needs the fiftyone.pipeline.core package of the same release, or a fixed scheme without trusted forwarded evidence.';

    /** The most characters of one text a request or a response carried that a message holds. */
    private const MAX_LOGGED_CHARACTERS = 200;

    /**
     * Text that a request or a response carried, as a message holds it, so
     * the message stays on one line and the text ends where the message's
     * own quote does. Each byte that is not a printable ASCII character is
     * written as an escape, as is the quote mark, and a backslash as two, so
     * an escape and the same characters sent as text read apart. The text
     * is written one byte at a time, and ends with "..." before the first
     * one that would pass the limit, so an escape is never cut.
     */
    public static function loggable(string $text): string
    {
        $written = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; ++$i) {
            $next = $text[$i];
            if ($next === '\\') {
                $next = '\\\\';
            } elseif ($next < ' ' || $next > '~' || $next === "'") {
                $next = sprintf('\\x%02x', ord($next));
            }
            if (strlen($written) + strlen($next) > self::MAX_LOGGED_CHARACTERS) {
                return $written . '...';
            }
            $written .= $next;
        }

        return $written;
    }
}
