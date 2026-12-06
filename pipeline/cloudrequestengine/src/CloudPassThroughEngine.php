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

namespace fiftyone\pipeline\cloudrequestengine;

/**
 * Reads one member of the cloud service's response that no other engine in
 * this package reads, such as `browserderived`, and makes its Properties
 * part of the Flow Data under the same name, each with the type the Cloud
 * Request Engine's accessible Properties give it. It is a cloud engine like
 * the others, so it reads the response the Cloud Request Engine already
 * fetched and makes no request of its own, and it gives no data where the
 * Resource Key has no product for the member.
 *
 * This is how a server passes the cloud service's page scripts on to the
 * browser. A script the service hands out, such as a browser test, is a
 * JavaScript Property of its member, so the JSON Builder lists it and the
 * JavaScript Builder runs it in the page, and the page sends its answers
 * back to the server. No Property is named here: the metadata type, or the
 * response's `javascriptProperties` list, says which Properties are
 * JavaScript.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/cloud-aspect-engine.md
 */
class CloudPassThroughEngine extends CloudEngine
{
    /**
     * @param string $elementDataKey The name of the member of the cloud
     *   response to read, which is also this engine's Data Key.
     * @throws \InvalidArgumentException where the name is blank
     */
    public function __construct(string $elementDataKey)
    {
        parent::__construct();
        $dataKey = strtolower(trim($elementDataKey));
        if ($dataKey === '') {
            throw new \InvalidArgumentException(
                'A cloud pass through engine must be given the name of the ' .
                'member of the cloud response it reads.'
            );
        }
        $this->dataKey = $dataKey;
    }
}
