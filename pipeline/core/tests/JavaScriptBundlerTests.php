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

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\tests\classes\ListedEvidenceElement;
use PHPUnit\Framework\TestCase;

class TestEngine extends FlowElement
{
    public string $dataKey = 'test';

    public array $properties = [
        'javascript' => [
            'type' => 'javascript'
        ],
        'apvGood' => [
            'type' => 'string'
        ],
        'apvBad' => [
            'type' => 'string'
        ],
        'normal' => [
            'type' => 'boolean'
        ]
    ];

    public function processInternal($flowData): void
    {
        $contents = [];

        $contents['javascript'] = "console.log('hello world')";
        $contents['normal'] = true;

        $contents['apvGood'] = new AspectPropertyValue(null, 'Value');
        $contents['apvBad'] = new AspectPropertyValue('No value');

        $data = new ElementDataDictionary($this, $contents);

        $flowData->setElementData($data);
    }
}

class TestPipeline
{
    public $pipeline;

    public function __construct($minify = null)
    {
        if (is_null($minify)) {
            $pipelineSettings = [];
        } else {
            $jsSettings = ['minify' => $minify];
            $pipelineSettings = ['javascriptBuilderSettings' => $jsSettings];
        }
        $this->pipeline = (new PipelineBuilder($pipelineSettings))
            ->add(new TestEngine())
            ->build();
    }
}

class DelayedExecutionEngine1 extends FlowElement
{
    public string $dataKey = 'delayedexecutiontest1';

    public array $properties = [
        'one' => [
            'delayexecution' => false,
            'type' => 'javascript'
        ],
        'two' => [
            'evidenceproperties' => ['jsontestengine']
        ]
    ];

    public function processInternal($flowData): void
    {
        $contents = [
            'one' => 1,
            'two' => 2
        ];

        $data = new ElementDataDictionary($this, $contents);

        $flowData->setElementData($data);
    }
}

class DelayedExecutionEngine2 extends FlowElement
{
    public string $dataKey = 'delayedexecutiontest2';

    public array $properties = [
        'one' => [
            'delayexecution' => true,
            'type' => 'javascript'
        ],
        'two' => [
            'evidenceproperties' => ['one']
        ]
    ];

    public function processInternal($flowData): void
    {
        $contents = [
            'one' => 1,
            'two' => 2
        ];

        $data = new ElementDataDictionary($this, $contents);

        $flowData->setElementData($data);
    }
}

class DelayedExecutionEngine3 extends FlowElement
{
    public string $dataKey = 'delayedexecutiontest3';

    public array $properties = [
        'one' => [
            'evidenceproperties' => ['two', 'three']
        ],
        'two' => [
            'delayexecution' => true
        ],
        'three' => [
            'delayexecution' => false
        ]
    ];

    public function processInternal($flowData): void
    {
        $contents = [
            'one' => 1,
            'two' => 2,
            'three' => 3
        ];

        $data = new ElementDataDictionary($this, $contents);

        $flowData->setElementData($data);
    }
}

class JavaScriptBundlerTests extends TestCase
{
    public function testJSONBundler()
    {
        $flowData = (new TestPipeline(false))->pipeline->createFlowData();
        $flowData->process();

        $expected = [
            'javascriptProperties' => [
                0 => 'test.javascript',
            ],
            'test' => [
                'javascript' => 'console.log(\'hello world\')',
                'apvgood' => 'Value',
                'apvbad' => null,
                'apvbadnullreason' => 'No value',
                'normal' => true,
            ]
        ];

        // The Sequence Element's data is in the JSON, with a session id that
        // changes on every run.
        $json = $flowData->jsonbundler->json;
        $this->assertSame(['session-id', 'sequence'], array_keys($json['sequence']));
        $this->assertSame(1, $json['sequence']['sequence']);
        unset($json['sequence']);

        $this->assertSame($expected, $json);
    }

    public function testJavaScriptBuilderMinify()
    {
        // Generate minified javascript
        $flowData = (new TestPipeline(true))->pipeline->createFlowData();
        $flowData->process();
        $minified = $flowData->javascriptbuilder->javascript;

        // Generate non-minified javascript
        $flowData = (new TestPipeline(false))->pipeline->createFlowData();
        $flowData->process();
        $nonminified = $flowData->javascriptbuilder->javascript;

        // Generate javascript with default settings
        $flowData = (new TestPipeline())->pipeline->createFlowData();
        $flowData->process();
        $default = $flowData->javascriptbuilder->javascript;

        // We don't want to get too specific here. Just check that
        // the minified version is smaller to confirm that it's
        // done something.
        $this->assertGreaterThan(strlen($minified), strlen($nonminified));
        // Check that default is to minify the output
        $this->assertSame(strlen($default), strlen($minified));
    }

    public function testSequence()
    {
        $flowData = (new TestPipeline(false))->pipeline->createFlowData();
        $flowData->evidence->set('query.session-id', 'test');
        $flowData->evidence->set('query.sequence', 10);

        $flowData->process();
        
        $this->assertEquals(11, $flowData->evidence->get('query.sequence'));
        $this->assertCount(0, $flowData->jsonbundler->json['javascriptProperties']);
    }

    /**
     * The rendered script is not configured with the session id or the
     * sequence. A session id is different on every page view, so one named in
     * the parameters would put a value in the record of a request's inputs
     * that can never match, the cached response would be thrown away and the
     * snippets would run again on every page.
     */
    public function testParametersExcludeSessionIdAndSequence()
    {
        // The parameters carry only the query values an element in the
        // Pipeline accepts, so one element accepts query.mark.
        $flowData = (new PipelineBuilder([
            'javascriptBuilderSettings' => ['minify' => false],
        ]))
            ->add(new TestEngine())
            ->add(new ListedEvidenceElement(['query.mark']))
            ->build()
            ->createFlowData();
        $flowData->evidence->set('query.session-id', 'test-session');
        $flowData->evidence->set('query.sequence', 1);
        $flowData->evidence->set('query.mark', 'kept');

        $flowData->process();

        // The session id is legitimately rendered on its own, as _sessionId,
        // so only the parameters line is read.
        $parameters = array_values(array_filter(
            explode("\n", $flowData->javascriptbuilder->javascript),
            function ($line) {
                return strpos($line, 'var renderedParameters') !== false;
            }
        ));

        $this->assertCount(1, $parameters);
        $this->assertStringNotContainsString('session-id', $parameters[0]);
        $this->assertStringNotContainsString('sequence', $parameters[0]);
        // A query value an element accepts is still there, or this would
        // pass with no parameters at all.
        $this->assertStringContainsString('kept', $parameters[0]);
    }

    /**
     * The template copy leaves the session id and the sequence out of the
     * record of a request's inputs whatever the parameters carried, as
     * javascript-templates does from commit ede377cc. A copy older than that
     * keeps both in the record whenever a builder renders them into the
     * parameters, so a later page view in the same tab could never be served
     * from the cached response.
     */
    public function testRecordLeavesOutSessionIdAndSequence()
    {
        $pipeline = (new PipelineBuilder([
            'javascriptBuilderSettings' => ['minify' => false]
        ]))->build();
        $flowData = $pipeline->createFlowData();
        $flowData->process();

        $this->assertStringContainsString(
            'var recordExcluded = { "session-id": 1, "sequence": 1 };',
            $flowData->javascriptbuilder->javascript
        );
    }

    public function testJsonbundlerWhenDelayedExecutionFalse()
    {
        $pipeline = (new PipelineBuilder())
            ->add(new DelayedExecutionEngine1())
            ->build();

        $flowData = $pipeline->createFlowData();
        $flowData->process();

        $expected = json_encode(['one' => 1, 'two' => 2]);
        $actual = json_encode($flowData->jsonbundler->json['delayedexecutiontest1']);

        $this->assertJsonStringEqualsJsonString($expected, $actual);
    }

    public function testJsonbundlerWhenDelayedExecutionTrue()
    {
        $pipeline = (new PipelineBuilder())
            ->add(new DelayedExecutionEngine2())
            ->build();

        $flowData = $pipeline->createFlowData();

        $flowData->process();

        $expected = json_encode([
            'onedelayexecution' => true,
            'one' => 1,
            'twoevidenceproperties' => ['delayedexecutiontest2.one'],
            'two' => 2
        ]);
        $actual = json_encode($flowData->jsonbundler->json['delayedexecutiontest2']);
        
        $this->assertJsonStringEqualsJsonString($expected, $actual);
    }

    public function testJsonbundlerWhenDelayedExecutionMultiple()
    {
        $pipeline = (new PipelineBuilder())
            ->add(new DelayedExecutionEngine3())
            ->build();
        
        $flowData = $pipeline->createFlowData();
        $flowData->process();

        $expected = json_encode([
            'oneevidenceproperties' => ['delayedexecutiontest3.two'],
            'one' => 1,
            'twodelayexecution' => true,
            'two' => 2,
            'three' => 3
        ]);
        $actual = json_encode($flowData->jsonbundler->json['delayedexecutiontest3']);
        
        $this->assertJsonStringEqualsJsonString($expected, $actual);
    }
}
