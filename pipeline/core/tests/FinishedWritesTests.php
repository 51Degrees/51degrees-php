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
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\tests\PhpMessage;
use PHPUnit\Framework\TestCase;

/**
 * Accepts the User-Agent and adds ElementData holding its data key.
 */
class AddingElement extends FlowElement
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
 * Sets a field of the ElementData under another key.
 */
class WritingElement extends FlowElement
{
    private string $target;

    public function __construct(string $dataKey, string $target)
    {
        parent::__construct();
        $this->dataKey = $dataKey;
        $this->target = $target;
    }

    public function processInternal(FlowData $flowData): void
    {
        $flowData->get($this->target)->written = $this->dataKey;
    }
}

/**
 * Adding Evidence, ElementData or an error to a FlowData once processing
 * has finished still takes effect, with one warning for each kind of write,
 * and processing it again throws. ElementData is meant to be written only
 * by the FlowElements that write it, while they process, so a write
 * through it once they have finished is kept with one warning for each
 * class and name.
 */
class FinishedWritesTests extends TestCase
{
    private const FINISHED = 'has finished processing';

    public function testAddingEvidenceToAFinishedFlowDataIsKeptWithAWarning(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::pipeline([new AddingElement('first')], $logger)->createFlowData();
        $flowData->evidence->set('header.user-agent', 'before');
        $flowData->process();

        $flowData->evidence->set('header.user-agent', 'after');
        $this->assertSame('after', $flowData->evidence->get('header.user-agent'));
        $flowData->evidence->setArray(['header.user-agent' => 'again']);
        $this->assertSame('again', $flowData->evidence->get('header.user-agent'));

        $this->assertCount(1, self::warnings($logger));
    }

    public function testAddingElementDataToAFinishedFlowDataIsKeptWithAWarning(): void
    {
        $logger = self::keepingLogger();
        $element = new AddingElement('first');
        $flowData = self::processed([$element], $logger);

        $added = new ElementDataDictionary(new AddingElement('late'), []);
        $flowData->setElementData($added);

        $this->assertSame($added, $flowData->get('late'));
        $this->assertCount(1, self::warnings($logger));
    }

    public function testAddingAnErrorToAFinishedFlowDataIsKeptWithAWarning(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::processed([new AddingElement('first')], $logger);

        $flowData->setError('first', new \Exception('late'));

        $this->assertSame('late', $flowData->errors['first']->getMessage());
        $this->assertCount(1, self::warnings($logger));
    }

    public function testAFinishedFlowDataIsNotProcessedAgain(): void
    {
        $flowData = self::processed([new AddingElement('first')]);

        $this->expectExceptionMessage('FlowData already processed');
        $flowData->process();
    }

    public function testElementDataKeepsAWriteOnceItsFlowElementHasFinished(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::processed([new AddingElement('first')], $logger);

        $flowData->get('first')->written = 'after';

        $this->assertSame('after', $flowData->get('first')->written);
        $this->assertCount(1, self::warnings($logger));
        $this->assertStringContainsString("'written'", self::warnings($logger)[0]);
    }

    public function testAWriteByALaterFlowElementIsKeptWithAWarning(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::processed([
            new AddingElement('first'),
            new WritingElement('later', 'first'),
        ], $logger);

        $this->assertSame([], $flowData->errors);
        $this->assertSame('later', $flowData->get('first')->written);
        $this->assertCount(1, self::warnings($logger));
    }

    public function testFlowElementsThatShareAKeyEachWriteItInTurn(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::processed([
            new AddingElement('shared'),
            new WritingElement('shared', 'shared'),
        ], $logger);

        $this->assertSame([], $flowData->errors);
        $this->assertSame('shared', $flowData->get('shared')->written);
        $this->assertSame([], self::warnings($logger));
    }

    public function testElementDataTheCallerAddsKeepsAWriteOnceProcessingHasFinished(): void
    {
        $logger = self::keepingLogger();
        $caller = new AddingElement('caller');
        $flowData = self::pipeline([new AddingElement('first')], $logger)->createFlowData();
        $data = new ElementDataDictionary($caller, []);
        $flowData->setElementData($data);
        $data->before = true;
        $flowData->process();

        $data->after = true;

        $this->assertTrue($data->after);
    }

    public function testASecondWriteToAPropertyOnceFinishedIsKeptWithOneWarning(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::processed([
            new AddingElement('shared'),
            new WritingElement('shared', 'shared'),
        ], $logger);

        $flowData->get('shared')->written = 'after';
        $flowData->get('shared')->written = 'again';

        $this->assertSame('again', $flowData->get('shared')->written);
        $this->assertCount(1, self::warnings($logger));
    }

    public function testSettingTheDataArrayOfAFinishedFlowDataIsKept(): void
    {
        $element = new AddingElement('first');
        $flowData = self::processed([$element]);

        $flowData->data = ['other' => new ElementDataDictionary($element, [])];

        $this->assertSame(['other'], array_keys($flowData->data));
    }

    public function testSettingAPropertyOfAFinishedFlowDataIsKeptWithAWarning(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::processed([new AddingElement('first')], $logger);

        self::setNew($flowData, 'first', 'after');
        self::setNew($flowData, 'other', 'another');

        $this->assertSame('after', $flowData->first);
        $this->assertSame('another', $flowData->other);
        $this->assertSame('first', $flowData->get('first')->value);
        $this->assertCount(1, self::warnings($logger));

        $another = $flowData->pipeline->createFlowData();
        $another->process();
        self::setNew($another, 'first', 'after');

        $this->assertSame('after', $another->first);
        $this->assertCount(1, self::warnings($logger), 'Once for the Pipeline');
    }

    public function testSettingAPropertyFirstSetBeforeProcessingGivesNoWarning(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::pipeline([new AddingElement('first')], $logger)->createFlowData();

        self::setNew($flowData, 'other', 'before');
        $flowData->process();

        $this->assertSame('before', $flowData->other);

        $flowData->other = 'after';

        $this->assertSame('after', $flowData->other);
        $this->assertSame([], self::warnings($logger));
    }

    public function testTheErrorsOfAFinishedFlowDataCanBeSet(): void
    {
        $flowData = self::processed([new AddingElement('first')]);

        $flowData->errors = ['late' => new \Exception('late')];
        $flowData->errors['later'] = new \Exception('later');

        $this->assertSame(['late', 'later'], array_keys($flowData->errors));
    }

    public function testTheContentsOfFinishedElementDataCanBeSet(): void
    {
        $flowData = self::processed([new AddingElement('first')]);

        $flowData->get('first')->contents['value'] = 'changed';
        $this->assertSame(['value' => 'changed'], $flowData->get('first')->contents);

        $flowData->get('first')->contents = ['value' => 'after'];
        $this->assertSame(['value' => 'after'], $flowData->get('first')->contents);
    }

    /**
     * Sets a property the FlowData doesn't have yet, which PHP 8.2 and later
     * report as deprecated.
     */
    private static function setNew(FlowData $flowData, string $name, string $value): void
    {
        PhpMessage::take(
            static function () use ($flowData, $name, $value): void {
                $flowData->{$name} = $value;
            },
            $message,
            E_DEPRECATED
        );
    }

    /**
     * The warnings the logger kept about a write once processing finished.
     *
     * @return array<int, string>
     */
    private static function warnings(Logger $logger): array
    {
        return array_values(array_filter(
            $logger->warnings,
            function (string $message) {
                return strpos($message, self::FINISHED) !== false;
            }
        ));
    }

    /**
     * A logger that keeps the message of every warning.
     */
    private static function keepingLogger(): Logger
    {
        return new class ('warning') extends Logger {
            /** @var array<string> */
            public array $warnings = [];

            public function logInternal(array $log): void
            {
                if ($log['level'] === 'warning') {
                    $this->warnings[] = $log['message'];
                }
            }
        };
    }

    private static function pipeline(array $elements, ?Logger $logger = null): Pipeline
    {
        return new Pipeline($elements, [
            'logger' => $logger ?? new Logger(null),
            'suppressProcessExceptions' => true,
        ]);
    }

    private static function processed(array $elements, ?Logger $logger = null): FlowData
    {
        $flowData = self::pipeline($elements, $logger)->createFlowData();
        $flowData->process();

        return $flowData;
    }
}
