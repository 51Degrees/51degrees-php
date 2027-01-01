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

namespace fiftyone\pipeline\ipintelligence;

use fiftyone\pipeline\cloudrequestengine\CloudEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestFailedData;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\engines\AspectDataDictionary;

/**
 * The IP intelligence cloud engine requires the 51Degrees
 * CloudRequestEngine to be placed in a pipeline before it. It takes the
 * raw JSON response produced by the CloudRequestEngine and parses out the
 * IP intelligence segment, which is keyed "ip" - matching
 * ip-intelligence-dotnet's IpiCloudEngine.ElementDataKey and the cloud
 * service JSON.
 *
 * Weighted properties (for example Mcc, CountryCodesGeographical and
 * CountryCodesPopulation) are returned as a list of
 * ['value' => ..., 'rawweighting' => ...] arrays in an AspectPropertyValue,
 * the same arrays the on-premise engine gives. The Element Data's getWeighted
 * gives any property that way.
 */
class IpIntelligenceCloud extends CloudEngine
{
    public string $dataKey = Constants::ELEMENT_DATA_KEY;

    /**
     * Process the cloud response for IP intelligence.
     *
     * @throws \Exception
     */
    public function processInternal(FlowData $flowData): void
    {
        if (self::cloudRequestEngine($flowData->pipeline) === null) {
            throw new \Exception('IP intelligence data was not available. The IP intelligence cloud engine requires a CloudRequestEngine to be placed in the pipeline before it.');
        }

        parent::processInternal($flowData);

        $data = $flowData->tryGet($this->dataKey);
        if ($data instanceof CloudRequestFailedData) {
            $flowData->setElementData(new IpIntelligenceCloudFailedData($this));
        } elseif ($data instanceof AspectDataDictionary) {
            $weighted = new IpIntelligenceCloudData($this, $data->asDictionary());
            $weighted->missingPropertyService = $data->missingPropertyService;
            $flowData->setElementData($weighted);
        }
    }
}
