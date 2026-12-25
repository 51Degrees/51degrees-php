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

namespace fiftyone\pipeline\engines\tests;

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\engines\AspectDataDictionary;
use fiftyone\pipeline\engines\DataKeyedCache;
use fiftyone\pipeline\engines\Engine;
use PHPUnit\Framework\TestCase;

/**
 * A cache held in memory, which keeps each result under the JSON of the
 * key it is given.
 */
class MemoryKeyedCache extends DataKeyedCache
{
    /** @var array<string, mixed> */
    private array $entries = [];

    public function get($cacheKey)
    {
        return $this->entries[json_encode($cacheKey)] ?? null;
    }

    public function set($cacheKey, $value): void
    {
        $this->entries[json_encode($cacheKey)] = $value;
    }
}

/**
 * An Engine that accepts two User-Agent keys and counts how many times it
 * processes a FlowData, so that a result served from the cache shows as a
 * count that did not move. Its results also hold a value, and a list of
 * values, as AspectPropertyValue objects.
 */
class CountingEngine extends Engine
{
    public string $dataKey = 'counting';

    public array $properties = [
        'count' => ['type' => 'int'],
        'aspect' => ['type' => 'string'],
        'aspects' => ['type' => 'array'],
    ];

    public int $processed = 0;

    public function getEvidenceKeyFilter(): EvidenceKeyFilter
    {
        return new BasicListEvidenceKeyFilter(
            ['header.user-agent', 'query.user-agent']
        );
    }

    public function processInternal(FlowData $flowData): void
    {
        ++$this->processed;
        $flowData->setElementData(new AspectDataDictionary(
            $this,
            [
                'count' => $this->processed,
                'aspect' => new AspectPropertyValue(null, 'original'),
                'aspects' => [new AspectPropertyValue(null, 'original')],
            ]
        ));
    }
}

/**
 * Data written in ways a copy must not break: a private __clone, a
 * copyObjects method of its own, and a constructor that does not call its
 * parent's.
 */
class PrivateCloneData extends ElementDataDictionary
{
    private function __clone()
    {
    }
}

class OwnCopyObjectsData extends ElementDataDictionary
{
    public function copyObjects(): string
    {
        return 'own';
    }
}

class NoParentConstructorData extends ElementDataDictionary
{
    /** @var array<string, mixed> */
    private array $own;

    public function __construct(FlowElement $flowElement, array $own)
    {
        $this->flowElement = $flowElement;
        $this->own = $own;
    }

    public function getInternal(string $key)
    {
        return $this->own[$key] ?? null;
    }
}

/** Data whose class has no destructor and whose __clone throws. */
class ThrowingCloneData extends ElementDataDictionary
{
    public function __clone()
    {
        throw new \RuntimeException('This data is not copied.');
    }
}

/** Data that frees what it holds when it is destroyed. */
class HandleData extends ElementDataDictionary
{
    /** @var resource */
    public $handle;

    public function __construct(FlowElement $flowElement, array $contents)
    {
        parent::__construct($flowElement, $contents);
        $this->handle = fopen('php://memory', 'r+');
    }

    public function __destruct()
    {
        fclose($this->handle);
    }
}

/** A value object that frees what it holds when it is destroyed. */
class HandleValue
{
    /** @var resource */
    public $handle;

    public function __construct()
    {
        $this->handle = fopen('php://memory', 'r+');
    }

    public function __destruct()
    {
        fclose($this->handle);
    }
}

/**
 * An Engine whose results are made by the function given, so a test can
 * give it any kind of data.
 */
class ShapedEngine extends Engine
{
    public string $dataKey = 'shaped';

    public array $properties = ['value' => ['type' => 'string']];

    public int $processed = 0;

    /** @var callable */
    private $make;

    public function __construct(callable $make)
    {
        parent::__construct();
        $this->make = $make;
        $this->setCache(new MemoryKeyedCache());
    }

    public function getEvidenceKeyFilter(): EvidenceKeyFilter
    {
        return new BasicListEvidenceKeyFilter(['header.user-agent']);
    }

    public function processInternal(FlowData $flowData): void
    {
        ++$this->processed;
        $flowData->setElementData(($this->make)($this));
    }
}

/**
 * An Engine with no cache of its own whose results have a destructor, so
 * a cache gives each FlowData the same result rather than a copy.
 */
class HandleEngine extends Engine
{
    public string $dataKey = 'handle';

    public array $properties = ['value' => ['type' => 'string']];

    public int $processed = 0;

    public function getEvidenceKeyFilter(): EvidenceKeyFilter
    {
        return new BasicListEvidenceKeyFilter(['header.user-agent']);
    }

    public function processInternal(FlowData $flowData): void
    {
        ++$this->processed;
        $flowData->setElementData(new HandleData($this, ['value' => 'original']));
    }
}

/**
 * A FlowElement that shares the data under the keys it is given, and
 * writes the property named into it when told to.
 */
class SharingElement extends FlowElement
{
    public string $dataKey = 'sharing';

    /** @var array<string> */
    public array $shares;

    public bool $write = false;

    public string $property = 'value';

    /**
     * @param array<string> $shares
     */
    public function __construct(array $shares)
    {
        parent::__construct();
        $this->shares = $shares;
    }

    public function getSharedDataKeys(): array
    {
        return $this->shares;
    }

    public function processInternal(FlowData $flowData): void
    {
        if ($this->write) {
            foreach ($this->shares as $key) {
                $flowData->setValue($key, $this->property, 'written');
            }
        }
    }
}

/**
 * The cache key an Engine builds from Evidence, as caching.md in the
 * Pipeline specification asks. It is the same whatever order the Evidence
 * was set in and whatever the letter case of its keys, and it differs when
 * a value differs in letter case. Each FlowData gets its own copy of a
 * cached result.
 */
class CacheKeyTests extends TestCase
{
    /**
     * Processes a FlowData with the Evidence given, in the order given, and
     * returns how many times the Engine has then processed one itself.
     *
     * @param array<string, string> $evidence
     */
    private static function process(CountingEngine $engine, array $evidence): int
    {
        $flowData = (new Pipeline([$engine], []))->createFlowData();
        try {
            foreach ($evidence as $key => $value) {
                $flowData->evidence->set($key, $value);
            }
            $flowData->process();

            return $engine->processed;
        } finally {
            $flowData->close();
        }
    }

    private static function engine(): CountingEngine
    {
        $engine = new CountingEngine();
        $engine->setCache(new MemoryKeyedCache());

        return $engine;
    }

    public function testEvidenceSetInAnotherOrderGivesTheSameCacheKey()
    {
        $engine = self::engine();

        self::process($engine, [
            'header.user-agent' => 'Agent A',
            'query.user-agent' => 'Agent B',
        ]);
        $processed = self::process($engine, [
            'query.user-agent' => 'Agent B',
            'header.user-agent' => 'Agent A',
        ]);

        $this->assertSame(1, $processed);
    }

    public function testKeysInOtherLettersGiveTheSameCacheKey()
    {
        $engine = self::engine();

        self::process($engine, ['query.user-agent' => 'abc']);
        $processed = self::process($engine, ['query.User-Agent' => 'abc']);

        $this->assertSame(1, $processed);
    }

    public function testValuesInOtherLettersGiveAnotherCacheKey()
    {
        $engine = self::engine();

        self::process($engine, ['query.user-agent' => 'abc']);
        $processed = self::process($engine, ['query.user-agent' => 'ABC']);

        $this->assertSame(2, $processed);
    }

    public function testTheSameEvidenceIsServedFromTheCache()
    {
        $engine = self::engine();

        self::process($engine, ['header.user-agent' => 'Agent A']);
        $processed = self::process($engine, ['header.user-agent' => 'Agent A']);

        $this->assertSame(1, $processed);
    }

    /**
     * A value code sets on a FlowData's result after processing stays with
     * that FlowData, whether the result was made for it or served to it from
     * the cache, so a later FlowData with the same Evidence never gets it.
     */
    public function testAValueSetAfterProcessingReachesNoOtherFlowData()
    {
        $engine = self::engine();
        $pipeline = new Pipeline([$engine], []);
        $evidence = ['header.user-agent' => 'Agent A'];

        $first = self::processed($pipeline, $evidence);
        $first->get('counting')->setByCaller = 'first';

        $second = self::processed($pipeline, $evidence);
        $secondData = $second->get('counting');
        $secondData->setByCaller = 'second';

        $third = self::processed($pipeline, $evidence);
        $thirdData = $third->get('counting');

        $this->assertSame(1, $engine->processed);
        $this->assertSame('first', $first->get('counting')->setByCaller);
        $this->assertSame('second', $secondData->setByCaller);
        $this->assertFalse(isset($thirdData->setByCaller));
        $this->assertSame(1, $thirdData->get('count'));

        foreach ([$first, $second, $third] as $flowData) {
            $flowData->close();
        }
    }

    /**
     * A value code changes inside a FlowData's result after processing, such
     * as the value of an AspectPropertyValue, alone or in a list, stays with
     * that FlowData too.
     */
    public function testAValueChangedInsideAResultReachesNoOtherFlowData()
    {
        $engine = self::engine();
        $pipeline = new Pipeline([$engine], []);
        $evidence = ['header.user-agent' => 'Agent A'];

        $first = self::processed($pipeline, $evidence);
        $first->get('counting')->get('aspect')->value = 'first';
        $first->get('counting')->get('aspects')[0]->value = 'first';

        $second = self::processed($pipeline, $evidence);
        $second->get('counting')->get('aspect')->hasValue = false;

        $third = self::processed($pipeline, $evidence);
        $thirdData = $third->get('counting');

        $this->assertSame(1, $engine->processed);
        $this->assertSame('first', $first->get('counting')->get('aspect')->value);
        $this->assertFalse($second->get('counting')->get('aspect')->hasValue);
        $this->assertSame('original', $thirdData->get('aspect')->value);
        $this->assertSame('original', $thirdData->get('aspects')[0]->value);

        foreach ([$first, $second, $third] as $flowData) {
            $flowData->close();
        }
    }

    /**
     * Data of a class with a private __clone, a copyObjects method of its
     * own or a constructor that does not call its parent's loads and is
     * served from the cache.
     */
    public function testDataWrittenForEarlierReleasesIsServedFromTheCache()
    {
        $makers = [
            static fn (Engine $engine) => new PrivateCloneData(
                $engine,
                ['value' => new AspectPropertyValue(null, 'original')]
            ),
            static fn (Engine $engine) => new OwnCopyObjectsData(
                $engine,
                ['value' => new AspectPropertyValue(null, 'original')]
            ),
            static fn (Engine $engine) => new NoParentConstructorData(
                $engine,
                ['value' => new AspectPropertyValue(null, 'original')]
            ),
        ];
        foreach ($makers as $make) {
            $engine = new ShapedEngine($make);
            $pipeline = new Pipeline([$engine], []);
            $evidence = ['header.user-agent' => 'Agent A'];
            $first = self::processed($pipeline, $evidence);
            $second = self::processed($pipeline, $evidence);

            $this->assertSame(1, $engine->processed);
            $this->assertSame(
                'original',
                $second->get('shaped')->get('value')->value
            );
            $first->close();
            $second->close();
        }
    }

    /**
     * Data whose class has a destructor is shared between FlowData, not
     * copied, so its destructor runs once and does not free what another
     * FlowData or the cached result still holds.
     */
    public function testDataWithADestructorIsShared()
    {
        $engine = new ShapedEngine(static fn (Engine $engine) =>
            new HandleData($engine, ['value' => 'original']));
        $pipeline = new Pipeline([$engine], []);
        $evidence = ['header.user-agent' => 'Agent A'];

        $first = self::processed($pipeline, $evidence);
        $second = self::processed($pipeline, $evidence);
        $data = $second->get('shaped');

        $this->assertSame(1, $engine->processed);
        $this->assertSame($first->get('shaped'), $data);
        $this->assertSame('original', $data->get('value'));
        $this->assertIsResource($data->handle);
        $first->close();
        $second->close();
    }

    /**
     * A cache that would give each FlowData the same result is not used
     * where another FlowElement writes that result. Neither the result
     * made for a FlowData nor one already cached is used.
     */
    public function testAnUncopiedResultAnotherElementWritesIsNotCached()
    {
        $engine = new HandleEngine();
        $engine->setCache(new MemoryKeyedCache());
        $evidence = ['header.user-agent' => 'Agent A'];
        // A Pipeline with no writer caches the result.
        self::processed(new Pipeline([$engine], []), $evidence)->close();
        $pipeline = new Pipeline([$engine, new SharingElement(['handle'])], []);

        $this->assertProcessThrows($pipeline, $evidence, 'handle');
        $this->assertProcessThrows($pipeline, $evidence, 'handle');
        $this->assertSame(1, $engine->processed);

        $fresh = new HandleEngine();
        $fresh->setCache(new MemoryKeyedCache());
        $pipeline = new Pipeline([$fresh, new SharingElement(['HANDLE'])], []);
        $this->assertProcessThrows($pipeline, $evidence, 'handle');
        $this->assertProcessThrows($pipeline, $evidence, 'handle');
        $this->assertSame(2, $fresh->processed);
    }

    /**
     * A result whose __clone throws is given back as it is rather than
     * copied, so it is not cached where another FlowElement writes it,
     * and one already cached is not served.
     */
    public function testAResultWhoseCloneThrowsAnotherElementWritesIsNotCached()
    {
        $engine = new ShapedEngine(static fn (Engine $engine) =>
            new ThrowingCloneData($engine, ['value' => 'original']));
        $evidence = ['header.user-agent' => 'Agent A'];
        // A Pipeline with no writer caches the result.
        self::processed(new Pipeline([$engine], []), $evidence)->close();
        $pipeline = new Pipeline([$engine, new SharingElement(['shaped'])], []);

        $this->assertProcessThrows($pipeline, $evidence, 'shaped');
        $this->assertSame(1, $engine->processed);

        $fresh = new ShapedEngine(static fn (Engine $engine) =>
            new ThrowingCloneData($engine, ['value' => 'original']));
        $pipeline = new Pipeline([$fresh, new SharingElement(['shaped'])], []);
        $this->assertProcessThrows($pipeline, $evidence, 'shaped');
        $this->assertProcessThrows($pipeline, $evidence, 'shaped');
        $this->assertSame(2, $fresh->processed);
    }

    /**
     * With suppressProcessExceptions on, the refusal is recorded as the
     * engine's error on each FlowData, and the cache is still not used.
     */
    public function testARefusalIsRecordedWhereProcessExceptionsAreSuppressed()
    {
        $engine = new HandleEngine();
        $engine->setCache(new MemoryKeyedCache());
        $pipeline = new Pipeline(
            [$engine, new SharingElement(['handle'])],
            ['suppressProcessExceptions' => true]
        );
        $evidence = ['header.user-agent' => 'Agent A'];

        $first = self::processed($pipeline, $evidence);
        $second = self::processed($pipeline, $evidence);

        foreach ([$first, $second] as $flowData) {
            $this->assertSame(
                sprintf(Engine::CACHE_SHARES_WRITTEN_DATA, 'handle'),
                $flowData->errors['handle']->getMessage()
            );
            $flowData->close();
        }
        $this->assertSame(2, $engine->processed);
    }

    /**
     * A cache set after the Pipeline is built is checked when it is used.
     */
    public function testACacheSetAfterTheBuildIsChecked()
    {
        $evidence = ['header.user-agent' => 'Agent A'];
        $engine = new HandleEngine();
        $pipeline = new Pipeline([$engine, new SharingElement(['handle'])], []);
        self::processed($pipeline, $evidence)->close();

        $engine->setCache(new MemoryKeyedCache());

        $this->assertTrue($engine->hasResultsCache());
        $this->assertProcessThrows($pipeline, $evidence, 'handle');
    }

    /**
     * A key a FlowElement names only after the Pipeline is built is
     * checked when the cache is next used.
     */
    public function testAKeyNamedAfterTheBuildIsChecked()
    {
        $evidence = ['header.user-agent' => 'Agent A'];
        $engine = new HandleEngine();
        $engine->setCache(new MemoryKeyedCache());
        $writer = new SharingElement([]);
        $pipeline = new Pipeline([$engine, $writer], []);
        self::processed($pipeline, $evidence)->close();

        $writer->shares = ['handle'];

        $this->assertProcessThrows($pipeline, $evidence, 'handle');
    }

    /**
     * An Engine's Data Key changed after the Pipeline is built to one
     * another FlowElement writes is checked when the cache is next used.
     */
    public function testADataKeyChangedAfterTheBuildIsChecked()
    {
        $evidence = ['header.user-agent' => 'Agent A'];
        $engine = new HandleEngine();
        $engine->dataKey = 'handle-staging';
        $engine->setCache(new MemoryKeyedCache());
        $pipeline = new Pipeline([$engine, new SharingElement(['handle'])], []);
        self::processed($pipeline, $evidence)->close();

        $engine->dataKey = 'handle';

        $this->assertProcessThrows($pipeline, $evidence, 'handle');
    }

    /**
     * A result the cache copies for each FlowData is cached as before
     * where another FlowElement writes it, and the write stays with the
     * FlowData it was made for.
     */
    public function testACopiedResultAnotherElementWritesIsCached()
    {
        $engine = self::engine();
        $writer = new SharingElement(['counting']);
        $writer->property = 'aspect';
        $pipeline = new Pipeline([$engine, $writer], []);
        $evidence = ['header.user-agent' => 'Agent A'];

        $writer->write = true;
        $first = self::processed($pipeline, $evidence);
        $writer->write = false;
        $second = self::processed($pipeline, $evidence);

        $this->assertSame(1, $engine->processed);
        $this->assertSame('written', $first->get('counting')->get('aspect'));
        $this->assertSame('original', $second->get('counting')->get('aspect')->value);
        $first->close();
        $second->close();
    }

    /**
     * @param array<string, string> $evidence
     */
    private function assertProcessThrows(Pipeline $pipeline, array $evidence, string $dataKey): void
    {
        try {
            self::processed($pipeline, $evidence);
            $this->fail('The cache was used.');
        } catch (\Exception $exception) {
            $this->assertSame(
                sprintf(Engine::CACHE_SHARES_WRITTEN_DATA, $dataKey),
                $exception->getMessage()
            );
        }
    }

    /**
     * An object a value holds is copied for each FlowData, unless it has a
     * destructor, which may free what the copies would share, and an
     * object held inside another object is shared.
     */
    public function testWhichObjectsInAResultAreCopied()
    {
        $engine = new ShapedEngine(static fn (Engine $engine) =>
            new AspectDataDictionary($engine, [
                'plain' => (object) ['field' => 'original'],
                'handle' => new HandleValue(),
                'outer' => (object) [
                    'inner' => (object) ['field' => 'original'],
                ],
            ]));
        $pipeline = new Pipeline([$engine], []);
        $evidence = ['header.user-agent' => 'Agent A'];

        $first = self::processed($pipeline, $evidence);
        $first->get('shaped')->get('plain')->field = 'first';
        $first->get('shaped')->get('outer')->inner->field = 'first';
        $first->close();
        unset($first);

        $second = self::processed($pipeline, $evidence);
        $data = $second->get('shaped');

        $this->assertSame(1, $engine->processed);
        $this->assertSame('original', $data->get('plain')->field);
        $this->assertSame('first', $data->get('outer')->inner->field);
        $this->assertIsResource($data->get('handle')->handle);
        $second->close();
    }

    /**
     * Data that holds itself, or holds one object in two places, is copied
     * once, and the copy holds its own copy in each place.
     */
    public function testDataHeldInMoreThanOnePlaceHasOneCopy()
    {
        $engine = new ShapedEngine(static function (Engine $engine) {
            $shared = (object) ['field' => 'original'];
            $data = new ElementDataDictionary($engine, [
                'one' => $shared,
                'two' => [$shared],
            ]);
            $data->contents['self'] = $data;

            return $data;
        });
        $pipeline = new Pipeline([$engine], []);
        $evidence = ['header.user-agent' => 'Agent A'];

        $first = self::processed($pipeline, $evidence);
        $second = self::processed($pipeline, $evidence);
        $data = $second->get('shaped');

        $this->assertSame(1, $engine->processed);
        $this->assertSame($data, $data->get('self'));
        $this->assertSame($data->get('one'), $data->get('two')[0]);
        $this->assertNotSame(
            $first->get('shaped')->get('one'),
            $data->get('one')
        );
        $first->close();
        $second->close();
    }

    /**
     * A FlowData from the Pipeline given, processed with the Evidence given
     * and left open.
     *
     * @param array<string, string> $evidence
     */
    private static function processed(Pipeline $pipeline, array $evidence): FlowData
    {
        $flowData = $pipeline->createFlowData();
        foreach ($evidence as $key => $value) {
            $flowData->evidence->set($key, $value);
        }
        $flowData->process();

        return $flowData;
    }
}
