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

namespace fiftyone\pipeline\geolocation\tests;

use fiftyone\pipeline\cloudrequestengine\HttpClient;
use fiftyone\pipeline\geolocation\GeoLocationPipelineBuilder;
use PHPUnit\Framework\TestCase;

/**
 * A write to the ElementData of GeoLocationCloud once it has finished
 * is kept, with a warning.
 */
class ReadOnlyTests extends TestCase
{
    public function testGeoLocationCloudElementDataKeepsAWriteOnceProcessed(): void
    {
        $client = new class extends HttpClient {
            public function makeCloudRequest(string $type, string $url, ?string $content, ?string $originHeader): string
            {
                if (strpos($url, 'accessibleProperties') !== false) {
                    return '{"Products": {"location": {"DataTier": "tier", "Properties": [{"Name": "Town", "Type": "String", "Category": "Location"}]}}}';
                }
                if (strpos($url, 'evidencekeys') !== false) {
                    return '["query.51D_Pos_latitude", "query.51D_Pos_longitude"]';
                }

                return '{"location": {"town": "Reading"}, "javascriptProperties": []}';
            }
        };
        $pipeline = (new GeoLocationPipelineBuilder([
            'resourceKey' => 'mock_resource_key',
            'locationProvider' => 'fiftyonedegrees',
            'httpClient' => $client
        ]))->build();
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('query.51D_Pos_latitude', '51.4');
        $flowData->evidence->set('query.51D_Pos_longitude', '-0.9');
        $flowData->process();

        $flowData->location->probe = 1;
        $this->assertSame(1, $flowData->location->probe);
    }
}
