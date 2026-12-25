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

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\ElementDataDictionary;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use PHPUnit\Framework\TestCase;

class ProvidingElement extends FlowElement
{
    public function __construct(string $dataKey)
    {
        parent::__construct();
        $this->dataKey = $dataKey;
    }

    public function processInternal(FlowData $flowData): void
    {
        $flowData->setElementData(new ElementDataDictionary($this, [
            'named' => new AspectPropertyValue(null, 'provided'),
            'other' => new AspectPropertyValue(null, 'unchanged'),
        ]));
    }
}

class SharingElement extends FlowElement
{
    /** @var array<string> */
    private array $shared;

    /** @var array<string, bool|\Throwable> */
    public array $results = [];

    /**
     * @param array<string> $shared
     */
    public function __construct(string $dataKey, array $shared)
    {
        parent::__construct();
        $this->dataKey = $dataKey;
        $this->shared = $shared;
    }

    public function getSharedDataKeys(): array
    {
        return $this->shared;
    }

    public function processInternal(FlowData $flowData): void
    {
        $this->results['set'] = $flowData->setValue(
            'source',
            'Named',
            new AspectPropertyValue(null, 'set')
        );
    }
}

class ReadingElement extends FlowElement
{
    public ?AspectPropertyValue $read = null;

    public function __construct()
    {
        parent::__construct();
        $this->dataKey = 'reader';
    }

    public function processInternal(FlowData $flowData): void
    {
        $this->read = $flowData->get('source')->get('named');
    }
}

/**
 * A Flow Element may write named Properties of the Element Data another
 * Flow Element added, where it shares that data, as the Element Data
 * section of thread-safety.md in the Pipeline specification describes.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/thread-safety.md#element-data
 */
class SharedDataKeysTests extends TestCase
{
    public function testAnElementSharesNoDataKeyByDefault(): void
    {
        $this->assertSame([], (new FlowElement())->getSharedDataKeys());
    }

    public function testAValueSetByASharingElementIsReadInPlaceOfTheOneAdded(): void
    {
        $sharing = new SharingElement('sharing', ['source']);
        $reading = new ReadingElement();
        $flowData = self::processed([
            new ProvidingElement('source'),
            $sharing,
            $reading,
        ]);

        $this->assertSame([], $flowData->errors);
        $this->assertTrue($sharing->results['set']);
        $this->assertSame('set', $reading->read->value);
        $data = $flowData->get('source');
        $this->assertSame('set', $data->get('named')->value);
        $this->assertSame('set', $data->get('NAMED')->value);
        $this->assertSame('set', $data->named->value);
        $this->assertSame('unchanged', $data->get('other')->value);
    }

    public function testTheSetValueIsInTheDataAsADictionary(): void
    {
        $flowData = self::processed([
            new ProvidingElement('source'),
            new SharingElement('sharing', ['source']),
        ]);

        $dictionary = $flowData->get('source')->asDictionary();

        $this->assertSame('set', $dictionary['named']->value);
        $this->assertSame('unchanged', $dictionary['other']->value);
        $this->assertCount(2, $dictionary);
    }

    public function testTheSharedKeyIsMatchedWithoutRegardToCase(): void
    {
        $sharing = new SharingElement('sharing', ['SOURCE']);
        $flowData = self::processed([
            new ProvidingElement('source'),
            $sharing,
        ]);

        $this->assertSame([], $flowData->errors);
        $this->assertTrue($sharing->results['set']);
    }

    public function testSettingAValueWhereThereIsNoDataDoesNothing(): void
    {
        $sharing = new SharingElement('sharing', ['source']);
        $flowData = self::processed([$sharing]);

        $this->assertSame([], $flowData->errors);
        $this->assertFalse($sharing->results['set']);
        $this->assertNull($flowData->tryGet('source'));
    }

    public function testAnElementThatNeitherProvidesNorSharesTheDataCannotSetAValue(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::pipeline([
            new ProvidingElement('source'),
            new SharingElement('sharing', []),
        ], $logger)->createFlowData();
        $flowData->pipeline->suppressProcessExceptions = true;
        $flowData->process();

        $this->assertArrayHasKey('sharing', $flowData->errors);
        $this->assertStringContainsString(
            "'source'",
            $flowData->errors['sharing']->getMessage()
        );
        $this->assertSame('provided', $flowData->get('source')->get('named')->value);
    }

    public function testNoValueCanBeSetWhenNoElementIsProcessing(): void
    {
        $flowData = self::processed([new ProvidingElement('source')]);

        $this->expectException(\Exception::class);
        $flowData->setValue('source', 'named', new AspectPropertyValue(null, 'late'));
    }

    public function testASharingElementWritesWithoutAWarning(): void
    {
        $logger = self::keepingLogger();
        self::processed([
            new ProvidingElement('source'),
            new SharingElement('sharing', ['source']),
        ], $logger);

        $this->assertSame([], $logger->warnings);
    }

    public function testTheSharedDataIsFinishedAgainOnceTheSharingElementHasProcessed(): void
    {
        $logger = self::keepingLogger();
        $flowData = self::processed([
            new ProvidingElement('source'),
            new SharingElement('sharing', ['source']),
        ], $logger);

        $flowData->get('source')->setPropertyValue(
            'named',
            new AspectPropertyValue(null, 'after')
        );

        $this->assertSame('after', $flowData->get('source')->get('named')->value);
        $this->assertCount(1, $logger->warnings);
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

    /**
     * @param array<FlowElement> $elements
     */
    private static function pipeline(array $elements, ?Logger $logger = null): Pipeline
    {
        return new Pipeline($elements, [
            'logger' => $logger ?? new Logger(null),
            'suppressProcessExceptions' => true,
        ]);
    }

    /**
     * @param array<FlowElement> $elements
     */
    private static function processed(array $elements, ?Logger $logger = null): FlowData
    {
        $flowData = self::pipeline($elements, $logger)->createFlowData();
        $flowData->process();

        return $flowData;
    }
}
