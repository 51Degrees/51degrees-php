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

namespace fiftyone\pipeline\core;

/**
 * Class containing project's constants.
 */
class Constants
{
    public const SETHEADER_ELEMENT_KEY = 'set-headers';
    public const SETHEADER_DATA_KEY = 'responseheaderdictionary';
    public const ACCEPTCH_HEADER = 'Accept-CH';

    /**
     * The evidence key the page request uses to ask for a different name
     * for the client side object.
     */
    public const EVIDENCE_OBJECT_NAME = 'query.fod-js-object-name';

    /**
     * The evidence key the page request uses to say whether the client side
     * script may write cookies.
     */
    public const EVIDENCE_ENABLE_COOKIES = 'query.fod-js-enable-cookies';

    /**
     * Keys that are never passed on, whichever Flow Element accepts them, in
     * lower case and matched as whole keys. A service that trusts forwarded
     * Evidence reads these names as what a front server received. The Cloud
     * Request Engine and the JavaScript Builder leave them out.
     */
    public const EVIDENCE_NEVER_PASSED_ON = [
        'query.signature',
        'query.signature-input',
        'query.signature-agent',
        'query.host',
        'query.protocol',
        'query.request-method',
        'query.request-path',
        'query.request-query',
    ];
}
