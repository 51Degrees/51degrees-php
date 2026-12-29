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

namespace fiftyone\pipeline\translation\tests;

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\engines\DataKeyedCache;
use fiftyone\pipeline\translation\tests\classes\SourceElement;
use fiftyone\pipeline\translation\TranslationEngine;
use PHPUnit\Framework\TestCase;

/**
 * The results of the Translation Engine depend on the values of the element
 * it translates, which are no part of a cache's key, so it ignores a cache
 * with one warning and each request gets its own translation.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/caching.md#generation-of-keys
 */
class TranslationCacheTests extends TestCase
{
    /**
     * The warnings the Pipeline logged.
     *
     * @var array<string>
     */
    private array $warnings = [];

    /**
     * @dataProvider provider_whenTheCacheIsGiven
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provider_whenTheCacheIsGiven')]
    public function testACacheIsIgnoredWithOneWarning(bool $afterwards, ?string $fixedLanguage): void
    {
        $source = new class () extends SourceElement {
            public string $country = '';

            public function processInternal(FlowData $flowData): void
            {
                $flowData->setElementData(new ElementDataDictionary($this, [
                    'country' => new AspectPropertyValue(null, $this->country),
                ]));
            }
        };
        $engine = new TranslationEngine(
            'translation',
            'ip',
            ['Country' => 'CountryTranslated'],
            ['fr_FR' => ['Spain' => 'Espagne', 'Germany' => 'Allemagne']],
            $fixedLanguage
        );
        $cache = new class () extends DataKeyedCache {
            public int $calls = 0;

            /**
             * @var array<string, mixed>
             */
            private array $entries = [];

            public function get($cacheKey)
            {
                ++$this->calls;

                return $this->entries[serialize($cacheKey)] ?? null;
            }

            public function set($cacheKey, $value): void
            {
                ++$this->calls;
                $this->entries[serialize($cacheKey)] = $value;
            }
        };

        if (!$afterwards) {
            $engine->setCache($cache);
        }
        $pipeline = (new PipelineBuilder())->add($source)->add($engine)->addLogger($this->logger())->build();
        if ($afterwards) {
            $engine->setCache($cache);
        }

        try {
            foreach (['Spain' => 'Espagne', 'Germany' => 'Allemagne'] as $country => $translated) {
                $source->country = $country;
                $this->assertSame($translated, self::translate($pipeline));
            }
        } finally {
            $pipeline->close();
        }

        $this->assertSame(0, $cache->calls);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString(TranslationEngine::class, $this->warnings[0]);
        $this->assertStringContainsString("'ip'", $this->warnings[0]);
    }

    /**
     * @return array<string, array{0: bool, 1: null|string}>
     */
    public static function provider_whenTheCacheIsGiven(): array
    {
        return [
            'before the pipeline' => [false, null],
            'after the pipeline' => [true, null],
            'before, fixed language' => [false, 'fr_FR'],
            'after, fixed language' => [true, 'fr_FR'],
        ];
    }

    private static function translate(Pipeline $pipeline): string
    {
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('query.translation', 'fr_FR');
        $flowData->process();

        return $flowData->get('translation')->get('countrytranslated')->value;
    }

    private function logger(): Logger
    {
        return new class ('info', ['add' => fn (string $warning) => $this->warnings[] = $warning]) extends Logger {
            public function logInternal(array $log): void
            {
                if ($log['level'] === 'warning') {
                    ($this->settings['add'])($log['message']);
                }
            }
        };
    }
}
