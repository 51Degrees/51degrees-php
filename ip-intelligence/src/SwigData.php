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

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\engines\AspectData;

/**
 * Extension of AspectData for retrieving results created by the SWIG
 * wrapper of the on-premise IP intelligence engine.
 *
 * Property values (or the lack of one) are returned in an
 * AspectPropertyValue. Weighted properties (for example Mcc) are returned
 * as a list of ['value' => ..., 'rawweighting' => ...] arrays, matching the
 * shape returned by the cloud engine.
 *
 * SwigData, and the native results it holds, is not safe to use from
 * several threads at once, because reading a value writes into the native
 * results, and SwigData takes no lock. The caller is responsible for
 * thread-safe access, so a caller that shares an instance between threads
 * coordinates that itself.
 */
class SwigData extends AspectData
{
    /**
     * The properties the data file stores as an Azimuth or a Declination.
     * The native code writes their text to 3 places, and their numbers are
     * rounded here to match. The wrapper does not say how a value is stored,
     * so they are named.
     */
    private const ANGLE_PROPERTIES = ['latitude', 'longitude'];

    private const ANGLE_DECIMAL_PLACES = 3;

    /**
     * The type each type is read as for a list of weighted values. Any other
     * is read as weighted strings.
     */
    private const WEIGHTED_TYPES = [
        'bool' => 'weightedbool',
        'weightedbool' => 'weightedbool',
        'int' => 'weightedint',
        'weightedint' => 'weightedint',
        'double' => 'weighteddouble',
        'weighteddouble' => 'weighteddouble',
        'single' => 'weighteddouble',
        'weightedsingle' => 'weighteddouble'
    ];

    /**
     * The raw weighting of a value that is the only one.
     */
    private const FULL_RAW_WEIGHTING = 65535;

    private $result;

    /**
     * The properties of the data set the results were made from, or null
     * for an engine that does not give them.
     */
    private ?DataSetProperties $dataSetProperties;

    private ?string $echoIp;

    private ?string $echoIpv6;

    public function __construct($engine, $result, ?string $echoIp = null, ?string $echoIpv6 = null)
    {
        $this->result = $result;
        $this->dataSetProperties = $engine instanceof IpIntelligenceOnPremise
            ? $engine->getDataSetProperties()
            : null;
        $this->echoIp = $echoIp;
        $this->echoIpv6 = $echoIpv6;

        parent::__construct($engine);
    }

    /**
     * Release the native results, which keep the engine's data in memory
     * while they are held, even after the engine is closed or its data is
     * refreshed. Values already read are unaffected, and reading a property
     * afterwards throws an exception. Closing the FlowData closes its
     * results.
     */
    public function close(): void
    {
        $this->result = null;
    }

    /**
     * Get a property value, once the results are known to be open.
     * Checked here, because AspectData::get turns an exception from
     * getInternal into a missing property message.
     * @throws \Exception
     */
    public function get(string $key)
    {
        if ($this->result === null) {
            throw new \Exception(Messages::RESULTS_CLOSED);
        }

        return parent::get($key);
    }

    /**
     * Get a property as a list of weighted values, whether or not get()
     * gives it as one. The list is in the form get() gives a weighted
     * property in, and a property with one value has a list of one, with
     * the weighting the data file gives it. The ip and ipv6 properties, which
     * are not in the data file, have the full weighting.
     *
     * These are the engine's own values. A value another flow element has set
     * in place of one is only given by get().
     *
     * @param string $key The property's name, in any letter case
     * @return AspectPropertyValue The weighted values, or why there are none
     * @throws \Exception when the property is missing, as get() does, or
     * the results are closed
     */
    public function getWeighted(string $key)
    {
        if ($this->result === null) {
            throw new \Exception(Messages::RESULTS_CLOSED);
        }

        $name = strtolower($key);
        if ($name === 'ip' || $name === 'ipv6') {
            $value = $this->getInternal($name);

            return $value->hasValue
                ? new AspectPropertyValue(null, [[
                    Constants::WEIGHTED_VALUE_KEY => $value->value,
                    Constants::WEIGHTED_RAW_WEIGHTING_KEY => self::FULL_RAW_WEIGHTING
                ]])
                : $value;
        }

        try {
            $property = $this->findPropertyToRead($name);
            if ($property !== null) {
                return $this->read(
                    $property['name'],
                    self::WEIGHTED_TYPES[strtolower((string) $property['type'])] ?? 'weightedstring',
                    $this->flowElement->getPosition($name)
                );
            }
        } catch (\Exception $exception) {
            // As get() does, the reason is the missing property service's.
        }

        return $this->missingPropertyService->check($key, $this->flowElement);
    }

    /**
     * Whether the data set the results were made from has an available
     * property of this name. Looking one
     * up needs the engine, which close() releases, and isset must answer
     * rather than throw, so a closed engine has no property of any name.
     * Any other failure is a real one and is left to the caller, rather
     * than read as the engine having no property of that name.
     */
    public function __isset($key)
    {
        try {
            return $this->findProperty($key) !== null;
        } catch (\Exception $exception) {
            if ($exception->getMessage() !== Messages::ENGINE_CLOSED) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * The metadata of a property in the data set the results were made
     * from, or null when that data set has no property of that name.
     *
     * @return null|array<string, mixed>
     */
    private function findProperty(string $key): ?array
    {
        $kept = $this->dataSetProperties === null
            ? null
            : $this->dataSetProperties->getKept();

        return $kept === null
            ? $this->flowElement->findProperty($key)
            : $kept[strtolower($key)] ?? null;
    }

    /**
     * The metadata to read a value with. A name only the engine's present
     * data set has is read too, and the results give no value for it.
     *
     * @return null|array<string, mixed>
     */
    private function findPropertyToRead(string $key): ?array
    {
        return $this->findProperty($key) ?? $this->flowElement->findProperty($key);
    }

    public function getInternal($key)
    {
        $key = strtolower($key);

        // Special echo properties - the IP address supplied as evidence is
        // echoed back in the results (ip-intelligence-dotnet parity).
        if ($key === 'ip') {
            return $this->echoIp !== null
                ? new AspectPropertyValue(null, $this->echoIp)
                : new AspectPropertyValue('IPv4 was not supplied as evidence.');
        }

        if ($key === 'ipv6') {
            return $this->echoIpv6 !== null
                ? new AspectPropertyValue(null, $this->echoIpv6)
                : new AspectPropertyValue('IPv6 was not supplied as evidence.');
        }

        $property = $this->findPropertyToRead($key);
        if ($property === null) {
            return null;
        }

        $name = $property['name'];
        $type = strtolower((string) $property['type']);

        // Every value is read at the property's position in the names the
        // engine was built with, which a data refresh does not change.
        $position = $this->flowElement->getPosition($key);

        // Mcc is weighted even though its metadata type is "string"
        // (ip-intelligence-dotnet parity).
        if ($type === 'string' && strtolower($name) === 'mcc') {
            $type = 'weightedstring';
        }

        return $this->read($name, $type, $position);
    }

    /**
     * Read a value from the native results.
     *
     * @param string $name The property's name
     * @param string $type The type to read it as, in lower case
     * @param int $position The property's position in the names the engine
     * was built with
     */
    private function read(string $name, string $type, int $position): AspectPropertyValue
    {
        switch ($type) {
            case 'weightedstring':
            case 'weightedwkbr':
            case 'weightedwkb':
                return $this->weightedListToValue($this->result->getValuesAsWeightedStringList($position));
            case 'weightedint':
                return $this->weightedListToValue($this->result->getValuesAsWeightedIntegerList($position));
            case 'weighteddouble':
            case 'weightedsingle':
                return $this->weightedListToValue(
                    $this->result->getValuesAsWeightedDoubleList($position),
                    self::isAngle($name)
                );
            case 'weightedbool':
                return $this->weightedListToValue($this->result->getValuesAsWeightedBoolList($position));
            case 'wkb':
            case 'wkbr':
            case 'ipaddress':
            case 'string':
            case 'javascript':
                // WKB geometry (e.g. Areas) and IP address properties are
                // exposed via their string form, matching the .NET binding.
                return $this->singleValue($this->result->getValueAsString($position));
            case 'int':
                return $this->singleValue($this->result->getValueAsInteger($position));
            case 'double':
            case 'single':
                return $this->singleValue(
                    $this->result->getValueAsDouble($position),
                    self::isAngle($name)
                );
            case 'bool':
                return $this->singleValue($this->result->getValueAsBool($position));
            case 'string[]':
                $value = $this->result->getValues($position);
                if ($value->hasValue()) {
                    return new AspectPropertyValue(null, SwigHelpers::vectorToArray($value->getValue()));
                }

                return new AspectPropertyValue($value->getNoValueMessage());
            default:
                return $this->singleValue($this->result->getValueAsString($position));
        }
    }

    /**
     * Convert a SWIG wrapped Value to an AspectPropertyValue.
     *
     * @param object $value SWIG Value wrapper with hasValue()/getValue()
     * @param bool $angle Whether the value is an Azimuth or a Declination
     */
    private function singleValue($value, bool $angle = false): AspectPropertyValue
    {
        if ($value->hasValue()) {
            return new AspectPropertyValue(null, self::number($value->getValue(), $angle));
        }

        return new AspectPropertyValue($value->getNoValueMessage());
    }

    /**
     * Whether the property's values are converted from an Azimuth or a
     * Declination.
     */
    private static function isAngle(string $name): bool
    {
        return in_array(strtolower($name), self::ANGLE_PROPERTIES, true);
    }

    /**
     * An angle to 3 decimal places, as the value types section of the
     * Pipeline specification requires, rounding a half away from zero as
     * the native code does when it writes the text. Any other value is
     * returned as it is.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function number($value, bool $angle)
    {
        return $angle && is_float($value)
            ? round($value, self::ANGLE_DECIMAL_PLACES)
            : $value;
    }

    /**
     * Convert a SWIG wrapped weighted value list to a list of
     * ['value' => ..., 'rawweighting' => ...] arrays wrapped in an
     * AspectPropertyValue.
     *
     * @param object $value SWIG Value wrapper holding a weighted value list
     * @param bool $angle Whether the values are an Azimuth or a Declination
     */
    private function weightedListToValue($value, bool $angle = false): AspectPropertyValue
    {
        if (!$value->hasValue()) {
            return new AspectPropertyValue($value->getNoValueMessage());
        }

        $items = [];
        $list = $value->getValue();
        for ($i = 0; $i < $list->size(); ++$i) {
            $weighted = $list->get($i);
            $items[] = [
                Constants::WEIGHTED_VALUE_KEY => self::number($weighted->getValue(), $angle),
                Constants::WEIGHTED_RAW_WEIGHTING_KEY => self::rawWeighting($weighted),
            ];
        }

        return new AspectPropertyValue(null, $items);
    }

    /**
     * The 0-65535 raw weighting.
     *
     * The fallback covers a wrapper generated before getShortRawWeight()
     * existed: getWeight() is normalised against 65535^2, not 65535, so
     * scaling by 65535 is what recovers the ushort.
     *
     * @param object $weighted SWIG WeightedValue*Swig wrapper
     */
    private static function rawWeighting($weighted): int
    {
        if (method_exists($weighted, 'getShortRawWeight')) {
            return (int) $weighted->getShortRawWeight();
        }

        return (int) round($weighted->getWeight() * 65535);
    }
}
