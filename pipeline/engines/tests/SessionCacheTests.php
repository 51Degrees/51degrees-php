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

use fiftyone\pipeline\core\ElementData;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\AspectDataDictionary;
use fiftyone\pipeline\engines\Engine;
use fiftyone\pipeline\engines\SessionCache;
use PHPUnit\Framework\TestCase;

/**
 * Counts how often it makes a result.
 */
class SessionCountingEngine extends Engine
{
    public string $dataKey = 'counting';
    public int $processed = 0;
    public ?ElementData $inner = null;

    public function processInternal(FlowData $flowData): void
    {
        ++$this->processed;
        $flowData->setElementData(new AspectDataDictionary($this, ['value' => 'a', 'inner' => $this->inner]));
    }
}

/**
 * Makes a result that can't be copied.
 */
class SessionUncopiedEngine extends SessionCountingEngine
{
    public function processInternal(FlowData $flowData): void
    {
        ++$this->processed;
        $flowData->setElementData(new DataThatWontClone($this, ['value' => 'a']));
    }
}

/**
 * Leaves its Flow Element unset.
 */
class DataWithNoFlowElement extends ElementData
{
    public string $text;

    public function __construct(string $text)
    {
        $this->text = $text;
    }
}

/**
 * Can't be copied, as its __clone throws.
 */
class DataThatWontClone extends AspectDataDictionary
{
    public function __clone()
    {
        throw new \RuntimeException('No copy');
    }
}

/**
 * The entries SessionCache keeps in a session.
 */
class SessionCacheTests extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $sessionBefore = [];

    private string $idBefore = '';

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? [];
        $this->idBefore = (string) session_id();
        if ($this->idBefore === '') {
            session_id('sessioncachetests');
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore;
        if ($this->idBefore === '') {
            session_id('');
        }
    }

    public function testEachKeyHasItsOwnEntry(): void
    {
        $keys = [
            'text',
            ['header.user-agent' => 'a'],
            ['header.user-agent' => 'b'],
            ['header.user-agent' => "a\xff"],
            ['header.user-agent' => "b\xfe"],
            ['query.51D_a' => '1|first'],
        ];
        $cache = new SessionCache(100);
        foreach ($keys as $i => $key) {
            $this->assertNull($cache->get($key));
            $cache->set($key, $i);
        }
        foreach ($keys as $i => $key) {
            $this->assertSame($i, $cache->get($key));
        }
        $this->assertCount(count($keys), $_SESSION);
    }

    /**
     * The default session handler can't save a name with a bar in it.
     */
    public function testTheNamesOfTheEntriesCanBeSaved(): void
    {
        (new SessionCache(100))->set(['query.51D_a' => '1|first'], 'value');
        foreach (array_keys($_SESSION) as $name) {
            $this->assertMatchesRegularExpression('/^51D_cache_[0-9a-f]{64}$/', (string) $name);
        }
        $this->assertCount(1, $_SESSION);
    }

    /**
     * The session holds the values of a result and its Data Key. A result
     * read from it names the engine that reads it.
     */
    public function testACachedResultNamesTheEngineThatReadsIt(): void
    {
        $engine = new class extends Engine {
            public string $dataKey = 'cached';
            public int $processed = 0;

            public function processInternal(FlowData $flowData): void
            {
                ++$this->processed;
                $flowData->setElementData(new AspectDataDictionary($this, [
                    'value' => 'a',
                    'profiles' => [new AspectDataDictionary($this, ['value' => 'b'])],
                ]));
            }
        };
        $engine->setCache(new SessionCache(100));
        $pipeline = (new PipelineBuilder(['addJavaScriptBuilder' => false]))->add($engine)->build();
        foreach ([1, 2] as $request) {
            $flowData = $pipeline->createFlowData();
            $flowData->process();
            $data = $flowData->get('cached');
            $this->assertSame('a', $data->value);
            $this->assertSame('b', $data->profiles[0]->value);
            $this->assertSame($engine, $data->flowElement);
            $this->assertSame($engine, $data->profiles[0]->flowElement);
        }
        $this->assertSame(1, $engine->processed);

        $this->assertCount(1, $_SESSION);
        $kept = unserialize(reset($_SESSION)['data']);
        $this->assertSame(Engine::class, get_class($kept->flowElement));
        $this->assertSame('cached', $kept->flowElement->dataKey);
        $this->assertSame(Engine::class, get_class($kept->profiles[0]->flowElement));
    }

    /**
     * An entry that names an engine other than a plain one is made again.
     */
    public function testAnEntryThatNamesAnotherEngineIsMadeAgain(): void
    {
        $engine = new SessionCountingEngine();
        $engine->setCache(new SessionCache(100));
        $pipeline = (new PipelineBuilder(['addJavaScriptBuilder' => false]))->add($engine)->build();
        $pipeline->createFlowData()->process();
        $name = array_key_first($_SESSION);
        $kept = unserialize($_SESSION[$name]['data']);
        $kept->flowElement = new SessionCountingEngine();
        $_SESSION[$name]['data'] = serialize($kept);

        foreach ([1, 2] as $request) {
            $flowData = $pipeline->createFlowData();
            $flowData->process();
            $this->assertSame('a', $flowData->get('counting')->value);
            $this->assertSame(2, $engine->processed);
        }
        $this->assertSame(Engine::class, get_class(unserialize($_SESSION[$name]['data'])->flowElement));
    }

    /**
     * A result can hold an ElementData whose constructor leaves its Flow
     * Element unset.
     */
    public function testACachedResultHoldsDataWithNoFlowElement(): void
    {
        $engine = new SessionCountingEngine();
        $engine->inner = new DataWithNoFlowElement('b');
        $engine->setCache(new SessionCache(100));
        $pipeline = (new PipelineBuilder(['addJavaScriptBuilder' => false]))->add($engine)->build();
        foreach ([1, 2] as $request) {
            $flowData = $pipeline->createFlowData();
            $flowData->process();
            $this->assertSame('b', $flowData->get('counting')->inner->text);
        }
        $this->assertSame(1, $engine->processed);
    }

    /**
     * A result PHP can't copy is stored and read as it is.
     */
    public function testAResultThatCannotBeCopiedIsReadFromTheCache(): void
    {
        $engine = new SessionUncopiedEngine();
        $engine->setCache(new SessionCache(100));
        $pipeline = (new PipelineBuilder(['addJavaScriptBuilder' => false]))->add($engine)->build();
        foreach ([1, 2, 3] as $request) {
            $flowData = $pipeline->createFlowData();
            $flowData->process();
            $this->assertSame('a', $flowData->get('counting')->value);
        }
        $this->assertSame(1, $engine->processed);
    }
}
