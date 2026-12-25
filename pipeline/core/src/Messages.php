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

namespace fiftyone\pipeline\core;

/**
 * Constants used for messages returned to the user. These can be error
 * messages, or otherwise. Messages which require formatting will contain
 * format characters e.g. %s.
 */
class Messages
{
    /**
     * Written to PHP's error log, with the entry, when the Logger cannot
     * write to its file. The placeholder is the file.
     */
    public const LOG_FILE_NOT_WRITTEN = "The pipeline log entry could not be written to '%s', so it is written here:";

    /**
     * Error message thrown when there is no matching element in the FlowData.
     */
    public const NO_ELEMENT_DATA = "There is no element data for '%s' against this flow data. Available element data keys are: '%s'";
    public const NO_ELEMENT_DATA_NULL = "There is no element data for '%s' against this flow data.'";

    /**
     * Thrown when a configuration gives an element's builder a build
     * parameter it has no method for. This takes the parameter, then the
     * builder.
     */
    public const BUILD_PARAMETER_NOT_SUPPORTED = "The build parameter '%s' has no set or add method in the builder '%s'.";

    /**
     * Logged once when a deprecated Data Key is used. This takes the
     * deprecated key, then the key that replaces it.
     */
    public const DATA_KEY_DEPRECATED = "The Data Key '%s' is deprecated and will be removed in a later release. Use '%s', which gives the same element and data.";
    public const PASS_KEY_VALUE = 'Must pass key and value';
    public const FLOW_DATA_PROCESSED = 'FlowData already processed';

    /**
     * Logged once for each kind of write when something is added to a
     * FlowData that has finished processing. The write still takes effect.
     * This takes what was added.
     */
    public const FLOW_DATA_FINISHED = '%s was added to a FlowData that has finished processing. It is kept, but a finished FlowData should not be changed. Add it before processing, or in a FlowElement.';

    /**
     * The message of the exception FlowData::setValue throws where the
     * FlowElement processing now neither provides nor shares the data, or
     * none is processing. This takes the Data Key.
     */
    public const ELEMENT_DATA_NOT_SHARED = "Element data under key '%s' cannot be written, because the element now processing neither provides nor shares it.";

    /**
     * Logged once for each class and name when a property is set on
     * ElementData once the FlowElement that writes it has finished. The
     * value is still set. This takes the name, then the element's Data Key.
     */
    public const ELEMENT_DATA_FINISHED = "'%s' was set on the data for element '%s' after the FlowElement that writes it has finished processing. The value is kept, but finished data should not be changed. Set it while the FlowElement processes instead.";

    /**
     * Logged when a property of a Pipeline other than a setting, such as
     * flowElements, is set. The Pipeline is left as it was. This takes the
     * name of the property as a format argument.
     */
    public const PIPELINE_IMMUTABLE = "A Pipeline cannot be changed once it is built, so '%s' was not set. Build a new Pipeline with the FlowElements it needs instead.";

    /**
     * Logged once for each setting, such as suppressProcessExceptions, set
     * on a Pipeline once it is built. The new value is used. This takes the
     * name of the setting as a format argument.
     */
    public const PIPELINE_SETTING_CHANGED = "'%s' was set on a Pipeline after it was built. The new value is used, but give it in the settings when the Pipeline is built instead.";

    /**
     * Logged when a filter function is set on the evidence key filter a
     * Pipeline gives, which every caller shares, so it is not set. This
     * takes the name of the property as a format argument.
     */
    public const PIPELINE_FILTER_SHARED = "The Pipeline's evidence key filter is shared by every caller, so '%s' was not set on it. Filter the Evidence in your own code, or give a FlowElement the filter it needs.";

    /**
     * Thrown when a Pipeline has no element with the key asked for. This
     * takes the key, then the Data Keys of the Pipeline's elements.
     */
    public const NO_ELEMENT = "There is no element for '%s' in this Pipeline. Available element keys are: '%s'";

    /**
     * A client-side response was asked for with a FlowData that has been
     * processed, so the Evidence the request supplied cannot be told from
     * the Evidence processing added.
     */
    public const CLIENT_SIDE_PROCESSED = 'Pass the FlowData for a client-side response before it is processed, because its ETag is calculated from the Evidence the request supplied.';

    /**
     * The JSON Bundler found no sequence number from a Sequence Element.
     */
    public const NO_SEQUENCE = 'The JSON Bundler needs a sequence number. Place a Sequence Element before the JSON Bundler in the Pipeline.';

    /**
     * Property does not start with SetHeader. This takes the name of a property as a format argument.
     */
    public const PROPERTY_NOT_SET_HEADER = "Property Name '%s' does not start with 'SetHeader'.";

    /**
     * Property Name is not in the valid format. This takes the property name
     * as format argument.
     */
    public const WRONG_PROPERTY_FORMAT = "Property Name '%s' is not in the expected format i.e. SetHeader[Component][HeaderName]. ";

    /**
     * Element not found in flowData. This takes the element datakey
     * as format argument.
     */
    public const ELEMENT_NOT_FOUND = "Element '%s' is not present in the FlowData. ";

    /**
     * Property not found in flowData. This takes the element dataKey
     * and property names as format arguments.
     */
    public const PROPERTY_NOT_FOUND = "Property '%s' is not present in the FlowData against '%s' ElementData. ";

    /**
     * Logged once for each class and name when a typed getter reads a
     * Property that is not there, or is null, which reads as the type's
     * empty value. This takes the name, then the element's Data Key.
     */
    public const PROPERTY_NOT_FOUND_READ_EMPTY = "Property '%s' is not present, or is null, in the data for element '%s', so it was read as an empty value. Check the property name, or read it with get() and check for null.";

    /**
     * A typed getter was asked for a Property whose value is not a single
     * value, such as a list. This takes the property name, then the type
     * asked for, as format arguments.
     */
    public const PROPERTY_NOT_SCALAR = "The value of property '%s' is not a single value, so it cannot be read as %s.";

    /**
     * Logged once for each class and name when a typed getter reads a value
     * that is not a single value, which reads as earlier releases read it.
     * This takes the property name, then the type asked for.
     */
    public const PROPERTY_NOT_SCALAR_READ_AS_BEFORE = "The value of property '%s' is not a single value, so it was read as %s the way earlier releases read it. Read it with get() instead.";
}
