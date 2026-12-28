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

use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\Utils;
use PHPUnit\Framework\TestCase;

/**
 * The text of an error is logged as the FlowElements of the Pipeline give it,
 * and the error itself is kept as it is.
 */
class ErrorLogTextTests extends TestCase
{
    /** @var array<string> */
    private array $logged = [];

    /**
     * @param callable(string, ?FlowData): string $text
     */
    private static function element(string $dataKey, callable $text): FlowElement
    {
        $element = new class extends FlowElement {
            /** @var callable */
            public $text;

            public function errorLogText(string $text, ?FlowData $flowData): string
            {
                return ($this->text)($text, $flowData);
            }

            public function processInternal(FlowData $flowData): void
            {
                throw new \RuntimeException('one from ' . $this->dataKey);
            }

            public function close(): void
            {
                throw new \RuntimeException('one not closed');
            }
        };
        $element->dataKey = $dataKey;
        $element->text = $text;

        return $element;
    }

    private function logger(): Logger
    {
        $logged = &$this->logged;

        return new class ($logged) extends Logger {
            /** @var array<string> */
            private array $entries;

            /**
             * @param array<string> $entries
             */
            public function __construct(array &$entries)
            {
                parent::__construct('trace');
                $this->entries = &$entries;
            }

            public function logInternal(array $log): void
            {
                $this->entries[] = $log['message'];
            }
        };
    }

    /** Every element is asked in turn, and one that throws leaves the text as it was. */
    public function testEveryElementIsAskedInTurn(): void
    {
        $given = [];
        $pipeline = new Pipeline([
            self::element('first', static function (string $text, ?FlowData $flowData) use (&$given): string {
                $given[] = $flowData;

                return str_replace('one', 'two', $text);
            }),
            self::element('second', static function (): string {
                throw new \LogicException('No text.');
            }),
            self::element('third', static fn (string $text): string => str_replace('two', 'three', $text)),
        ], ['logger' => $this->logger(), 'suppressProcessExceptions' => true]);

        $flowData = $pipeline->createFlowData()->process();

        $this->assertSame([
            "Error occurred during processing of first. \nthree from first",
            "Error occurred during processing of second. \nthree from second",
            "Error occurred during processing of third. \nthree from third",
        ], $this->logged);
        $this->assertSame([$flowData, $flowData, $flowData], $given);
        $this->assertSame('one from first', $flowData->errors['first']->getMessage());
    }

    /** The message of several errors under one key goes through the elements too. */
    public function testTheMessageOfSeveralErrorsIsGivenToTheElements(): void
    {
        $flowData = (new Pipeline([
            self::element('first', static fn (string $text): string => str_replace('one', 'two', $text)),
        ], ['suppressProcessExceptions' => true]))->createFlowData()->process();
        $flowData->setError('first', new \RuntimeException('one more'));

        $this->assertSame("two from first\ntwo more", $flowData->errors['first']->getMessage());
        $this->assertSame('one from first', $flowData->errors['first']->errors[0]->getMessage());
    }

    /**
     * The text of each error under a key comes from the elements, and so does
     * that of an error the application put there itself.
     */
    public function testTheTextOfEachErrorIsGivenToTheElements(): void
    {
        $flowData = (new Pipeline([
            self::element('first', static fn (string $text): string => "({$text})"),
        ], ['suppressProcessExceptions' => true]))->createFlowData();
        foreach (['a', 'b', 'c'] as $text) {
            $flowData->setError('key', new \RuntimeException($text));
        }
        $this->assertSame("(a)\n(b)\n(c)", $flowData->errors['key']->getMessage());

        $flowData->errors['key'] = new \RuntimeException('own');
        $flowData->setError('key', new \RuntimeException('d'));
        $this->assertSame("(own)\n(d)", $flowData->errors['key']->getMessage());
    }

    /** The entry about a generated URL that isn't valid has the URL as the elements give it. */
    public function testAUrlThatIsNotValidIsGivenToTheElements(): void
    {
        $pipeline = (new PipelineBuilder([
            'javascriptBuilderSettings' => ['endpoint' => '/json'],
            'suppressProcessExceptions' => true,
        ]))
            ->addLogger($this->logger())
            ->add(self::element('first', static fn (string $text): string => str_replace('one', 'two', $text)))
            ->build();
        $flowData = $pipeline->createFlowData();
        $flowData->evidence->set('header.host', 'not one host');
        $flowData->process();

        $entries = array_values(array_filter(
            $this->logged,
            static fn (string $entry): bool => strpos($entry, 'The generated URL') === 0
        ));
        $this->assertCount(1, $entries);
        $this->assertStringContainsString('not two host', $entries[0]);
        $this->assertStringNotContainsString('not one host', $entries[0]);
    }

    /** In the web integration, an element that throws when it is asked for a text changes nothing. */
    public function testAnElementThatThrowsWhenAskedDoesNotFailAWebRequest(): void
    {
        foreach ([\LogicException::class, \TypeError::class] as $type) {
            $this->logged = [];
            $pipeline = new Pipeline([
                self::element('first', static function () use ($type): string {
                    throw new $type('No text.');
                }),
            ], ['logger' => $this->logger(), 'suppressProcessExceptions' => true]);

            $flowData = Utils::processWebRequest($pipeline);

            $this->assertSame(["Error occurred during processing of first. \none from first"], $this->logged);
            $this->assertSame(['first'], array_keys($flowData->errors));
        }
    }

    /** An element that changes nothing gives the text as it is. */
    public function testTheTextIsUnchangedByDefault(): void
    {
        $this->assertSame('one', (new FlowElement())->errorLogText('one', null));
    }

    /** The entry about an element that does not close goes through the elements too. */
    public function testAnElementThatDoesNotCloseIsAskedToo(): void
    {
        $builder = new PipelineBuilder(['logger' => $this->logger()]);
        $close = new \ReflectionMethod(PipelineBuilder::class, 'closeBuilt');
        if (PHP_VERSION_ID < 80100) {
            $close->setAccessible(true);
        }
        $close->invoke($builder, [
            self::element('first', static fn (string $text, ?FlowData $flowData): string =>
                $flowData === null ? str_replace('one', 'two', $text) : $text),
        ]);

        $this->assertCount(1, $this->logged);
        $this->assertStringEndsWith(': two not closed', $this->logged[0]);
    }
}
