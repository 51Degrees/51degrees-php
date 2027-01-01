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

namespace fiftyone\pipeline\cloudrequestengine;

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;

/**
 * The Evidence the Cloud Request Engine accepts, being the evidence keys the
 * cloud service lists that a request can carry, every page script's answer, as
 * isAnswerKey says, and the sealed Human Confidence result with its page id, which the engine reads
 * itself.
 * The answers have names that change with each script, so the service's
 * list cannot hold every one. They are part of the cache key, so two
 * requests that differ only in an answer never share a cached response.
 * The list holds those listed keys.
 */
class CloudRequestEvidenceKeyFilter extends BasicListEvidenceKeyFilter
{
    /**
     * @param string $key key to check in the filter
     * @return bool whether the key is listed, is an answer, or is one the
     *   engine redeems a sealed Human Confidence result with
     */
    public function filterEvidenceKey(string $key): bool
    {
        return parent::filterEvidenceKey($key) || self::isAnswerKey($key) ||
            self::isRedeemKey($key);
    }

    /**
     * Whether an Evidence key is the sealed Human Confidence result or its
     * page id, in any letter case.
     */
    public static function isRedeemKey(string $key): bool
    {
        return strcasecmp($key, SealedHumanConfidence::EVIDENCE) === 0 ||
            strcasecmp($key, SealedHumanConfidence::PAGE_EVIDENCE) === 0;
    }

    /**
     * Whether an Evidence key is a page script's answer, being a query or
     * cookie value whose name starts with 51D_ in any letter case, the bare
     * name 51D_ included.
     */
    public static function isAnswerKey(string $key): bool
    {
        $parts = explode(Constants::EVIDENCE_SEPERATOR, $key, 2);
        if (count($parts) !== 2
            || !in_array(strtolower($parts[0]), Constants::ANSWER_PREFIXES, true)
        ) {
            return false;
        }

        return strncasecmp(
            $parts[1],
            Constants::ANSWER_NAME_START,
            strlen(Constants::ANSWER_NAME_START)
        ) === 0;
    }
}
