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
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\JavascriptBuilderElement;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\tests\classes\ErrorFlowData;
use fiftyone\pipeline\core\tests\classes\TypedMagicElementData;
use fiftyone\pipeline\core\tests\classes\UntypedMagicElementData;
use PHPUnit\Framework\TestCase;

/**
 * Adds ElementData holding one value under its Data Key.
 */
class ValueElement extends FlowElement
{
    public function __construct(string $dataKey)
    {
        parent::__construct();
        $this->dataKey = $dataKey;
    }

    public function getEvidenceKeyFilter(): EvidenceKeyFilter
    {
        return new BasicListEvidenceKeyFilter(['header.user-agent']);
    }

    public function processInternal(FlowData $flowData): void
    {
        $flowData->setElementData(new ElementDataDictionary($this, [
            'value' => $this->dataKey,
        ]));
    }
}

/**
 * Accepts only 'header.User-Agent' in that letter case, and keeps the
 * value it was given.
 */
class OwnLetterCaseElement extends FlowElement
{
    public string $dataKey = 'own';

    public function filterEvidenceKey(string $key): bool
    {
        return $key === 'header.User-Agent';
    }

    public function processInternal(FlowData $flowData): void
    {
        $flowData->setElementData(new ElementDataDictionary($this, [
            'ua' => $flowData->evidence->get('header.User-Agent'),
        ]));
    }
}

/**
 * Code written for the 4.5 releases keeps loading and running, with a
 * warning where it does something the Pipeline now advises against.
 */
class EarlierReleaseCodeTests extends TestCase
{
    public function testElementDataWithItsOwnUntypedMagicMethodsLoads(): void
    {
        $data = new UntypedMagicElementData(new ValueElement('untyped'));

        $data->name = 'set';
        $this->assertTrue(isset($data->name));
        $this->assertSame('set', $data->name);
        unset($data->name);
        $this->assertFalse(isset($data->name));
    }

    public function testElementDataWithItsOwnTypedMagicMethodsLoads(): void
    {
        $data = new TypedMagicElementData(new ValueElement('typed'), ['a' => 1]);

        $data->name = 'set';
        $this->assertTrue(isset($data->name));
        $this->assertSame('set', $data->extra('name'));
        unset($data->name);
        $this->assertFalse(isset($data->name));
        $this->assertSame(1, $data->get('a'));
    }

    /**
     * Setting suppressProcessExceptions once the Pipeline is built takes
     * effect, so the error is kept rather than thrown, and one warning is
     * logged however often it is set.
     */
    public function testSuppressProcessExceptionsSetAfterBuildIsUsed(): void
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ErrorFlowData()], ['logger' => $logger]);

        $pipeline->suppressProcessExceptions = true;
        $pipeline->suppressProcessExceptions = true;

        $this->assertTrue($pipeline->suppressProcessExceptions);
        $flowData = $pipeline->createFlowData();
        $flowData->process();
        $this->assertArrayHasKey('error', $flowData->errors);
        $this->assertSame(
            'Something went wrong',
            $flowData->errors['error']->getMessage()
        );
        $this->assertCount(1, self::warningsNaming($logger, "'suppressProcessExceptions'"));
    }

    public function testTheLoggerSetAfterBuildIsUsed(): void
    {
        $first = self::keepingLogger();
        $second = self::keepingLogger();
        $pipeline = new Pipeline([new ValueElement('a')], ['logger' => $first]);

        $pipeline->logger = $second;
        $pipeline->log('error', 'to the new logger');

        $this->assertSame($second, $pipeline->logger);
        $this->assertCount(1, self::warningsNaming($first, "'logger'"));
        $this->assertContains('to the new logger', $second->messages);
    }

    public function testAutoCloseElementsSetAfterBuildIsUsed(): void
    {
        $element = new class () extends ValueElement {
            public int $closes = 0;

            public function __construct()
            {
                parent::__construct('closing');
            }

            public function close(): void
            {
                ++$this->closes;
            }
        };
        $pipeline = new Pipeline([$element], []);

        $pipeline->autoCloseElements = false;
        $pipeline->close();

        $this->assertSame(0, $element->closes);
    }

    /**
     * The elements of a built Pipeline do not change, as the specification
     * asks, but replacing the list logs a warning rather than throwing.
     */
    public function testReplacingTheElementsIsLeftWithAWarning(): void
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ValueElement('a')], ['logger' => $logger]);

        $pipeline->flowElements = [];
        $pipeline->flowElementsList = [];

        $this->assertCount(1, $pipeline->flowElements);
        $this->assertCount(1, self::warningsNaming($logger, "'flowElements'"));
        $this->assertCount(1, self::warningsNaming($logger, "'flowElementsList'"));
        $flowData = $pipeline->createFlowData();
        $flowData->process();
        $this->assertSame('a', $flowData->get('a')->get('value'));
    }

    public function testAFilterFunctionOnTheSharedFilterIsLeftWithAWarning(): void
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ValueElement('a')], ['logger' => $logger]);

        $pipeline->getEvidenceKeyFilter()->filterEvidenceKey = function () {
            return false;
        };

        $this->assertTrue(
            $pipeline->getEvidenceKeyFilter()->filterEvidenceKey('header.user-agent')
        );
        $this->assertCount(1, self::warningsNaming($logger, "'filterEvidenceKey'"));
    }

    /**
     * A class of an application's own that gives the JavaScript Builder
     * another filter function has that function used.
     */
    public function testAFilterFunctionOnTheJavascriptBuildersFilterIsUsed(): void
    {
        $builder = new class () extends JavascriptBuilderElement {
            public function getEvidenceKeyFilter(): EvidenceKeyFilter
            {
                $filter = parent::getEvidenceKeyFilter();
                $filter->filterEvidenceKey = static fn (string $key): bool => $key === 'header.x-own';

                return $filter;
            }
        };

        $this->assertTrue($builder->filterEvidenceKey('header.X-Own'));
        $this->assertFalse($builder->filterEvidenceKey('header.host'));
        $this->assertSame(
            ['header.host', 'header.protocol'],
            $builder->getEvidenceKeyFilter()->getVaryKeys()
        );
    }

    /**
     * An element whose own filter compares names in a letter case of its
     * own still gets its Evidence.
     */
    public function testAnElementWithItsOwnLetterCaseGetsItsEvidence(): void
    {
        $pipeline = new Pipeline([new OwnLetterCaseElement()], []);
        $flowData = $pipeline->createFlowData();

        $flowData->evidence->set('header.User-Agent', 'Agent');
        $flowData->process();

        $this->assertSame('Agent', $flowData->get('own')->get('ua'));
    }

    /**
     * A value set on ElementData once its element has finished is kept,
     * with one warning for each class and name.
     */
    public function testAValueSetOnFinishedElementDataIsKept(): void
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ValueElement('a')], ['logger' => $logger]);
        $flowData = $pipeline->createFlowData();
        $flowData->process();

        $data = $flowData->get('a');
        $data->computedOnce = 42;
        $data->computedOnce = 43;

        $this->assertSame(43, $data->computedOnce);
        $this->assertCount(1, self::warningsNaming($logger, "'computedOnce'"));
    }

    /**
     * The contents of ElementDataDictionary and the errors of FlowData are
     * public arrays, so an entry can be changed in place.
     */
    public function testEntriesOfTheContentsAndErrorsCanBeChanged(): void
    {
        $pipeline = new Pipeline([new ValueElement('a')], []);
        $flowData = $pipeline->createFlowData();
        $flowData->process();

        $data = $flowData->get('a');
        $data->contents['added'] = 'entry';
        $flowData->errors['mine'] = new \Exception('kept');

        $this->assertSame('entry', $data->get('added'));
        $this->assertSame('kept', $flowData->errors['mine']->getMessage());
    }

    public function testEvidenceAddedToAFinishedFlowDataIsKept(): void
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ValueElement('a')], ['logger' => $logger]);
        $flowData = $pipeline->createFlowData();
        $flowData->process();

        $flowData->evidence->set('header.user-agent', 'late');

        $this->assertSame('late', $flowData->evidence->get('header.user-agent'));
        $this->assertNotEmpty(self::warningsNaming($logger, 'finished processing'));
    }

    /**
     * A typed getter reads a Property that is not there as the type's
     * empty value, as it did, with one warning for the name.
     */
    public function testATypedGetterReadsAMissingPropertyAsEmpty(): void
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ValueElement('a')], ['logger' => $logger]);
        $flowData = $pipeline->createFlowData();
        $flowData->process();
        $data = $flowData->get('a');

        $this->assertSame('', $data->getAsString('notThere'));
        $this->assertSame(0.0, $data->getAsFloat('notThere'));
        $this->assertSame(0, $data->getAsInteger('notThere'));
        $this->assertCount(1, self::warningsNaming($logger, "'notThere'"));
    }

    /**
     * A typed getter reads a list as earlier releases read it, with one
     * warning for the name.
     */
    public function testATypedGetterReadsAListAsBefore(): void
    {
        $logger = self::keepingLogger();
        $pipeline = new Pipeline([new ValueElement('a')], ['logger' => $logger]);
        $flowData = $pipeline->createFlowData();
        $flowData->process();
        $data = $flowData->get('a');
        $data->contents['list'] = ['x', 'y'];

        $this->assertSame('Array', $data->getAsString('list'));
        $this->assertSame(1, $data->getAsInteger('list'));
        $this->assertCount(1, self::warningsNaming($logger, "'list'"));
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
