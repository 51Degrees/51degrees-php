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

namespace fiftyone\pipeline\core\tests;

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\JavascriptBuilderElement;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\Utils;
use PHPUnit\Framework\TestCase;

/**
 * The JavaScript Builder accepts the four Evidence keys its specification
 * names and no other query key, and the script's parameters carry only the
 * query values an element in the Pipeline accepts.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/javascript-builder.md#accepted-evidence
 */
class JavaScriptBuilderAcceptedEvidenceTests extends TestCase
{
    private const ACCEPTED = [
        'header.host',
        'header.protocol',
        'query.fod-js-object-name',
        'query.fod-js-enable-cookies',
    ];

    public function testTheBuilderAcceptsItsFourKeysInAnyLetterCase()
    {
        $element = new JavascriptBuilderElement();

        foreach (self::ACCEPTED as $key) {
            $this->assertTrue($element->filterEvidenceKey($key), $key);
            $this->assertTrue($element->filterEvidenceKey(strtoupper($key)), strtoupper($key));
        }
    }

    public function testTheBuilderAcceptsNoOtherQueryKey()
    {
        $element = new JavascriptBuilderElement();

        foreach (['query.anything', 'query.51D_answer', 'query.fod-js', 'header.cookie', 'cookie.anything'] as $key) {
            $this->assertFalse($element->filterEvidenceKey($key), $key);
        }
    }

    /**
     * A query value no element accepts is not a parameter, and one that an
     * element accepts still is.
     */
    public function testOnlyAcceptedQueryValuesAreParameters()
    {
        $script = $this->render([
            'header.host' => 'example.com',
            'query.not-accepted' => 'left-out',
            'query.accepted' => 'kept',
        ]);

        $this->assertSame('{"accepted":"kept"}', $this->parameters($script));
    }

    /**
     * An element can read a query value it does not accept, by its key or
     * among all the evidence, and the script does not carry it.
     */
    public function testAnElementReadsAQueryValueItDoesNotAccept()
    {
        $element = self::reader();
        $flowData = (new PipelineBuilder([
            'javascriptBuilderSettings' => ['endpoint' => '/json', 'minify' => false],
        ]))->add($element)->build()->createFlowData();
        $flowData->evidence->set('header.host', 'example.com');
        $flowData->evidence->set('query.campaign', 'winter');
        $flowData->evidence->set('cookie.campaign', 'summer');
        $flowData->process();

        $this->assertSame(['winter', 'winter', null], $element->read);
        $this->assertSame('winter', $element->all['query.campaign'] ?? null);
        $this->assertArrayNotHasKey('cookie.campaign', $element->all);
        $this->assertArrayNotHasKey('query.campaign', $flowData->evidence->getAllAccepted());
        $this->assertFalse($flowData->pipeline->getEvidenceKeyFilter()->filterEvidenceKey('query.campaign'));
        $script = $flowData->javascriptbuilder->javascript;
        $this->assertStringContainsString('example.com/json', $script);
        $this->assertStringNotContainsString('winter', $script);
    }

    public function testWithNoBuilderAQueryValueNoElementAcceptsIsNotRead()
    {
        $element = self::reader();
        $flowData = (new PipelineBuilder(['addJavaScriptBuilder' => false]))
            ->add($element)->build()->createFlowData();
        $flowData->evidence->set('query.campaign', 'winter');
        $flowData->process();

        $this->assertSame([null, null, null], $element->read);
        $this->assertSame([], $element->all);
    }

    /**
     * A kept value set again in other letters is replaced under the letters
     * it was first set with, and is among all the values set.
     */
    public function testAKeptQueryValueSetAgainIsReplaced()
    {
        $flowData = (new PipelineBuilder())->add(self::reader())->build()->createFlowData();
        $flowData->evidence->set('query.Campaign', 'winter');
        $flowData->evidence->set('QUERY.campaign', 'summer');

        $this->assertSame(['query.Campaign' => 'summer'], $flowData->evidence->getAll());
        $this->assertSame(['query.Campaign' => 'summer'], $flowData->evidence->getAllIncludingUnaccepted());
        $this->assertSame([], $flowData->evidence->getAllAccepted());
    }

    /**
     * The query values of a web request are kept too.
     */
    public function testTheQueryValuesOfAWebRequestAreKept()
    {
        $element = self::reader();
        $flowData = (new PipelineBuilder())->add($element)->build()->createFlowData();
        $flowData->evidence->setFromWebRequest(
            ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com'],
            ['campaign' => 'summer'],
            ['campaign' => 'winter']
        );
        $flowData->process();

        $this->assertSame(['winter', 'winter', null], $element->read);
    }

    /**
     * The ETag of a client side response goes by the accepted evidence.
     */
    public function testAQueryValueNoElementAcceptsLeavesTheETag()
    {
        $etags = [];
        foreach ([[], ['query.campaign' => 'winter'], ['query.fod-js-object-name' => 'other']] as $evidence) {
            $flowData = (new PipelineBuilder())->add(self::reader())->build()->createFlowData();
            $flowData->evidence->setArray($evidence);
            $etags[] = Utils::javascriptResponse($flowData, ['REQUEST_METHOD' => 'GET'])->headers['ETag'];
        }

        $this->assertSame($etags[0], $etags[1]);
        $this->assertNotSame($etags[0], $etags[2]);
    }

    /**
     * An element that accepts no evidence and records what it can read.
     */
    private static function reader(): FlowElement
    {
        return new class () extends FlowElement {
            public string $dataKey = 'reading';

            /** @var array<mixed> */
            public array $read = [];

            /** @var array<string, mixed> */
            public array $all = [];

            public function processInternal($flowData): void
            {
                foreach (['query.campaign', 'Query.Campaign', 'cookie.campaign'] as $key) {
                    $this->read[] = $flowData->evidence->get($key);
                }
                $this->all = $flowData->evidence->getAll();
            }
        };
    }

    /**
     * The script of a pipeline with an element that accepts query.accepted
     * alone, from the Evidence given.
     *
     * @param array<string, string> $evidence
     */
    private function render(array $evidence): string
    {
        $flowData = (new PipelineBuilder([
            'javascriptBuilderSettings' => ['endpoint' => '/json', 'minify' => false],
        ]))->add(new class () extends FlowElement {
            public string $dataKey = 'accepts-one-query-key';

            public function getEvidenceKeyFilter(): EvidenceKeyFilter
            {
                return new BasicListEvidenceKeyFilter(['query.accepted']);
            }
        })->build()->createFlowData();
        foreach ($evidence as $key => $value) {
            $flowData->evidence->set($key, $value);
        }
        $flowData->process();

        return $flowData->javascriptbuilder->javascript;
    }

    /**
     * The JSON the script is configured with, read from its one line.
     */
    private function parameters(string $script): string
    {
        $found = preg_match(
            '/var renderedParameters = function\(\) \{ return (.*); \};/',
            $script,
            $matches
        );
        $this->assertSame(1, $found, 'No parameters line in the script');

        return $matches[1];
    }
}
