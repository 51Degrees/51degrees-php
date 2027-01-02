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

namespace fiftyone\pipeline\agentsignature\tests;

use fiftyone\pipeline\agentsignature\Parsing\SfBytes;
use fiftyone\pipeline\agentsignature\Parsing\SfDecimal;
use fiftyone\pipeline\agentsignature\Parsing\SfItem;
use fiftyone\pipeline\agentsignature\Parsing\SfMember;
use fiftyone\pipeline\agentsignature\Parsing\SfToken;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldParser;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The parser against the structured field conformance suite of the IETF
 * HTTP working group, for the Dictionary and Item forms the three headers
 * use. A case that must fail is refused, a case that can fail is either
 * refused or read as the suite gives it, a case that needs a type the
 * parser does not implement, being a Date or a Display String, is refused,
 * and every other case is read exactly as the suite gives it.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#rebuilding-the-signature-base
 */
class StructuredFieldTests extends TestCase
{
    private const FILES = [
        'binary.json', 'boolean.json', 'dictionary.json', 'examples.json',
        'item.json', 'key-generated.json', 'number.json', 'param-dict.json',
        'string-generated.json', 'string.json', 'token-generated.json',
        'token.json',
    ];

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (self::FILES as $file) {
            $json = (string) file_get_contents(__DIR__ . '/fixtures/structured-field-tests/' . $file);
            foreach ((array) json_decode($json, true) as $case) {
                if (!in_array($case['header_type'], ['dictionary', 'item'], true)) {
                    continue;
                }
                $case['file'] = $file;
                $cases[$file . ' / ' . $case['name']] = [$case];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testTheParserReadsEachCaseAsTheSuiteGivesIt(array $case): void
    {
        $raw = implode(', ', (array) $case['raw']);
        $parsed = $case['header_type'] === 'dictionary'
            ? StructuredFieldParser::parseDictionary($raw)
            : StructuredFieldParser::parseItem($raw);
        $unsupported = isset($case['expected']) &&
            self::needsUnsupportedType($case['expected']);

        if (!empty($case['must_fail']) || $unsupported) {
            $this->assertNull($parsed, $raw);

            return;
        }
        if (!empty($case['can_fail']) && $parsed === null) {
            $this->assertNull($parsed);

            return;
        }
        $this->assertNotNull($parsed, $raw);
        $actual = $case['header_type'] === 'dictionary'
            ? self::dictionary($parsed)
            : self::item($parsed);
        $this->assertEquals(self::expected($case['expected'], $case['header_type']), $actual, $raw);
    }

    public function testTheSerializerWritesTheStrictForm(): void
    {
        $dictionary = StructuredFieldParser::parseDictionary(
            'sig1=("@authority"   "signature-agent";key="a" );created=1; keyid="k";x=?1;d=1.50;b=:AAA=:'
        );

        $this->assertSame(
            '("@authority" "signature-agent";key="a");created=1;keyid="k";x;d=1.5;b=:AAA=:',
            StructuredFieldSerializer::member($dictionary['sig1'])
        );
    }

    public function testAnItemIsWrittenByName(): void
    {
        $dictionary = StructuredFieldParser::parseDictionary('a="x";b;c=1');

        $this->assertSame('"x";b;c=1', StructuredFieldSerializer::itemByName($dictionary['a']->item));
    }

    /**
     * @param mixed $expected
     */
    private static function needsUnsupportedType($expected): bool
    {
        if (is_array($expected)) {
            if (isset($expected['__type'])) {
                return in_array($expected['__type'], ['date', 'displaystring'], true);
            }
            foreach ($expected as $member) {
                if (self::needsUnsupportedType($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, SfMember> $dictionary
     * @return array<int, array{0: string, 1: mixed}>
     */
    private static function dictionary(array $dictionary): array
    {
        $result = [];
        foreach ($dictionary as $key => $member) {
            $result[] = [(string) $key, self::member($member)];
        }

        return $result;
    }

    /**
     * @return mixed
     */
    private static function member(SfMember $member)
    {
        if ($member->isInnerList) {
            return [array_map([self::class, 'item'], $member->innerList), self::parameters($member->parameters)];
        }

        return self::item($member->item);
    }

    /**
     * @return array{0: mixed, 1: array<int, array{0: string, 1: mixed}>}
     */
    private static function item(SfItem $item): array
    {
        return [self::bare($item->value), self::parameters($item->parameters)];
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array<int, array{0: string, 1: mixed}>
     */
    private static function parameters(array $parameters): array
    {
        $result = [];
        foreach ($parameters as $name => $value) {
            $result[] = [(string) $name, self::bare($value)];
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function bare($value)
    {
        if ($value instanceof SfToken) {
            return ['token', $value->value];
        }
        if ($value instanceof SfBytes) {
            return ['binary', bin2hex($value->bytes)];
        }
        if ($value instanceof SfDecimal) {
            return ['decimal', round((float) $value->text, 3)];
        }

        return $value;
    }

    /**
     * The suite's expected value in the form the parsed value is given.
     *
     * @param mixed $expected
     * @return mixed
     */
    private static function expected($expected, string $type)
    {
        if ($type === 'dictionary') {
            $result = [];
            foreach ($expected as [$key, $value]) {
                $result[] = [$key, self::expectedMember($value)];
            }

            return $result;
        }

        return self::expectedItem($expected);
    }

    /**
     * @param array<int, mixed> $member
     * @return mixed
     */
    private static function expectedMember(array $member)
    {
        if (is_array($member[0]) && !isset($member[0]['__type'])) {
            return [array_map([self::class, 'expectedItem'], $member[0]), self::expectedParameters($member[1])];
        }

        return self::expectedItem($member);
    }

    /**
     * @param array<int, mixed> $item
     * @return array{0: mixed, 1: array<int, array{0: string, 1: mixed}>}
     */
    private static function expectedItem(array $item): array
    {
        return [self::expectedBare($item[0]), self::expectedParameters($item[1])];
    }

    /**
     * @param array<int, array{0: string, 1: mixed}> $parameters
     * @return array<int, array{0: string, 1: mixed}>
     */
    private static function expectedParameters(array $parameters): array
    {
        $result = [];
        foreach ($parameters as [$name, $value]) {
            $result[] = [$name, self::expectedBare($value)];
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function expectedBare($value)
    {
        if (is_array($value) && ($value['__type'] ?? null) === 'token') {
            return ['token', $value['value']];
        }
        if (is_array($value) && ($value['__type'] ?? null) === 'binary') {
            return ['binary', bin2hex(self::base32($value['value']))];
        }
        if (is_float($value)) {
            return ['decimal', round($value, 3)];
        }

        return $value;
    }

    private static function base32(string $text): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(rtrim($text, '=')) as $character) {
            if ($character === '') {
                continue;
            }
            $bits .= str_pad(decbin((int) strpos($alphabet, $character)), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr((int) bindec($byte));
            }
        }

        return $bytes;
    }
}
