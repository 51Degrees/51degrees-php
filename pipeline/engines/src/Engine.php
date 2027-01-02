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

namespace fiftyone\pipeline\engines;

use fiftyone\pipeline\core\ElementData;
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Pipeline;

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
     * @var array<string>
     */
    public array $restrictedProperties;
    private ?DataKeyedCache $cache = null;
    private string $dataSourceTier = 'Unknown';

    /**
     * How many engines are giving a result to a cache now, which may serialize
     * what the result holds. {@see Engine::isWritingToCache()}
     */
    private static int $cacheWrites = 0;

    /**
     * Whether an engine is giving a result to its cache now. An engine that
     * has settings of its own leaves them out of what is serialized then.
     */
    protected static function isWritingToCache(): bool
    {
        return self::$cacheWrites > 0;
    }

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
     * @param \fiftyone\pipeline\engines\DataKeyedCache $cache Cache implementation with get and set methods
     */
    public function setCache(DataKeyedCache $cache): void
    {
        $this->cache = $cache;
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
     */
    public function inCache(FlowData $flowData): bool
    {
        $keys = $this->resultKey($flowData);

        $cached = $this->cache->get($keys);

        if (!$cached) {
            return false;
        }
        $data = $this->copyWith($cached, $this);
        // A result that could not be copied is used as it is.
        if (($data !== $cached && $this->namesAnotherEngine($cached))
            || $this->holdsValueForOneRequest($data)
        ) {
            return false;
        }
        $flowData->setElementData($data);

        return true;
    }

    /**
     * Engine's core process function.
     * Calls specific overridden processInternal methods but wraps it in a cache check
     * and a cache put.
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
            $keys = $this->resultKey($flowData);

            $data = $flowData->get($this->dataKey);

            // The cache keeps a copy, so a value code sets on this
            // FlowData's ElementData after processing is not cached.
            if (!$this->holdsValueForOneRequest($data)) {
                $copy = $this->copyWith($data, $this->plainEngine());
                ++self::$cacheWrites;
                try {
                    $this->cache->set($keys, $copy);
                } finally {
                    --self::$cacheWrites;
                }
            }
        }
    }

    /**
     * A copy of the ElementData as {@see Engine::copyOf()} makes it, with
     * the engine given in place of this one. A cache keeps the values of a
     * result and not the engine, so the copy it is given names a plain
     * Engine that has only the Data Key, and the copy a FlowData gets from
     * it names the engine that reads the cache. An ElementData the values
     * hold follows the same rule, and one of another engine keeps its own.
     */
    private function copyWith(ElementData $data, Engine $engine): ElementData
    {
        $copies = [];
        $result = self::copyOf($data, $copies);
        foreach ($copies as $id => $copy) {
            // An object that is shared, not copied, is left as it is.
            if ($copy instanceof ElementData && spl_object_id($copy) !== $id
                && ($copy === $result || (isset($copy->flowElement)
                    && ($copy->flowElement === $this || self::isPlain($copy->flowElement))))
            ) {
                $copy->flowElement = $engine;
            }
        }

        return $result;
    }

    /**
     * The engine a result in a cache names, being an Engine of no subclass
     * with this one's Data Key. Every version of this package can read it.
     */
    private function plainEngine(): Engine
    {
        $plain = new Engine();
        $plain->dataKey = $this->dataKey;

        return $plain;
    }

    private static function isPlain(FlowElement $element): bool
    {
        return get_class($element) === Engine::class;
    }

    /**
     * Whether a cached result names an engine other than this one and the
     * one plainEngine gives. It is then made again.
     */
    private function namesAnotherEngine(ElementData $cached): bool
    {
        return isset($cached->flowElement)
            && $cached->flowElement instanceof Engine
            && $cached->flowElement !== $this && !self::isPlain($cached->flowElement);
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
     * The key of this FlowData's result. Where another FlowElement in the
     * Pipeline has the Engine's Data Key, the key has the Evidence of every
     * FlowElement up to that one, not only the Engine's, and names them. The
     * same Engine in a Pipeline of other FlowElements then has other keys.
     *
     * "The cache key MUST include the Evidence keys of all the Flow Elements
     * whose output is in the cache."
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/caching.md
     *
     * @return array<string, int|string>
     */
    private function resultKey(FlowData $flowData): array
    {
        $evidence = $this->cacheEvidence($flowData);
        $elements = $this->elementsInResult($flowData->pipeline);
        if ($elements === []) {
            return self::cacheKey($evidence);
        }

        foreach ($flowData->evidence->getAll() as $name => $value) {
            if (self::isAcceptedByAny($elements, (string) $name)) {
                $evidence[$name] = $value;
            }
        }
        $key = self::cacheKey($evidence);
        // Text, like the Evidence values, under a name no Evidence has.
        $key[''] = implode(',', array_map(
            static fn (FlowElement $element): string => get_class($element) . ':' . strtolower($element->dataKey),
            $elements
        ));

        return $key;
    }

    /**
     * The other FlowElements with a part in this Engine's result, being all
     * those up to the last one with its Data Key. A FlowElement doesn't say
     * which others it works from, so the ones before it are all taken in.
     *
     * @return array<FlowElement> empty where no other FlowElement has the key
     */
    private function elementsInResult(Pipeline $pipeline): array
    {
        $others = [];
        $count = 0;
        foreach ($pipeline->flowElements as $element) {
            if ($element === $this) {
                continue;
            }
            $others[] = $element;
            if (strcasecmp($element->dataKey, $this->dataKey) === 0) {
                $count = count($others);
            }
        }

        return array_slice($others, 0, $count);
    }

    /**
     * Whether any of the FlowElements accepts the Evidence key. One that
     * can't say, such as a Cloud Request Engine that hasn't reached the cloud
     * service, may use any key.
     *
     * @param array<FlowElement> $elements
     */
    private static function isAcceptedByAny(array $elements, string $name): bool
    {
        foreach ($elements as $element) {
            try {
                if ($element->filterEvidenceKey($name)) {
                    return true;
                }
            } catch (\Throwable $e) {
                return true;
            }
        }

        return false;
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
