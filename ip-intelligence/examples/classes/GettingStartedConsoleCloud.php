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

namespace fiftyone\pipeline\ipintelligence\examples\classes;

use fiftyone\pipeline\ipintelligence\IpIntelligencePipelineBuilder;

/**
 * Getting started (cloud) example. Looks up IP intelligence data for a set
 * of IP addresses using the 51Degrees cloud service.
 */
class GettingStartedConsoleCloud
{
    /**
     * @param array<string, mixed> $settings Pipeline builder settings. Must
     *   contain a 'resourceKey'. An 'httpClient' may be supplied for testing.
     * @param resource $output Stream to write the report to.
     */
    public function run(array $settings, $output): void
    {
        $pipeline = (new IpIntelligencePipelineBuilder($settings))->build();

        foreach (ExampleConstants::EVIDENCE_VALUES as $evidence) {
            $this->analyseEvidence($evidence, $pipeline, $output);
        }

        // A free resource key, or a paid one set up without them, does not
        // return the properties that need a paid key, so the example says
        // once what to do about it.
        $missing = ExampleUtils::getMissingPaidProperties(
            $pipeline->getElement('ip'),
            ExampleConstants::OUTPUT_PROPERTIES
        );
        if ($missing !== []) {
            fwrite($output, ExampleUtils::getPaidPropertiesMessage($missing, __FILE__) . "\n");
        }
    }

    /**
     * @param array<string, string> $evidence
     * @param resource $output
     */
    private function analyseEvidence(array $evidence, $pipeline, $output): void
    {
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->setArray($evidence);
        $result = $flowData->process();

        fwrite($output, "Input values:\n");
        foreach ($evidence as $key => $value) {
            fwrite($output, sprintf("\t%s: %s\n", $key, $value));
        }

        fwrite($output, "Results:\n");
        // Only Country is free in Cloud V5 Basic. Every other property the
        // example prints, the registration ones included, needs a paid
        // resource key, and is read only when the key in use returns it.
        ExampleUtils::outputCloudProperties(
            $pipeline->getElement('ip'),
            $result->ip,
            ExampleConstants::OUTPUT_PROPERTIES,
            $output
        );
        ExampleUtils::outputWeightings($result->ip, ExampleConstants::WEIGHTING_PROPERTIES, $output);
        fwrite($output, "\n");
    }
}
