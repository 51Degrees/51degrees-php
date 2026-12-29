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

namespace fiftyone\pipeline\engines;

use fiftyone\pipeline\core\ElementData;
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;

/**
 * An engine is an extension of the Pipeline Core flowElement class
 * It allows for a cache, restricted properties and meaningful errors when
 * a property isn't available via the aspect data missingPropertyService.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/conceptual-overview.md#aspect-engine
 */
class Engine extends FlowElement
{
    /**
     * The message of the error an Engine throws where its cache would give
     * more than one FlowData the same ElementData, and another FlowElement
     * writes that data.
     */
    public const CACHE_SHARES_WRITTEN_DATA = "The results cache of the engine under key '%s' cannot be used, because its results are not copied for each request and another element writes them. Remove the cache, or give the results a class that can be copied.";

    /**
     * @var array<string>
     */
    public array $restrictedProperties;
    private ?DataKeyedCache $cache = null;
    private string $dataSourceTier = 'Unknown';

    /**
     * Get the tier to which the current data source belongs. For 51Degrees this
     * will usually be one of: Lite Premium Enterprise.
     */
    public function getDataSourceTier(): string
    {
        return $this->dataSourceTier;
    }

    /**
     * The metadata of a property the data source has and this engine was not
     * configured with, or null for any other name. An engine whose
     * getProperties() leaves such a property out overrides this, so that the
     * missing property service can give the reason. It is in the form
     * getProperties() uses, with 'available' false.
     *
     * @return null|array<string, mixed>
     * @throws \Exception the engine reads the metadata, and is closed
     */
    public function getExcludedProperty(string $propertyName): ?array
    {
        return null;
    }

    /**
     * Add a cache to an engine.
     *
     * The cache gives each FlowData its own copy of a result. Where a
     * result comes back as it is rather than a copy and another
     * FlowElement writes the engine's ElementData, the engine refuses the
     * cache each time it would use it. Whether a result is copied depends
     * on its class, which is known only once a result is made, so PHP makes
     * that check when the cache is used, rather than when the Pipeline is
     * built or the cache is set.
     *
     * @param \fiftyone\pipeline\engines\DataKeyedCache $cache Cache implementation with get and set methods
     */
    public function setCache(DataKeyedCache $cache): void
    {
        $this->cache = $cache;
    }

    /**
     * Whether the Engine has a results cache.
     */
    public function hasResultsCache(): bool
    {
        return $this->cache !== null;
    }

    /**
     * Add a subset of properties.
     *
     * @param array<string> $propertiesList Array of properties to include
     */
    public function setRestrictedProperties(array $propertiesList): void
    {
        $this->restrictedProperties = $propertiesList;
    }

    /**
     * A method to check if a flowData's evidence is in the cache.
     *
     * Each FlowData is given its own copy of the cached ElementData, so a
     * value code sets on it after processing stays with that FlowData and
     * never reaches the cache or another FlowData.
     *
     * @param \fiftyone\pipeline\core\FlowData $flowData
     * @throws \Exception the cached ElementData would be given to this
     *   FlowData as it is, and another FlowElement writes it
     */
    public function inCache(FlowData $flowData): bool
    {
        $keys = self::cacheKey($this->cacheEvidence($flowData));

        $cached = $this->cache->get($keys);

        if ($cached && !$this->holdsValueForOneRequest($cached)) {
            $copy = self::copyOf($cached);
            if ($copy === $cached) {
                $this->refuseSharedWrite($flowData);
            }
            $flowData->setElementData($copy);

            return true;
        }

        return false;
    }

    /**
     * Engine's core process function.
     * Calls specific overridden processInternal methods but wraps it in a cache check
     * and a cache put.
     *
     * @throws \Exception the cache would give more than one FlowData the
     *   same ElementData, and another FlowElement writes it
     */
    public function process(FlowData $flowData): void
    {
        if ($this->cache) {
            if ($this->inCache($flowData)) {
                return;
            }
        }

        $this->processInternal($flowData);

        if ($this->cache) {
            $keys = self::cacheKey($this->cacheEvidence($flowData));

            $data = $flowData->get($this->dataKey);

            // The cache keeps a copy, so a value code sets on this
            // FlowData's ElementData after processing is not cached.
            if (!$this->holdsValueForOneRequest($data)) {
                $copy = self::copyOf($data);
                if ($copy === $data) {
                    $this->refuseSharedWrite($flowData);
                }
                $this->cache->set($keys, $copy);
            }
        }
    }

    /**
     * Refuses to use the cache for ElementData that copyOf gave back as it
     * is, rather than a copy, where another FlowElement of the Pipeline
     * processing the FlowData writes it. That is ElementData PHP cannot
     * copy, whose class has a destructor, or whose __clone throws. Thread
     * safety lets the FlowElements that share an instance write it, so a
     * cache that gave two requests the same instance would carry one
     * request's write to the other. A copy keeps each write with its own
     * request, so copied data is cached as before.
     *
     * The check reads the Pipeline's FlowElements and the keys they write
     * each time the cache is used, so a cache set, or a key changed, after
     * the Pipeline was built is checked in the same way.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/caching.md#data-lifetime-and-concurrency-issues
     * @throws \Exception where the cache is refused
     */
    private function refuseSharedWrite(FlowData $flowData): void
    {
        foreach ($flowData->pipeline->flowElements as $flowElement) {
            if ($flowElement === $this) {
                continue;
            }

            foreach (array_merge([$flowElement->dataKey], $flowElement->getSharedDataKeys()) as $key) {
                if (strcasecmp((string) $key, $this->dataKey) === 0) {
                    throw new \Exception(sprintf(self::CACHE_SHARES_WRITTEN_DATA, $this->dataKey));
                }
            }
        }
    }

    /**
     * A copy of the ElementData for the cache or for one FlowData, so a
     * value code sets on one copy after processing stays with that copy.
     * Each object its values hold, at any depth of their arrays, is copied
     * too, an ElementData such as a profile in a list in the same way.
     * An object, data included, is shared between the copies rather than
     * copied when PHP cannot copy it, when its class has a destructor,
     * which may free what the copies would share, or when its __clone
     * throws. So is any object held inside another object, such as an
     * AspectPropertyValue's value. An object held in more than one place,
     * or by itself, has one copy, held in each place.
     *
     * The copy is made here, not by a method of ElementData, so a subclass
     * with its own __clone, or a constructor that does not call its
     * parent's, loads and works unchanged.
     *
     * @param array<int, object> $copies the copy already made of each
     *   object, by the object's id
     */
    private static function copyOf(
        ElementData $data,
        array &$copies = []
    ): ElementData {
        $id = spl_object_id($data);
        if (array_key_exists($id, $copies)) {
            return $copies[$id];
        }
        $copies[$id] = $data;
        if (!self::copiable($data)) {
            return $data;
        }
        try {
            $copy = clone $data;
        } catch (\Throwable $exception) {
            // Shared, as the class does not allow a copy.
            return $data;
        }
        $copies[$id] = $copy;
        $copyValues = static function (array $values) use (&$copies): array {
            return self::copyValues($values, $copies);
        };
        $holders = [
            ElementData::class => 'properties',
            ElementDataDictionary::class => 'contents',
            AspectDataDictionary::class => 'contents',
        ];
        foreach ($holders as $class => $name) {
            if ($copy instanceof $class) {
                \Closure::bind(
                    function () use ($name, $copyValues): void {
                        if (isset($this->$name) && is_array($this->$name)) {
                            $this->$name = $copyValues($this->$name);
                        }
                    },
                    $copy,
                    $class
                )();
            }
        }

        return $copy;
    }

    /**
     * The values given, with each object they hold, in an array at any
     * depth, replaced by a copy where {@see Engine::copyOf()} says so.
     *
     * @param array<mixed> $values
     * @param array<int, object> $copies as for {@see Engine::copyOf()}
     * @return array<mixed>
     */
    private static function copyValues(array $values, array &$copies): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::copyValues($value, $copies);
            } elseif ($value instanceof ElementData) {
                $values[$key] = self::copyOf($value, $copies);
            } elseif (is_object($value)) {
                $id = spl_object_id($value);
                if (!array_key_exists($id, $copies)) {
                    $copies[$id] = $value;
                    if (self::copiable($value)) {
                        try {
                            $copies[$id] = clone $value;
                        } catch (\Throwable $exception) {
                            // Shared, as the class does not allow a copy.
                        }
                    }
                }
                $values[$key] = $copies[$id];
            }
        }

        return $values;
    }

    /**
     * Whether PHP can copy the object, remembered for each class.
     */
    private static function cloneable(object $value): bool
    {
        static $byClass = [];
        $class = get_class($value);
        if (!array_key_exists($class, $byClass)) {
            $byClass[$class] = (new \ReflectionClass($class))->isCloneable();
        }

        return $byClass[$class];
    }

    /**
     * Whether an object is copied, being one PHP can copy that has no
     * destructor, remembered for each class.
     */
    private static function copiable(object $value): bool
    {
        static $byClass = [];
        $class = get_class($value);
        if (!array_key_exists($class, $byClass)) {
            $byClass[$class] = self::cloneable($value) &&
                !method_exists($value, '__destruct');
        }

        return $byClass[$class];
    }

    /**
     * The Evidence a result is cached by, being what the Engine accepts. An
     * engine that leaves some of it out of its processing overrides this.
     *
     * @return array<string, mixed>
     */
    protected function cacheEvidence(FlowData $flowData): array
    {
        return $this->filterEvidence($flowData);
    }

    /**
     * The key a result is cached under, being the Evidence cacheEvidence
     * gives with each key in lower case and the keys sorted. The same
     * Evidence then gives the same key whatever order it was set in and
     * whatever letters its keys were given in. Values keep their letters.
     *
     * @param array<string, int|string> $evidence
     * @return array<string, int|string>
     */
    private static function cacheKey(array $evidence): array
    {
        $key = [];
        foreach ($evidence as $name => $value) {
            $key[strtolower((string) $name)] = $value;
        }
        ksort($key, SORT_STRING);

        return $key;
    }

    /**
     * Whether a result holds a value created for the one request that asked
     * for it, such as a 51Did. A cache neither stores nor serves such a
     * result. An engine whose results can hold one overrides this.
     */
    protected function holdsValueForOneRequest(ElementData $data): bool
    {
        return false;
    }
}
