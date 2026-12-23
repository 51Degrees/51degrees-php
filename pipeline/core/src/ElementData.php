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
 * Stores information created by a FlowElement based on FlowData.
 * Stored in FlowData.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/conceptual-overview.md#element-data
 */
class ElementData
{
    /**
     * The types the typed getters read, as their messages name them.
     */
    private const AS_STRING = 'a string';
    private const AS_FLOAT = 'a float';
    private const AS_INTEGER = 'an integer';

    public FlowElement $flowElement;

    /**
     * Whether the FlowElements that write the data have finished
     * processing, after which a write through the data logs a warning.
     */
    private bool $writesFinished = false;

    /**
     * The properties set through the data by name. They are kept here, not
     * as properties of the object, so that every write, the first or a
     * later one, goes through __set.
     *
     * @var array<string, mixed>
     */
    private array $properties = [];

    /**
     * The values a FlowElement that shares the data set by Property name,
     * through FlowData::setValue, by the name in lower case. Each is read
     * in place of the value the data holds.
     *
     * @var array<string, array{0: string, 1: mixed}>
     */
    private array $setValues = [];

    public function __construct(FlowElement $flowElement)
    {
        $this->flowElement = $flowElement;
    }

    /**
     * A property set through the data, or else the value of that name.
     *
     * @return mixed
     */
    public function __get(string $key)
    {
        if (array_key_exists($key, $this->properties)) {
            return $this->properties[$key];
        }

        return $this->get($key);
    }

    /**
     * Sets a property through the data. ElementData is written only by the
     * FlowElement that provides it, or the FlowElements that share it,
     * while they process.
     *
     * The magic methods declare no return type and no type beyond string
     * for the name, so a subclass with magic methods of its own, typed or
     * untyped, still loads.
     *
     * @param string $key
     * @param mixed $value
     * @return void
     */
    public function __set(string $key, $value)
    {
        $this->checkWritesNotFinished($key);
        $this->properties[$key] = $value;
    }

    /**
     * Whether a property was set through the data.
     *
     * @param string $key
     * @return bool
     */
    public function __isset(string $key)
    {
        return isset($this->properties[$key]);
    }

    /**
     * Removes a property set through the data, which is a write.
     *
     * @param string $key
     * @return void
     */
    public function __unset(string $key)
    {
        $this->checkWritesNotFinished($key);
        unset($this->properties[$key]);
    }

    /**
     * Logs a warning, once for each element and name, when the FlowElements
     * that write the data have finished. The write still takes effect, so
     * code that sets a value on finished data, such as a subclass that
     * keeps a value it works out when it is first read, keeps working.
     * Every method that writes the data calls this first.
     *
     * The Pipeline specification's thread-safety.md says such a write MUST
     * fail. PHP keeps it, with the warning, so that code written for
     * earlier releases keeps working. An Engine gives each FlowData its own
     * copy of a cached result, so the write never reaches another FlowData.
     *
     * @param string $key the name being written, for the message
     */
    protected function checkWritesNotFinished(string $key): void
    {
        if ($this->writesFinished) {
            $this->warnOnce('write', $key, sprintf(
                Messages::ELEMENT_DATA_FINISHED,
                $key,
                $this->flowElement->dataKey
            ));
        }
    }

    /**
     * Logs a warning to each Pipeline of the FlowElement, once in the life
     * of each Pipeline for each class of data, element, kind of warning
     * and name.
     *
     * @param string $kind the kind of warning, such as write
     * @param string $key the name the warning is about
     */
    private function warnOnce(string $kind, string $key, string $message): void
    {
        $about = implode(' ', [
            $kind,
            static::class,
            $this->flowElement->dataKey,
            $key,
        ]);
        foreach ($this->flowElement->pipelines as $pipeline) {
            $pipeline->logOnce('warning', $about, $message);
        }
    }

    /**
     * Records whether the FlowElements that write the data have finished.
     * The FlowData calls this as each FlowElement starts and finishes.
     *
     * @internal Only the FlowData calls this. Calling it from anywhere else
     * can open finished data for writing again.
     */
    public function setWritesFinished(bool $finished): void
    {
        $this->writesFinished = $finished;
    }

    /**
     * Get a value from the ElementData contents
     * This calls the ElementData class' (often overridden) getInternal method.
     *
     * @param string $key Property name
     * @return mixed
     */
    public function get(string $key)
    {
        if ($this->hasSetValue($key)) {
            return $this->setValueOf($key);
        }

        return $this->getInternal($key);
    }

    /**
     * Sets a named Property to a value, which every read of the Property
     * gives from then on in place of the value the data held. A FlowElement
     * that shares the data calls this through FlowData::setValue, which
     * checks that it may.
     *
     * @param mixed $value
     * @return bool true, as the data takes the value
     */
    public function setPropertyValue(string $name, $value): bool
    {
        $this->checkWritesNotFinished($name);
        $this->setValues[strtolower($name)] = [$name, $value];

        return true;
    }

    /**
     * Whether a value was set for the Property, matched without regard to
     * case.
     */
    protected function hasSetValue(string $name): bool
    {
        return $this->setValues !== [] &&
            array_key_exists(strtolower($name), $this->setValues);
    }

    /**
     * The value set for the Property, or null where none was.
     *
     * @return mixed
     */
    protected function setValueOf(string $name)
    {
        return $this->setValues[strtolower($name)][1] ?? null;
    }

    /**
     * The contents with each value that was set in place of the one held
     * under the same name, matched without regard to case, and each other
     * value that was set added under its name in lower case.
     *
     * @param array<string, mixed> $contents
     * @return array<string, mixed>
     */
    protected function withSetValues(array $contents): array
    {
        foreach ($this->setValues as $lower => [, $value]) {
            $replaced = false;
            foreach (array_keys($contents) as $name) {
                if (strcasecmp((string) $name, $lower) === 0) {
                    $contents[$name] = $value;
                    $replaced = true;
                }
            }
            if (!$replaced) {
                $contents[$lower] = $value;
            }
        }

        return $contents;
    }

    /**
     * Get the values contained in the ElementData instance as a dictionary
     * of keys and values.
     *
     * @return array<string, mixed>
     */
    public function asDictionary(): array
    {
        return [];
    }

    /**
     * The value of a Property as a string. For an AspectPropertyValue it is
     * the value held.
     *
     * A Property that is not there reads as the type's empty value, and a
     * value that is not a single value, such as a list, reads as earlier
     * releases read it, each with a warning logged once for each name.
     *
     * @throws \Exception when the Property has no value, in which case the
     *   message is the reason, or is an object with no text
     */
    public function getAsString(string $key): string
    {
        return strval($this->singleValue($key, self::AS_STRING));
    }

    /**
     * The value of a Property as a float. For an AspectPropertyValue it is
     * the value held.
     *
     * A Property that is not there reads as the type's empty value, and a
     * value that is not a single value, such as a list, reads as earlier
     * releases read it, each with a warning logged once for each name.
     *
     * @throws \Exception when the Property has no value, in which case the
     *   message is the reason
     */
    public function getAsFloat(string $key): float
    {
        return floatval($this->singleValue($key, self::AS_FLOAT));
    }

    /**
     * The value of a Property as an int. For an AspectPropertyValue it is
     * the value held.
     *
     * A Property that is not there reads as the type's empty value, and a
     * value that is not a single value, such as a list, reads as earlier
     * releases read it, each with a warning logged once for each name.
     *
     * @throws \Exception when the Property has no value, in which case the
     *   message is the reason
     */
    public function getAsInteger(string $key): int
    {
        return intval($this->singleValue($key, self::AS_INTEGER));
    }

    /**
     * The single value of a Property, from inside an AspectPropertyValue
     * where it is one, for the typed getters to convert. A Property that is
     * not there gives null, with a warning logged once for each name.
     *
     * @param string $type The type asked for, one of the AS_ constants
     * @return null|bool|float|int|string
     * @throws \Exception when the Property has no value, or is an object
     *   with no text read as a string
     */
    private function singleValue(string $key, string $type)
    {
        $value = $this->get($key);
        if ($value === null) {
            $this->warnOnce('read', $key, sprintf(
                Messages::PROPERTY_NOT_FOUND_READ_EMPTY,
                $key,
                $this->flowElement->dataKey
            ));

            return null;
        }

        if ($value instanceof AspectPropertyValue) {
            $value = $value->value;
        }

        if (!is_scalar($value)) {
            return $this->valueReadAsBefore($key, $type, $value);
        }

        return $value;
    }

    /**
     * What earlier releases' typed getters gave for a value that is not a
     * single value, with a warning logged once for each name. As a string a
     * list is "Array" and an object is its text. As a number a list is 1,
     * or 0 when it is empty, and an object is 1.
     *
     * @param string $type The type asked for, one of the AS_ constants
     * @param mixed $value A list or an object
     * @return int|string
     * @throws \Exception when an object with no text is read as a string,
     *   which earlier releases could not read either
     */
    private function valueReadAsBefore(string $key, string $type, $value)
    {
        $asString = $type === self::AS_STRING;
        if ($asString &&
            is_object($value) &&
            !method_exists($value, '__toString')) {
            throw new \Exception(sprintf(Messages::PROPERTY_NOT_SCALAR, $key, $type));
        }

        $this->warnOnce('read as before', $key, sprintf(
            Messages::PROPERTY_NOT_SCALAR_READ_AS_BEFORE,
            $key,
            $type
        ));

        if ($asString) {
            return is_array($value) ? 'Array' : (string) $value;
        }

        return is_array($value) && count($value) === 0 ? 0 : 1;
    }

    /**
     * Called by the get() method
     * Returns the requested property from the data.
     *
     * @param string $key Property name
     * @return mixed
     */
    protected function getInternal(string $key)
    {
        return;
    }
}
