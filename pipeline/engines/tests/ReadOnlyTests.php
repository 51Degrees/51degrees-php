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

use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\AspectDataDictionary;
use fiftyone\pipeline\engines\DataKeyedCache;
use fiftyone\pipeline\engines\Engine;
use PHPUnit\Framework\TestCase;

/**
 * A write to the ElementData of an Engine once the Engine has finished
 * is kept, with a warning.
 */
class ReadOnlyTests extends TestCase
{
    public function testAnEnginesElementDataKeepsAWriteOnceProcessed(): void
    {
        $engine = new class () extends Engine {
            public string $dataKey = 'engine';

            public function processInternal(FlowData $flowData): void
            {
                $flowData->setElementData(new AspectDataDictionary($this, ['one' => 1]));
            }
        };
        $flowData = (new PipelineBuilder(['addJavaScriptBuilder' => false]))
            ->add($engine)->build()->createFlowData();
        $flowData->process();

        $flowData->get('engine')->probe = 1;
        $this->assertSame(1, $flowData->get('engine')->probe);
    }

    /**
     * The same for the ElementData an Engine reads from a cache, which
     * names a plain Engine there. The write stays out of the cache.
     */
    public function testElementDataFromACacheKeepsAWriteOnceProcessed(): void
    {
        $cache = new class () extends DataKeyedCache {
            /** @var array<string, mixed> */
            public array $entries = [];

            public function get($key)
            {
                return $this->entries[serialize($key)] ?? null;
            }

            public function set($key, $value): void
            {
                $this->entries[serialize($key)] = $value;
            }
        };
        $engine = new class () extends Engine {
            public string $dataKey = 'engine';

            public function processInternal(FlowData $flowData): void
            {
                $flowData->setElementData(new AspectDataDictionary($this, ['one' => 1]));
            }
        };
        $engine->setCache($cache);
        $pipeline = (new PipelineBuilder(['addJavaScriptBuilder' => false]))->add($engine)->build();
        $pipeline->createFlowData()->process();
        $this->assertCount(1, $cache->entries);
        $kept = reset($cache->entries);
        $this->assertSame(Engine::class, get_class($kept->flowElement));

        $flowData = $pipeline->createFlowData();
        $flowData->process();
        $flowData->get('engine')->probe = 1;
        $this->assertSame(1, $flowData->get('engine')->probe);
        $this->assertSame($engine, $flowData->get('engine')->flowElement);
        $this->assertFalse(isset($kept->probe));
    }
}
