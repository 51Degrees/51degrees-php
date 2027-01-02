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

namespace fiftyone\pipeline\core\tests;

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\SequenceElement;
use fiftyone\pipeline\core\tests\classes\DeclaresNothingElement;
use fiftyone\pipeline\core\tests\classes\ListedEvidenceElement;
use PHPUnit\Framework\TestCase;

/**
 * A Pipeline describes the Evidence it accepts, which is every key that at
 * least one of its elements accepts.
 */
class PipelineEvidenceKeyFilterTests extends TestCase
{
    /**
     * The Pipeline accepts each key one of its elements lists, in any
     * letter case, and the keys an element reads through a filter function,
     * and nothing else.
     */
    public function testThePipelineAcceptsWhatAnyElementAccepts()
    {
        $headers = new ListedEvidenceElement(
            ['header.user-agent', 'header.sec-ch-ua']
        );
        $queries = new ListedEvidenceElement(['query.user-agent']);
        $queries->dataKey = 'queries';
        $pipeline = $this->pipelineOf(
            [$headers, $queries, new SequenceElement()]
        );

        $filter = $pipeline->getEvidenceKeyFilter();

        foreach ([
            'header.user-agent',
            'Header.User-Agent',
            'HEADER.SEC-CH-UA',
            'query.user-agent',
            'Query.User-Agent',
            'query.sequence',
            'query.session-id',
        ] as $key) {
            $this->assertTrue(
                $filter->filterEvidenceKey($key),
                "The Pipeline does not accept {$key}"
            );
        }
        foreach ([
            'header.if-none-match',
            'cookie.user-agent',
            'server.client-ip',
            'query.x-test',
        ] as $key) {
            $this->assertFalse(
                $filter->filterEvidenceKey($key),
                "The Pipeline accepts {$key}"
            );
        }
    }

    /**
     * An element that declares nothing accepts nothing, so it adds no key
     * to the Pipeline's, and a Pipeline of such elements accepts nothing.
     */
    public function testAnElementThatDeclaresNothingAddsNothing()
    {
        $listed = $this->pipelineOf([
            new ListedEvidenceElement(['header.user-agent']),
            new DeclaresNothingElement(),
        ])->getEvidenceKeyFilter();
        $this->assertTrue($listed->filterEvidenceKey('header.user-agent'));
        $this->assertFalse($listed->filterEvidenceKey('header.x-test'));

        $nothing = $this->pipelineOf([new DeclaresNothingElement()])
            ->getEvidenceKeyFilter();
        $this->assertFalse($nothing->filterEvidenceKey('header.user-agent'));

        $empty = $this->pipelineOf([])->getEvidenceKeyFilter();
        $this->assertFalse($empty->filterEvidenceKey('header.user-agent'));
    }

    /**
     * The filter asks the elements when a key is checked, so it follows an
     * element whose accepted Evidence changes after the filter was taken,
     * as an engine's does when its data is refreshed.
     */
    public function testTheFilterFollowsAnElementWhoseKeysChange()
    {
        $element = new class () extends FlowElement {
            public string $dataKey = 'changing';

            /**
             * @var array<string>
             */
            public array $keys = ['header.user-agent'];

            public function getEvidenceKeyFilter(): BasicListEvidenceKeyFilter
            {
                return new BasicListEvidenceKeyFilter($this->keys);
            }
        };
        $filter = $this->pipelineOf([$element])->getEvidenceKeyFilter();
        $this->assertTrue($filter->filterEvidenceKey('header.user-agent'));
        $this->assertFalse($filter->filterEvidenceKey('header.sec-ch-ua'));

        $element->keys = ['header.sec-ch-ua'];

        $this->assertFalse($filter->filterEvidenceKey('header.user-agent'));
        $this->assertTrue($filter->filterEvidenceKey('header.sec-ch-ua'));
    }

    /**
     * Filtering Evidence with the Pipeline's filter keeps the values the
     * Pipeline keeps as accepted Evidence, which are the values its
     * elements read.
     */
    public function testTheFilterKeepsWhatTheFlowDataKeeps()
    {
        $pipeline = $this->pipelineOf([
            new ListedEvidenceElement(['header.user-agent']),
            new SequenceElement(),
        ]);
        $evidence = [
            'Header.User-Agent' => 'agent',
            'header.x-test' => 'test',
            'query.sequence' => '1',
            'cookie.51d_test' => 'cookie',
        ];

        $flowData = $pipeline->createFlowData();
        $flowData->evidence->setArray($evidence);

        $this->assertSame(
            ['Header.User-Agent' => 'agent', 'query.sequence' => '1'],
            $pipeline->getEvidenceKeyFilter()->filterEvidence($evidence)
        );
        $this->assertSame(
            $flowData->evidence->getAll(),
            $pipeline->getEvidenceKeyFilter()->filterEvidence($evidence)
        );
    }

    /**
     * The filter is always needed and does not change once the Pipeline is
     * built, so the Pipeline builds it when it is built and every call gives
     * that same filter, rather than a new one on each call.
     */
    public function testTheFilterIsBuiltWithThePipelineAndKept()
    {
        $pipeline = $this->pipelineOf([
            new ListedEvidenceElement(['header.user-agent']),
        ]);

        // Read before any call, so the filter must come from the build.
        $kept = (function () {
            return $this->evidenceKeyFilter ?? null;
        })->call($pipeline);
        $this->assertInstanceOf(
            EvidenceKeyFilter::class,
            $kept,
            'The Pipeline has no filter once it is built'
        );

        $first = $pipeline->getEvidenceKeyFilter();
        $this->assertSame($kept, $first);
        $this->assertSame($first, $pipeline->getEvidenceKeyFilter());
        $this->assertTrue($first->filterEvidenceKey('header.user-agent'));
        $this->assertFalse($first->filterEvidenceKey('header.x-test'));
    }

    /**
     * The Evidence and the request line decision ask the Pipeline's filter,
     * so the Pipeline decides what it accepts in one place.
     */
    public function testEvidenceAndTheRequestLineAskThePipelineFilter()
    {
        $pipeline = $this->pipelineOf([
            new ListedEvidenceElement(['header.user-agent']),
        ]);
        $asked = [];
        $spy = new EvidenceKeyFilter();
        $spy->filterEvidenceKey = function (string $key) use (&$asked): bool {
            $asked[] = $key;

            return true;
        };
        (function () use ($spy) {
            $this->evidenceKeyFilter = $spy;
        })->call($pipeline);

        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.x-test', 'test');

        $this->assertContains('header.x-test', $asked);
        $this->assertSame(
            ['header.x-test' => 'test'],
            $flowData->evidence->getAll()
        );

        $this->assertTrue($pipeline->acceptsRequestLine());
        $this->assertNotEmpty(array_diff($asked, ['header.x-test']));
    }

    /**
     * Every caller shares the Pipeline's filter, so a filter function given
     * to it is left out, which also keeps a session cache able to
     * serialize data that refers to the Pipeline.
     */
    public function testTheSharedFilterLeavesOutAFunction()
    {
        $pipeline = $this->pipelineOf([
            new ListedEvidenceElement(['header.user-agent']),
        ]);
        $filter = $pipeline->getEvidenceKeyFilter();

        $filter->filterEvidenceKey = function (string $key): bool {
            return false;
        };

        $this->assertTrue($filter->filterEvidenceKey('header.user-agent'));
        $this->assertIsString(serialize($pipeline));
    }

    /**
     * The Pipeline's filter gives the header names for Vary of every
     * element, being the headers in an element's list and those its filter
     * names, each once. Its own are kept too.
     */
    public function testTheFilterGivesTheVaryKeysOfEveryElement()
    {
        $function = new class () extends FlowElement {
            public string $dataKey = 'function';

            public function getEvidenceKeyFilter(): EvidenceKeyFilter
            {
                $filter = new EvidenceKeyFilter();
                $filter->filterEvidenceKey = static fn (string $key): bool => $key === 'header.x-named';
                $filter->setVaryKeys(['Header.X-Named', 'query.named']);

                return $filter;
            }
        };
        $pipeline = $this->pipelineOf([
            new ListedEvidenceElement(['header.User-Agent', 'query.user-agent']),
            $function,
            new ListedEvidenceElement(['header.user-agent', 'header.accept']),
            new DeclaresNothingElement(),
        ]);
        $filter = $pipeline->getEvidenceKeyFilter();

        $this->assertSame(
            ['header.accept', 'header.user-agent', 'header.x-named'],
            $filter->getVaryKeys()
        );

        $filter->setVaryKeys(['header.host']);
        $this->assertSame(
            ['header.accept', 'header.host', 'header.user-agent', 'header.x-named'],
            $filter->getVaryKeys()
        );
        $this->assertSame([], $this->pipelineOf([])->getEvidenceKeyFilter()->getVaryKeys());
    }

    /**
     * @param array<FlowElement> $elements
     */
    private function pipelineOf(array $elements): Pipeline
    {
        return new Pipeline($elements, []);
    }

    /**
     * A filter can accept a key without listing it, and names for Vary only
     * keys it accepts.
     */
    public function testAFilterAcceptsKeysItDoesNotList()
    {
        foreach ([[], ['header.listed']] as $list) {
            $filter = new BasicListEvidenceKeyFilter($list, ['Header.Unlisted'], ['header.unlisted', 'header.other']);
            $this->assertTrue($filter->filterEvidenceKey('header.UNLISTED'));
            $this->assertFalse($filter->filterEvidenceKey('header.other'));
            $this->assertSame($list, $filter->getList());
            $this->assertSame(['header.unlisted'], $filter->getVaryKeys());
        }
        $this->assertSame([], (new BasicListEvidenceKeyFilter(['header.listed'], ['header.unlisted']))->getVaryKeys());
        $this->assertSame([], (new BasicListEvidenceKeyFilter(['header.listed']))->getVaryKeys());
    }

    /**
     * A filter keeps each of its keys in any letter case, whichever of its
     * lists has the key and however often it is there.
     */
    public function testAListIsReadInAnyLetterCase()
    {
        $filter = new BasicListEvidenceKeyFilter(
            ['a' => 'Header.One', 'b' => 'query.two', 'c' => 'QUERY.TWO', '3'],
            ['x' => 'Cookie.Four']
        );

        foreach (['header.one', 'HEADER.ONE', 'Query.Two', '3', 'cookie.FOUR'] as $key) {
            $this->assertTrue($filter->filterEvidenceKey($key), $key);
        }
        foreach (['', 'one', 'header.one ', 'a', '1', '03'] as $key) {
            $this->assertFalse($filter->filterEvidenceKey($key), $key);
        }
        $this->assertFalse((new BasicListEvidenceKeyFilter([]))->filterEvidenceKey(''));
    }

    /**
     * Checking many keys does not go through the list again for each one. It
     * takes less than a quarter of the processor time of doing that.
     */
    public function testTheListIsNotReadForEachKey()
    {
        $list = [];
        for ($i = 0; $i < 2000; ++$i) {
            $list[] = 'Header.Listed-' . $i;
        }

        $start = self::processorSeconds();
        for ($i = 0; $i < 2000; ++$i) {
            array_map('strtolower', $list);
        }
        $readEachTime = self::processorSeconds() - $start;

        $filter = new BasicListEvidenceKeyFilter($list);
        $accepted = 0;
        $start = self::processorSeconds();
        for ($i = 0; $i < 2000; ++$i) {
            $accepted += $filter->filterEvidenceKey('header.other-' . $i) ? 1 : 0;
        }
        $checked = self::processorSeconds() - $start;

        $this->assertSame(0, $accepted);
        $this->assertTrue($filter->filterEvidenceKey('header.listed-1999'));
        $this->assertLessThan($readEachTime / 4, $checked);
    }

    private static function processorSeconds(): float
    {
        $usage = getrusage();

        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] +
            ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }
}
