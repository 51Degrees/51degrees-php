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

namespace fiftyone\pipeline\ipintelligence;

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\engines\AspectDataDictionary;

/**
 * The Element Data of the IP Intelligence cloud engine, which gives any of
 * its properties as weighted values.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/ip-intelligence-specification/data-model.md#user-facing-structure
 */
class IpIntelligenceCloudData extends AspectDataDictionary
{
    // The weighting of the only value of a property, which has all of it.
    private const FULL_RAW_WEIGHTING = 65535;

    /**
     * Get a property as a list of weighted values, whether or not get()
     * gives it as one. The list is in the form get() gives a weighted
     * property in. A property with one value has a list of one with the full
     * weighting, as the cloud gives none.
     *
     * @param string $key The property's name, in any letter case
     * @return AspectPropertyValue The weighted values, or why there are none
     * @throws \Exception when the property is missing, as get() does
     */
    public function getWeighted(string $key)
    {
        $value = $this->get($key);
        if (!$value instanceof AspectPropertyValue) {
            $value = new AspectPropertyValue(null, $value);
        }
        if (!$value->hasValue || self::isWeighted($value->value)) {
            return $value;
        }

        return new AspectPropertyValue(null, [[
            Constants::WEIGHTED_VALUE_KEY => $value->value,
            Constants::WEIGHTED_RAW_WEIGHTING_KEY => self::FULL_RAW_WEIGHTING
        ]]);
    }

    /**
     * @param mixed $value
     */
    private static function isWeighted($value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_array($item) || !isset($item[Constants::WEIGHTED_RAW_WEIGHTING_KEY])) {
                return false;
            }
        }

        return true;
    }
}
