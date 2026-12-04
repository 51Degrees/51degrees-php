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

namespace fiftyone\pipeline\core\tests;

use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\tests\classes\ErrorFlowData;
use PHPUnit\Framework\TestCase;

/**
 * An element that records that it ran, under the Data Key it is given.
 */
class RanElement extends FlowElement
{
    public array $properties = [
        'ran' => ['type' => 'bool'],
    ];

    public function __construct(string $dataKey)
    {
        parent::__construct();
        $this->dataKey = $dataKey;
    }

    public function processInternal(FlowData $flowData): void
    {
        $flowData->setElementData(new ElementDataDictionary($this, [
            'ran' => true,
        ]));
    }
}

/**
 * A Pipeline's elements cannot be changed once it is built, as
 * conceptual-overview.md in the Pipeline specification asks, and can still
 * be read. A setting set once it is built takes effect, with a warning.
 */
class PipelineImmutableTests extends TestCase
{
    private static function pipeline(): Pipeline
    {
        return new Pipeline([new RanElement('first')], []);
    }

    /**
     * The Data Keys of the elements that ran.
     *
     * @return array<string>
     */
    private static function ran(Pipeline $pipeline): array
    {
        $flowData = $pipeline->createFlowData();
        try {
            $flowData->process();

            return array_keys($flowData->data);
        } finally {
            $flowData->close();
        }
    }

    public function testTheElementsCanBeRead()
    {
        $pipeline = self::pipeline();

        $this->assertCount(1, $pipeline->flowElements);
        $this->assertTrue(isset($pipeline->flowElements));
        $this->assertFalse(empty($pipeline->flowElementsList));
        $this->assertSame('first', $pipeline->flowElements[0]->dataKey);
        $this->assertTrue(isset($pipeline->flowElementsList['first']));
        $this->assertFalse(isset($pipeline->flowElementsList['second']));
        $this->assertSame(
            $pipeline->flowElements[0],
            $pipeline->flowElementsList['first'] ?? null
        );
        $this->assertNull($pipeline->flowElementsList['second'] ?? null);
        $this->assertSame('first', $pipeline->getElement('first')->dataKey);
    }

    public function testAnElementAddedToTheListDoesNotRun()
    {
        $pipeline = self::pipeline();

        $pipeline->flowElements[] = new RanElement('second');

        $this->assertSame(['first'], self::ran($pipeline));
        $this->assertCount(1, $pipeline->flowElements);
    }

    public function testAnElementRemovedFromTheListStillRuns()
    {
        $pipeline = self::pipeline();

        unset($pipeline->flowElements[0]);

        $this->assertSame(['first'], self::ran($pipeline));
    }

    public function testAnElementAddedByDataKeyIsNotFound()
    {
        $pipeline = self::pipeline();

        $pipeline->flowElementsList['second'] = new RanElement('second');

        $this->assertFalse(isset($pipeline->flowElementsList['second']));
    }

    /**
     * Replacing a list of elements leaves the Pipeline as it was, with a
     * warning that names the list.
     */
    public function testTheListsAreNotReplaced()
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new RanElement('first')], ['logger' => $logger]);

        foreach (['flowElements', 'flowElementsList'] as $name) {
            $pipeline->{$name} = [];
            $this->assertCount(1, $pipeline->{$name}, $name);
            $this->assertCount(1, self::warningsNaming($logger, "'{$name}'"), $name);
        }
        $this->assertSame(['first'], self::ran($pipeline));
    }

    /**
     * Each setting is given when the Pipeline is built, to the
     * PipelineBuilder or to the Pipeline, and is read from the Pipeline.
     */
    public function testTheSettingsAreGivenWhenThePipelineIsBuilt()
    {
        $logger = new Logger('info');
        $store = new \stdClass();
        $settings = [
            'logger' => $logger,
            'metaDataStore' => $store,
            'suppressProcessExceptions' => true,
            'autoCloseElements' => false,
        ];
        $pipelines = [
            'builder' => (new PipelineBuilder($settings))
                ->add(new RanElement('first'))
                ->build(),
            'pipeline' => new Pipeline([new RanElement('first')], $settings),
        ];

        foreach ($pipelines as $how => $pipeline) {
            $this->assertSame($logger, $pipeline->logger, $how);
            $this->assertSame($store, $pipeline->metaDataStore, $how);
            $this->assertTrue($pipeline->suppressProcessExceptions, $how);
            $this->assertFalse($pipeline->autoCloseElements, $how);
            foreach (array_keys($settings) as $name) {
                $this->assertTrue(isset($pipeline->{$name}), "{$how} {$name}");
            }
        }

        $pipeline = self::pipeline();
        $this->assertInstanceOf(Logger::class, $pipeline->logger);
        $this->assertFalse(isset($pipeline->metaDataStore));
        $this->assertFalse($pipeline->suppressProcessExceptions);
        $this->assertTrue($pipeline->autoCloseElements);
    }

    /**
     * A logger set once the Pipeline is built is used, and the warning goes
     * to the logger in use before.
     */
    public function testTheLoggerSetAfterBuildIsUsed()
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline(
            [new RanElement('first')],
            ['logger' => $logger]
        );
        $other = self::keepingLogger();

        $pipeline->logger = $other;

        $this->assertSame($other, $pipeline->logger);
        $this->assertCount(1, self::warningsNaming($logger, "'logger'"));
        $pipeline->log('error', 'logged');
        $this->assertContains('logged', $other->messages);
        $this->assertNotContains('logged', $logger->messages);
    }

    public function testTheMetaDataStoreSetAfterBuildIsUsed()
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline(
            [new RanElement('first')],
            ['metaDataStore' => 'built', 'logger' => $logger]
        );

        $pipeline->metaDataStore = 'other';

        $this->assertSame('other', $pipeline->metaDataStore);
        $this->assertCount(1, self::warningsNaming($logger, "'metaDataStore'"));
    }

    /**
     * The Pipeline then keeps the error of an element that fails rather
     * than throwing it.
     */
    public function testSuppressProcessExceptionsSetAfterBuildIsUsed()
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ErrorFlowData()], ['logger' => $logger]);

        $pipeline->suppressProcessExceptions = true;

        $this->assertTrue($pipeline->suppressProcessExceptions);
        $flowData = $pipeline->createFlowData();
        $flowData->process();
        $this->assertArrayHasKey('error', $flowData->errors);
        $this->assertCount(1, self::warningsNaming($logger, "'suppressProcessExceptions'"));
    }

    /**
     * Closing the Pipeline then leaves its elements open.
     */
    public function testAutoCloseElementsSetAfterBuildIsUsed()
    {
        $element = new class() extends RanElement {
            public int $closes = 0;

            public function __construct()
            {
                parent::__construct('first');
            }

            public function close(): void
            {
                ++$this->closes;
            }
        };
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([$element], ['logger' => $logger]);

        $pipeline->autoCloseElements = false;

        $this->assertFalse($pipeline->autoCloseElements);
        $pipeline->close();
        $this->assertSame(0, $element->closes);
        $this->assertCount(1, self::warningsNaming($logger, "'autoCloseElements'"));
    }

    /**
     * The database the Pipeline builds from its elements' properties can be
     * read, but neither replaced nor changed.
     */
    public function testThePropertyDatabaseIsNotReplaced()
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new RanElement('first')], ['logger' => $logger]);
        $built = $pipeline->propertyDatabase;

        $pipeline->propertyDatabase = [];
        $pipeline->propertyDatabase['type'] = [];

        $this->assertArrayHasKey('bool', $built['type']);
        $this->assertSame($built, $pipeline->propertyDatabase);
        $this->assertCount(1, self::warningsNaming($logger, "'propertyDatabase'"));
    }

    /**
     * Nor is a property the Pipeline keeps to itself set from outside.
     */
    public function testNoOtherPropertyItDeclaresIsSet()
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new RanElement('first')], ['logger' => $logger]);

        foreach (['deprecatedDataKeys', 'deprecatedDataKeysLogged'] as $name) {
            $pipeline->{$name} = ['other' => 'first'];
            $this->assertCount(1, self::warningsNaming($logger, "'{$name}'"), $name);
        }
        $this->assertSame(['first'], self::ran($pipeline));
    }

    /**
     * The warnings a logger kept that name the text given.
     *
     * @return array<string>
     */
    private static function warningsNaming(Logger $logger, string $text): array
    {
        return array_values(array_filter(
            $logger->warnings,
            function (string $message) use ($text) {
                return strpos($message, $text) !== false;
            }
        ));
    }

    /**
     * A logger that keeps the message of every entry, and of every warning
     * apart.
     */
    private static function keepingLogger(): Logger
    {
        return new class ('trace') extends Logger {
            /** @var array<string> */
            public array $messages = [];

            /** @var array<string> */
            public array $warnings = [];

            public function logInternal(array $log): void
            {
                $this->messages[] = $log['message'];
                if ($log['level'] === 'warning') {
                    $this->warnings[] = $log['message'];
                }
            }
        };
    }
}
