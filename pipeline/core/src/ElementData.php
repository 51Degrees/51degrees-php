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
        return $this->getInternal($key);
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
     * A Property that is not there reads as the type's empty value, with a
     * warning logged once for each name.
     *
     * @throws \Exception when the Property has no value, in which case the
     *   message is the reason, or is not a single value
     */
    public function getAsString(string $key): string
    {
        return strval($this->singleValue($key, 'a string'));
    }

    /**
     * The value of a Property as a float. For an AspectPropertyValue it is
     * the value held.
     *
     * A Property that is not there reads as the type's empty value, with a
     * warning logged once for each name.
     *
     * @throws \Exception when the Property has no value, in which case the
     *   message is the reason, or is not a single value
     */
    public function getAsFloat(string $key): float
    {
        return floatval($this->singleValue($key, 'a float'));
    }

    /**
     * The value of a Property as an int. For an AspectPropertyValue it is
     * the value held.
     *
     * A Property that is not there reads as the type's empty value, with a
     * warning logged once for each name.
     *
     * @throws \Exception when the Property has no value, in which case the
     *   message is the reason, or is not a single value
     */
    public function getAsInteger(string $key): int
    {
        return intval($this->singleValue($key, 'an integer'));
    }

    /**
     * The single value of a Property, from inside an AspectPropertyValue
     * where it is one, for the typed getters to convert. A Property that is
     * not there gives null, with a warning logged once for each name.
     *
     * @param string $type The type asked for, for the message
     * @return null|bool|float|int|string
     * @throws \Exception when the Property has no value or is not a single
     *   value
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
            throw new \Exception(sprintf(Messages::PROPERTY_NOT_SCALAR, $key, $type));
        }

        return $value;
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
