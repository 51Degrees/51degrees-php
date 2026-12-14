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

namespace fiftyone\pipeline\core\tests;

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\JavascriptBuilderElement;
use fiftyone\pipeline\core\PipelineBuilder;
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
