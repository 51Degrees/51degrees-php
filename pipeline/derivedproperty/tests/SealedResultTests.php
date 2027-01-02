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

namespace fiftyone\pipeline\derivedproperty\tests;

use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\JsonBundlerElement;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\SequenceElement;
use fiftyone\pipeline\derivedproperty\DerivedPropertyElement;
use fiftyone\pipeline\derivedproperty\DerivedPropertyElementBuilder;
use fiftyone\pipeline\derivedproperty\DerivedScript;
use fiftyone\pipeline\derivedproperty\Missing;
use fiftyone\pipeline\derivedproperty\tests\classes\SharedFolder;
use PHPUnit\Framework\TestCase;

/**
 * This element can't redeem a sealed Human Confidence result. On a request
 * that carries one, HumanConfidence is Medium and HumanConfidenceSource has
 * no value, with the message that says why, never the High or Low the
 * script works out, and never a source the element chose. Other requests are
 * unchanged.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#where-the-sealed-result-is-not-redeemed
 */
class SealedResultTests extends TestCase
{
    private const SEALED = 'SEALED-RESULT-abcdefghijklmnopqrstuvwxyz0123456789';

    /** A script that writes HumanConfidenceSource itself. */
    private const SOURCE_SCRIPT = "Format: 1\nName: HumanConfidenceSource\nVersion: 1.0.0\n" .
        "Output:\n  Name: HumanConfidenceSource\n  Description: A demonstration.\n" .
        "  ValueType: string\n  IsList: false\nRules:\n  - Else: \"Mine\"\n";

    /** The specification's message: Nothing in the Pipeline redeems. */
    private const NOTHING_REDEEMS =
        'No value: nothing in the Pipeline redeems the sealed result. Add a Cloud Request Engine with a License Key valid for Human Confidence, as the package documentation shows.';

    private static function script(string $name): DerivedScript
    {
        return (new DerivedPropertyElementBuilder())
            ->addBuiltInScript($name)
            ->build()
            ->getScripts()[0];
    }

    /**
     * Every case of the shared HumanConfidence cases whose answer is High
     * or Low, by name, with its answer and source properties.
     *
     * @return array<string, array{0: string, 1: mixed}>
     */
    private static function highAndLowCases(): array
    {
        $file = SharedFolder::path() . DIRECTORY_SEPARATOR . 'tests' .
            DIRECTORY_SEPARATOR . 'HumanConfidence.cases.yaml';
        $cases = [];
        foreach (Missing::key(SharedFolder::read($file), 'Cases') as $case) {
            $value = Missing::key(Missing::key($case, 'Expect'), 'Value');
            if ($value === 'High' || $value === 'Low') {
                $cases[(string) Missing::key($case, 'Name')] = [$value, Missing::key($case, 'Properties')];
            }
        }

        return $cases;
    }

    /**
     * Runs the scripts after source elements giving a case's properties,
     * with the Evidence given, where exceptions aren't suppressed. With
     * `$cloudRequestEngine`, the Pipeline also holds an element with the
     * Cloud Request Engine's element data key, which makes no request.
     *
     * @param array<DerivedScript> $scripts
     * @param mixed $properties
     * @param array<string, string> $evidence
     */
    private static function process(
        array $scripts,
        $properties,
        array $evidence,
        bool $cloudRequestEngine = false,
        bool $json = false
    ): FlowData {
        $builder = new PipelineBuilder([
            'addJavaScriptBuilder' => false,
            'useSetHeaderProperties' => false,
            'suppressProcessExceptions' => false,
        ]);
        if ($json) {
            $builder->add(new SequenceElement());
        }
        foreach (SharedCasesTests::sources($scripts[0], $properties) as $source) {
            $builder->add($source);
        }
        if ($cloudRequestEngine) {
            $builder->add(new class () extends FlowElement {
                public string $dataKey = 'cloud-response';
            });
        }
        $builder->add(new DerivedPropertyElement([], $scripts));
        if ($json) {
            $builder->add(new JsonBundlerElement());
        }
        $flowData = $builder->build()->createFlowData();
        foreach ($evidence as $key => $value) {
            $flowData->evidence->set($key, $value);
        }
        $flowData->process();

        return $flowData;
    }

    /**
     * @return array<string, mixed> each derived property's value, or its
     *   no value message, by lower case name
     */
    private static function values(FlowData $flowData): array
    {
        return array_map(
            static fn ($value) => $value->hasValue ? $value->value : $value->noValueMessage,
            $flowData->get(DerivedPropertyElement::DATA_KEY)->asDictionary()
        );
    }

    public function testEveryHighAndLowCaseGivesMediumAndNoSourceWithASealedResult(): void
    {
        $script = self::script('HumanConfidence');
        $cases = self::highAndLowCases();
        $this->assertContains('High', array_column($cases, 0));
        $this->assertContains('Low', array_column($cases, 0));

        foreach ($cases as $name => [$expected, $properties]) {
            $without = self::process([$script], $properties, []);
            $this->assertSame(['humanconfidence' => $expected], self::values($without), $name);

            foreach (['query.humanconfidence', 'Query.HumanConfidence', 'QUERY.HUMANCONFIDENCE'] as $key) {
                $flowData = self::process([$script], $properties, [$key => self::SEALED]);
                $this->assertSame([], $flowData->errors, "$name $key");
                $this->assertSame(
                    ['humanconfidence' => 'Medium', 'humanconfidencesource' => self::NOTHING_REDEEMS],
                    self::values($flowData),
                    "$name $key"
                );
                $this->assertSame('Medium', $flowData->derived->humanconfidence->value, "$name $key");
                $this->assertFalse($flowData->derived->HumanConfidenceSource->hasValue, "$name $key");
            }
        }
    }

    public function testARequestWithoutASealedResultIsUnchanged(): void
    {
        $script = self::script('HumanConfidence');
        $requests = [
            'an empty one' => ['query.humanconfidence' => ''],
            'one under a header' => ['header.humanconfidence' => self::SEALED],
            'one under a cookie' => ['cookie.humanconfidence' => self::SEALED],
            'one with no prefix' => ['humanconfidence' => self::SEALED],
        ];
        foreach (self::highAndLowCases() as $name => [$expected, $properties]) {
            foreach ($requests as $request => $evidence) {
                $flowData = self::process([$script], $properties, $evidence);
                $this->assertSame(['humanconfidence' => $expected], self::values($flowData), "$name $request");
            }
        }
    }

    /**
     * A query.humanconfidence that is only white space, as .NET's
     * String.IsNullOrWhiteSpace sees it, carries no sealed result, so the
     * script's own answer is given. A real sealed result still gives Medium
     * and no source.
     */
    public function testABlankHumanConfidenceIsNotASealedResult(): void
    {
        $script = self::script('HumanConfidence');
        $blanks = [
            'one space' => ' ',
            'a tab and a space' => "\t ",
            'other Unicode white space' => "\u{00A0}\u{2003}\u{3000}\u{0085}\u{2028}",
        ];
        foreach (self::highAndLowCases() as $name => [$expected, $properties]) {
            foreach ($blanks as $blank => $value) {
                $flowData = self::process([$script], $properties, ['query.humanconfidence' => $value]);
                $this->assertSame([], $flowData->errors, "$name $blank");
                $this->assertSame(['humanconfidence' => $expected], self::values($flowData), "$name $blank");
            }
            $sealed = self::process([$script], $properties, ['query.humanconfidence' => self::SEALED]);
            $this->assertSame(
                ['humanconfidence' => 'Medium', 'humanconfidencesource' => self::NOTHING_REDEEMS],
                self::values($sealed),
                $name
            );
        }
    }

    /**
     * Where the Pipeline has a Cloud Request Engine but this element writes
     * HumanConfidence, nothing redeems the sealed result, so the message is
     * the one for nothing in the Pipeline redeeming it, word for word, and
     * never the one for a recovery period.
     */
    public function testWithACloudRequestEngineTheMessageSaysNothingRedeems(): void
    {
        $script = self::script('HumanConfidence');
        foreach (self::highAndLowCases() as $name => [$expected, $properties]) {
            $flowData = self::process([$script], $properties, ['query.humanconfidence' => self::SEALED], true);
            $this->assertSame([], $flowData->errors, $name);
            $this->assertSame(
                ['humanconfidence' => 'Medium', 'humanconfidencesource' => self::NOTHING_REDEEMS],
                self::values($flowData),
                $name
            );
        }
    }

    /**
     * Each message the element gives is the specification's, character for
     * character.
     */
    public function testTheMessagesAreTheSpecificationsWording(): void
    {
        $this->assertSame(self::NOTHING_REDEEMS, DerivedPropertyElement::MESSAGE_NOTHING_REDEEMS);
    }

    /**
     * The element lists both properties it writes. HumanConfidenceSource is
     * in the element data and the JSON of a request with a sealed result, and
     * in neither on any other request.
     */
    public function testHumanConfidenceSourceIsListedWithHumanConfidence(): void
    {
        $script = self::script('HumanConfidence');
        $properties = (new DerivedPropertyElement([], [$script]))->getProperties();

        $this->assertSame(['humanconfidence', 'humanconfidencesource'], array_keys($properties));
        $source = $properties['humanconfidencesource'];
        $this->assertSame('HumanConfidenceSource', $source['name']);
        $this->assertSame('String', $source['type']);
        $this->assertSame($properties['humanconfidence']['category'], $source['category']);

        $cases = self::highAndLowCases();
        [, $sources] = reset($cases);
        $sealed = self::process([$script], $sources, ['query.humanconfidence' => self::SEALED], json: true);
        foreach ($properties as $name => $property) {
            $this->assertEquals($sealed->derived->get($name), $sealed->derived->get($property['name']), $name);
        }
        $this->assertSame(self::NOTHING_REDEEMS, $sealed->derived->get('HumanConfidenceSource')->noValueMessage);
        $json = $sealed->get('jsonbundler')->json['derived'];
        $this->assertNull($json['humanconfidencesource']);
        $this->assertSame(self::NOTHING_REDEEMS, $json['humanconfidencesourcenullreason']);

        $other = self::process([$script], $sources, [], json: true);
        $this->assertTrue($other->derived->get('HumanConfidence')->hasValue);
        $this->assertSame(
            ['humanconfidence' => $other->derived->get('HumanConfidence')->value],
            $other->get('jsonbundler')->json['derived']
        );
        $this->assertSame(['humanconfidence'], array_keys($other->getWhere('category', $source['category'])));
        $reads = [
            static fn () => $other->derived->get('HumanConfidenceSource'),
            static fn () => $other->derived->humanconfidencesource,
        ];
        foreach ($reads as $read) {
            try {
                $read();
                $this->fail('The read did not throw.');
            } catch (\Exception $e) {
                $this->assertSame(DerivedPropertyElement::MESSAGE_NO_SEALED_RESULT, $e->getMessage());
            }
        }
    }

    /**
     * A script that writes HumanConfidenceSource gives its own metadata.
     */
    public function testAScriptsOwnHumanConfidenceSourceIsListedAsItSays(): void
    {
        $element = (new DerivedPropertyElementBuilder())
            ->addScript('HumanConfidenceSource', self::SOURCE_SCRIPT)
            ->addBuiltInScript('HumanConfidence')
            ->build();

        $this->assertSame(
            'A demonstration.',
            $element->getProperties()['humanconfidencesource']['description']
        );
    }

    /**
     * The value another element's script writes for HumanConfidenceSource is
     * the one given, wherever that element sits.
     */
    public function testAnotherElementsHumanConfidenceSourceIsGiven(): void
    {
        $cases = self::highAndLowCases();
        [, $sources] = reset($cases);
        $humanConfidence = self::script('HumanConfidence');
        $own = static fn (): DerivedPropertyElement => (new DerivedPropertyElementBuilder())
            ->addScript('HumanConfidenceSource', self::SOURCE_SCRIPT)
            ->build();
        foreach ([true, false] as $first) {
            $builder = new PipelineBuilder([
                'addJavaScriptBuilder' => false,
                'useSetHeaderProperties' => false,
            ]);
            foreach (SharedCasesTests::sources($humanConfidence, $sources) as $source) {
                $builder->add($source);
            }
            $elements = [$own(), new DerivedPropertyElement([], [$humanConfidence])];
            foreach ($first ? $elements : array_reverse($elements) as $element) {
                $builder->add($element);
            }
            $flowData = $builder->build()->createFlowData();
            $flowData->process();

            $this->assertSame('Mine', $flowData->derived->get('HumanConfidenceSource')->value);
        }
    }

    public function testAnElementThatWritesNoHumanConfidenceIsUnchanged(): void
    {
        $this->assertSame(
            ['isgdpr'],
            array_keys((new DerivedPropertyElement([], [self::script('IsGdpr')]))->getProperties())
        );
        $script = self::script('IsGdpr');
        $without = self::process([$script], null, []);
        $with = self::process([$script], null, ['query.humanconfidence' => self::SEALED]);
        $this->assertSame(['isgdpr'], array_keys(self::values($with)));
        $this->assertSame(self::values($without), self::values($with));
    }
}
