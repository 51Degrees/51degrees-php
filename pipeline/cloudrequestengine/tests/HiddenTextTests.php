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

namespace fiftyone\pipeline\cloudrequestengine\tests;

use fiftyone\pipeline\cloudrequestengine\HiddenText;
use PHPUnit\Framework\TestCase;

/**
 * The License Key is hidden in any text, however the text writes it, and in a
 * failure.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md
 */
final class HiddenTextTests extends TestCase
{
    private const KEY = 'SECRET+KEY/1=';

    /** The key in each way a text can write it. */
    public function testTheKeyIsHiddenHoweverItIsWritten(): void
    {
        foreach ([
            'SECRET+KEY/1=',
            'secret+Key/1=',
            'SECRET%2BKEY%2F1%3D',
            'SECRET%2bKEY%2f1%3d',
            '%53ECRET+KEY/1=',
            'SECRET\\u002BKEY\\/1=',
            'SECRET\\u002bKEY/1\\u003D',
            '\\u0053ECRET+KEY/1=',
            'SECRET\\\\u002BKEY\\\\/1=',
            'SECRET%2BKEY\\/1\\u003d',
            'SECRET\\u00252BKEY/1=',
        ] as $written) {
            $this->assertSame(
                'The key (hidden), was refused.',
                self::text()->hide("The key {$written}, was refused."),
                $written
            );
        }
        $spaced = new HiddenText(['MY KEY é😀']);
        foreach ([
            'MY KEY é😀',
            'my+key+%C3%A9%F0%9F%98%80',
            'MY%20KEY \\u00e9\\uD83D\\uDE00',
        ] as $written) {
            $this->assertSame('a (hidden) b', $spaced->hide("a {$written} b"), $written);
        }
    }

    /** A sealed result is found the same way, in its own letter case only. */
    public function testAnotherValueIsHiddenHoweverItIsWritten(): void
    {
        $text = new HiddenText([], ['Sealed+/result=='], '[withheld]');
        foreach (['Sealed+/result==', 'Sealed\\u002B\\/result\\u003D\\u003d', 'Sealed%2b%2Fresult%3D%3d'] as $written) {
            $this->assertSame('Not [withheld].', $text->hide("Not {$written}."), $written);
        }
        $this->assertSame('Not sealed+/result==.', $text->hide('Not sealed+/result==.'));
    }

    /** Text with nothing to hide is left as it is, its escapes included. */
    public function testOtherTextIsUnchanged(): void
    {
        foreach (['', 'plain', '100% \\u12 %zz \\q \\', '{"a":1.50,"b":"\\u0041\\/"}', "\xff\xfe %"] as $other) {
            $this->assertSame($other, self::text()->hide($other));
            $this->assertSame($other, self::text()->hideInJson($other));
            $this->assertSame($other, (new HiddenText([null, '', ' '], [null, '']))->hide($other));
        }
    }

    /** The text is the same for every value that overlaps the key. */
    public function testTheTextIsTheSameForEveryValueThatOverlapsTheKey(): void
    {
        $key = 'QZ7XK2JW9VQ4';
        $before = 'The license key ';
        $after = ' was refused for this account.';
        foreach ([0, 12] as $part) {
            foreach ([$key, strtolower($key), rawurlencode($key), '\\u0051Z7XK2JW9VQ4'] as $written) {
                foreach (self::overlappingValues($before, $key, $after) as $values) {
                    $shown = [];
                    foreach ($values as $value) {
                        $text = (new HiddenText([$key], [$value], '[withheld]', $part))
                            ->hide($before . $written . $after);
                        for ($i = 0; $i <= strlen($key) - 4; ++$i) {
                            $this->assertStringNotContainsStringIgnoringCase(substr($key, $i, 4), $text);
                        }
                        $this->assertStringContainsString('(hidden)', $text);
                        $shown[] = $text;
                    }
                    $this->assertSame($shown[0], $shown[1]);
                }
            }
        }
        // The key twice, with a value that overlaps only the second.
        $this->assertSame(
            'a (hidden) b (hidden) c',
            (new HiddenText([$key], [' b ' . $key[0]]))->hide("a {$key} b {$key} c")
        );
        // A value that overlaps itself, where the key starts with the
        // character it repeats, and where it doesn't.
        foreach (['aa', 'aaa'] as $value) {
            $this->assertSame(
                (new HiddenText(['bKEY'], [$value]))->hide('xaaaabKEY'),
                (new HiddenText(['aKEY'], [$value]))->hide('xaaaaaKEY')
            );
        }
    }

    /**
     * Pairs of values made of the words beside the key and some of its
     * characters, the second of each pair with one character changed.
     *
     * @return array<int, array{string, string}>
     */
    private static function overlappingValues(string $before, string $key, string $after): array
    {
        $pairs = [];
        for ($n = 1; $n <= strlen($key); ++$n) {
            $start = $before . substr($key, 0, $n);
            $end = substr($key, -$n) . $after;
            $pairs[] = [$start, substr($start, 0, -1) . '#'];
            $pairs[] = [$end, '#' . substr($end, 1)];
        }

        return $pairs;
    }

    /** Every match is found, those that overlap or touch as one. */
    public function testEveryMatchIsFound(): void
    {
        mt_srand(1);
        $random = static function (int $most): string {
            $text = '';
            for ($i = mt_rand(1, $most); $i > 0; --$i) {
                $text .= 'ab'[mt_rand(0, 1)];
            }

            return $text;
        };
        for ($i = 0; $i < 5000; ++$i) {
            $value = $random(6);
            $within = $random(24);
            $marked = $within;
            for ($at = 0; $at <= strlen($within) - strlen($value); ++$at) {
                if (substr($within, $at, strlen($value)) === $value) {
                    $marked = substr_replace($marked, str_repeat('#', strlen($value)), $at, strlen($value));
                }
            }
            $this->assertSame(
                preg_replace('/#+/', '(hidden)', $marked),
                (new HiddenText([], [$value]))->hide($within),
                "{$value} in {$within}"
            );
        }
    }

    /** A part of a value is hidden where the package asks for that. */
    public function testAPartOfAValueIsHidden(): void
    {
        $text = new HiddenText(['LICENSE-KEY-0123456789'], ['sealed-result-abcdefgh'], '[withheld]', 12);
        $this->assertSame('a (hidden) b', $text->hide('a KEY-01234567 b'));
        $this->assertSame('a [withheld] b', $text->hide('a RESULT-abcdef b'));
        $this->assertSame('a KEY-0123456 b', $text->hide('a KEY-0123456 b'));
        $this->assertSame('a (hidden)', $text->hide('a Y-0123456789'));
    }

    /**
     * A text given to be hidden whole is found in any letter case.
     */
    public function testATextGivenToHideWholeIsFoundInAnyLetterCase(): void
    {
        $text = new HiddenText([], [], '(hidden)', 12, ['****WXYZ']);

        foreach (['****WXYZ', '****wxyz', '****WxYz'] as $written) {
            $this->assertSame('a (hidden) b', $text->hide("a {$written} b"), $written);
        }
        // Beside as many values of the other kind.
        $both = new HiddenText([], ['result'], '[withheld]', 0, ['****WXYZ']);
        $this->assertSame('a (hidden) [withheld] b', $both->hide('a ****wxyz result b'));
        // The same value given as both is replaced as the first kind.
        $both = new HiddenText([], ['a'], '[withheld]', 4, ['a']);
        $this->assertSame('=(hidden)&(hidden)', $both->hide('=%61&a'));
    }

    /**
     * In JSON the key goes from every string, member names included, and from
     * a number that is the key. A string or a number without it stays as it
     * came.
     */
    public function testTheKeyIsHiddenInJson(): void
    {
        $this->assertSame(
            '{ "(hidden)" : ["a (hidden) \\"b\\"", 1.50, -0.0, 1E5, null],"c":"\\u0041\\/" }',
            self::text()->hideInJson(
                '{ "SECRET\\u002BKEY\\/1=" : ["a \\u0053ECRET+KEY/1= \\"b\\"", 1.50, -0.0, 1E5, null],"c":"\\u0041\\/" }'
            )
        );
        $digits = new HiddenText(['12345678901234567890']);
        $this->assertSame(
            '{"key":"(hidden)","more":123456789012345678901,"list":["(hidden)",1.0]}',
            $digits->hideInJson('{"key":12345678901234567890,"more":123456789012345678901,"list":[12345678901234567890,1.0]}')
        );
        // An answer that isn't JSON is searched as text.
        $this->assertSame('<p>(hidden)</p>', self::text()->hideInJson('<p>SECRET%2BKEY/1=</p>'));
        $this->assertSame('{"a":"(hidden)', self::text()->hideInJson('{"a":"SECRET\\u002BKEY/1='));
        $quoted = new HiddenText(['AB"CD"EF']);
        $this->assertSame('{"a" "(hidden)', $quoted->hideInJson('{"a" "AB"CD"EF'));
        $this->assertSame('{"a":"(hidden)"}', $quoted->hideInJson('{"a":"AB\\"CD\\"EF"}'));
    }

    /**
     * A failure loses the key from its message and its stack trace, and is the
     * same object, with everything else in it as it was.
     */
    public function testAFailureHasNoKeyInItsMessageOrItsStackTrace(): void
    {
        $response = fopen('php://memory', 'r');
        foreach ([\RuntimeException::class, \TypeError::class] as $type) {
            $request = new \stdClass();
            $request->body = self::KEY;
            $cause = new \LogicException('It was ' . self::KEY, 5);
            $failure = self::failureWith(self::KEY, $type, $cause);
            $failure->request = $request;
            $failure->headers = ['X-Key' => [self::KEY, $request], 'stream' => $response];
            $kept = get_object_vars($failure);
            $line = $failure->getLine();
            $functions = array_column($failure->getTrace(), 'function');
            $this->assertStringContainsString('SECRET', self::textInTrace($failure));

            $this->assertSame($failure, self::text()->clean($failure));

            $this->assertSame('Not sent: license=(hidden)', $failure->getMessage());
            $this->assertStringNotContainsString('SECRET', self::textInTrace($failure));
            $this->assertStringContainsString('(hidden)', self::textInTrace($failure));
            $this->assertSame([7, $line, $cause], [
                $failure->getCode(), $failure->getLine(), $failure->getPrevious(),
            ]);
            $this->assertSame($functions, array_column($failure->getTrace(), 'function'));
            unset($kept['message']);
            $now = get_object_vars($failure);
            unset($now['message']);
            $this->assertSame($kept, $now);
            $this->assertSame([self::KEY, 'It was ' . self::KEY], [$request->body, $cause->getMessage()]);
        }
        $this->assertIsResource($response);
    }

    /** A failure without the key is as it was, trace included. */
    public function testAFailureWithoutTheKeyIsAsItWas(): void
    {
        $failure = self::failureWith('ANOTHER', \RuntimeException::class);
        $before = [(string) $failure, $failure->getTrace()];
        $this->assertSame($failure, self::text()->clean($failure));
        $this->assertSame($before, [(string) $failure, $failure->getTrace()]);
    }

    /** The other values are hidden in the message and in the stack trace. */
    public function testAnotherValueIsHiddenInTheMessageAndTheStackTrace(): void
    {
        foreach (['e', 't:', 'hidden', 'license'] as $other) {
            $failure = self::failureWith(self::KEY . $other, \RuntimeException::class);
            (new HiddenText([self::KEY], [$other], '#'))->clean($failure);
            $this->assertSame(
                str_replace($other, '#', 'Not sent: license=') . '(hidden)#',
                $failure->getMessage()
            );
            $this->assertStringContainsString('(hidden)#', self::textInTrace($failure));
            $this->assertStringNotContainsString('(hidden)' . $other, self::textInTrace($failure));
        }
    }

    /** The strings and the names of an array lose the values. */
    public function testAnArrayHasNoKey(): void
    {
        $object = new \stdClass();
        $this->assertSame(
            ['X-(hidden)' => ['(hidden)', 3, $object], 'Retry-After' => '60'],
            self::text()->hideInArray(['X-' . self::KEY => [self::KEY, 3, $object], 'Retry-After' => '60'])
        );
    }

    /** An argument in a stack trace that has no value in it is kept. */
    public function testAnArgumentInAStackTraceIsKept(): void
    {
        $text = new HiddenText([self::KEY], ['value']);
        $failure = self::failureWith('another', \RuntimeException::class);
        $arguments = [];
        foreach ($text->cleanTrace($failure)->getTrace() as $frame) {
            $arguments[$frame['function']] = $arguments[$frame['function']] ?? $frame['args'] ?? [];
        }
        $this->assertSame('another', $arguments['failureWith'][0]);
    }

    /** A string or a name in an array of a stack trace has the key replaced. */
    public function testTheKeyIsHiddenInAnArrayInAStackTrace(): void
    {
        $key = self::KEY;
        foreach ([
            [['first' => "a {$key}", $key => 'b', 'last' => '%'], '%'],
            [["\\{$key}" => 'a name', 'last' => "a {$key}", $key => 'b'], 'a (hidden)'],
        ] as [$given, $last]) {
            $failure = (static fn (array $page): \Throwable => new \RuntimeException('No'))($given);
            $shown = null;
            foreach (self::text()->cleanTrace($failure)->getTrace() as $frame) {
                $shown = $shown ?? (is_array($frame['args'][0] ?? null) ? $frame['args'][0] : null);
            }
            $this->assertSame($last, $shown['last']);
            $this->assertStringNotContainsString($key, implode("\n", array_keys($shown)));
            $this->assertStringNotContainsString($key, implode("\n", $shown));
            $this->assertSame('b', $shown['(hidden)']);
        }
    }

    /**
     * An array in a stack trace is given item by item, or is replaced whole.
     */
    public function testAnArrayInAStackTraceIsReplacedWhole(): void
    {
        $nested = static function (int $arrays): array {
            $item = ['key ' . self::KEY];
            for ($i = 1; $i < $arrays; ++$i) {
                $item = [$item];
            }

            return $item;
        };
        foreach ([
            'numbers' => [array_fill(0, 3000, 1), '(hidden)'],
            'other numbers' => [array_fill(0, 300, 1), array_fill(0, 300, 1)],
            'none' => [[], []],
        ] as $name => [$given, $shown]) {
            $this->assertTrue($this->argumentsShown($given, null)[0] === $shown, $name);
        }
        foreach ([10 => 'key (hidden)', 20 => '(hidden)'] as $arrays => $shown) {
            $item = $this->argumentsShown($nested($arrays), null)[0];
            while (is_array($item)) {
                $item = $item[0];
            }
            $this->assertSame($shown, $item, (string) $arrays);
        }
    }

    /**
     * What the stack trace shows of the arguments of the call it is for.
     *
     * @param mixed $first
     * @param mixed $second
     * @return array<int, mixed>
     */
    private function argumentsShown($first, $second): array
    {
        $failure = (static fn ($one, $two): \Throwable => new \RuntimeException('No'))($first, $second);
        // The other calls in the trace are PHPUnit's, and are left out.
        $trace = new \ReflectionProperty(\Exception::class, 'trace');
        if (PHP_VERSION_ID < 80100) {
            $trace->setAccessible(true);
        }
        $trace->setValue($failure, array_slice($failure->getTrace(), 0, 1));
        $this->assertCount(2, $failure->getTrace()[0]['args']);

        return self::text()->cleanTrace($failure)->getTrace()[0]['args'];
    }

    /** Nothing printed by the class shows a value. */
    public function testPrintingShowsNoValue(): void
    {
        $this->assertStringNotContainsString('SECRET', strtoupper(print_r(self::text(), true)));
    }

    /** The key is hidden at the end of a text. */
    public function testTheKeyIsHiddenAtTheEndOfAText(): void
    {
        $varied = implode('', array_map('md5', range(1, 125)));
        foreach ([
            [$varied, 'another value', $varied],
            [$varied, substr($varied, 9, 3500), substr($varied, 0, 9) . '[withheld]' . substr($varied, 3509)],
            [str_repeat('\\u002B', 1500), '+-', str_repeat('\\u002B', 1500)],
            [str_repeat('%2B', 3000), '+-', str_repeat('%2B', 3000)],
            [str_repeat('+', 4000), 'a b', str_repeat('+', 4000)],
            [str_repeat('\\\\', 2000), 'a b', str_repeat('\\\\', 2000)],
        ] as $case => [$given, $value, $shown]) {
            $text = new HiddenText([self::KEY], [$value], '[withheld]', 12);
            $this->assertSame($shown . ' (hidden)', $text->hide($given . ' SECRET%2BKEY/1='), (string) $case);
        }
    }

    /** Each value is replaced in a text of matches or of escapes. */
    public function testEachValueIsHiddenInATextOfMatchesOrEscapes(): void
    {
        $hidden = new HiddenText(['SECRET+KEY'], ['a', 'b', 'c'], '[withheld]', 12);
        foreach ([
            [str_repeat('a.', 2500), str_repeat('[withheld].', 2500)],
            [str_repeat('ab', 2500), '[withheld]'],
            [str_repeat('axbxcx', 1000), str_repeat('[withheld]x', 3000)],
            [str_repeat('a.', 2500) . '\\\\%61', str_repeat('[withheld].', 2500) . '\\\\[withheld]'],
            [str_repeat('\\u0061', 1500), '[withheld]'],
            [str_repeat('\\u0061.', 1400), str_repeat('[withheld].', 1400)],
            [str_repeat('%61', 3000), '[withheld]'],
            [str_repeat('%61.', 2500), str_repeat('[withheld].', 2500)],
            [str_repeat('%5Cu0061', 1200), str_repeat('%5Cu0061', 1200)],
            [str_repeat('\\u002561', 1200), '[withheld]'],
        ] as $case => [$given, $shown]) {
            $this->assertSame($shown . ' (hidden)', $hidden->hide($given . ' SECRET%2BKEY'), (string) $case);
        }
    }

    /** A value is found where it, or one beside it, is written with escapes. */
    public function testValuesWrittenInDifferentWaysAreHidden(): void
    {
        foreach ([
            [['+/'], '=%2B%2F&+/', '=[withheld]&[withheld]'],
            [['++', 'b'], '%2B%2b', '[withheld]'],
        ] as [$values, $given, $shown]) {
            foreach ([0, 4] as $part) {
                $this->assertSame($shown, (new HiddenText([], $values, '[withheld]', $part))->hide($given), $given);
            }
        }
    }

    /** Matches that overlap are replaced as one. */
    public function testMatchesThatOverlapAreHiddenAsOne(): void
    {
        $hidden = new HiddenText([], [str_repeat('a', 500)]);
        $this->assertSame('x(hidden)y', $hidden->hide('x' . str_repeat('a', 1000) . 'y'));
    }

    /** Values that match at the same places are replaced as one. */
    public function testValuesThatMatchAtTheSamePlaces(): void
    {
        $text = str_repeat('(', 2000) . 'hidden)';
        $repeated = array_map(static fn (int $length): string => str_repeat('(', $length), range(1, 8));
        $others = array_map(static fn (int $i): string => str_repeat(chr(97 + $i), 300), range(0, 19));
        foreach ([['('], $repeated, array_merge($others, ['('])] as $values) {
            $this->assertSame(
                '[withheld]hidden)',
                (new HiddenText(['SECRET+KEY'], $values, '[withheld]'))->hide($text)
            );
        }
    }

    /** The members are the same where the expression that finds them can't run. */
    public function testTheMembersOfAnAnswerAreFoundWithoutTheExpression(): void
    {
        $json = '{"a":[{"xReason":"No \\"b\\" \u00e9/","x":"b\\"","xreasons":"b"}],"REASON":"b","n":1.0,"o":{},"l":[],"reason":["b"]}';
        $shown = '{"a":[{"xReason":"No \\"(hidden)\\" é/","x":"b\\"","xreasons":"b"}],"REASON":"(hidden)","n":1.0,"o":{},"l":[],"reason":["b"]}';
        $hidden = new HiddenText([], ['b']);
        $this->assertSame($shown, $hidden->hideInMembers($json, 'reason'));
        $quote = '{"reason":"\\"","a":"\\""}';
        $settings = ['pcre.jit' => ini_set('pcre.jit', '0'), 'pcre.backtrack_limit' => ini_set('pcre.backtrack_limit', '1')];
        try {
            $found = $hidden->hideInMembers($json, 'reason');
            $quoted = (new HiddenText([], ['"']))->hideInMembers($quote, 'reason');
            $text = $hidden->hideInMembers('not JSON "b"', 'reason');
        } finally {
            foreach ($settings as $name => $value) {
                ini_set($name, (string) $value);
            }
        }
        $this->assertSame($shown, $found);
        $this->assertSame('{"reason":"(hidden)","a":"\\""}', $quoted);
        $this->assertSame('not JSON "(hidden)"', $text);
    }

    /** A key that is part of a character leaves the answer JSON. */
    public function testAnAnswerStaysJsonWhereAKeyIsPartOfACharacter(): void
    {
        $shown = json_decode((new HiddenText(["\xA9"]))->hideInJson('{"a":"Caf\u00e9","b":"plain"}'), true);
        $this->assertIsArray($shown);
        $this->assertStringStartsWith('Caf', $shown['a']);
        $this->assertStringContainsString('(hidden)', $shown['a']);
        $this->assertSame('plain', $shown['b']);
    }

    /** A value given several times is replaced as one given once is. */
    public function testAValueGivenSeveralTimesIsHidden(): void
    {
        $run = str_repeat('a', 1000);
        $text = $run . '\\' . $run . '%' . $run . '+' . $run;
        $hidden = new HiddenText(['SECRET+KEY', 'secret+key'], array_fill(0, 9, 'a'), '[withheld]', 12, ['***KEY', '***key']);
        $this->assertSame('[withheld]\\[withheld]%[withheld]+[withheld]', $hidden->hide($text));
        $this->assertSame('[withheld] [withheld]', $hidden->hide('\\u0061 %61'));
        $this->assertSame('(hidden) (hidden)', $hidden->hide('Secret%2BKey ***Key'));
    }

    /** The two packages hold the same class, apart from the namespace. */
    public function testTheTwoPackagesHoldTheSameClass(): void
    {
        $other = __DIR__ . '/../../did/src/HiddenText.php';
        if (!is_file($other)) {
            $this->markTestSkipped('The other package is not beside this one.');
        }
        $this->assertSame(
            str_replace('\\did;', '\\cloudrequestengine;', (string) file_get_contents($other)),
            (string) file_get_contents(__DIR__ . '/../src/HiddenText.php')
        );
    }

    private static function text(): HiddenText
    {
        return new HiddenText([self::KEY]);
    }

    /**
     * A failure with the key in its message and in its stack trace.
     *
     * @param class-string $type
     */
    private static function failureWith(string $key, string $type, ?\Exception $cause = null): \Throwable
    {
        $message = "Not sent: license={$key}";

        return $type === \TypeError::class
            ? new class ($message, 7, $cause) extends \TypeError {
                public ?object $request = null;

                /** @var array<string, mixed> */
                public array $headers = [];
            }
            : new class ($message, 7, $cause) extends \RuntimeException {
                public ?object $request = null;

                /** @var array<string, mixed> */
                public array $headers = [];
            };
    }

    /**
     * The text in the arguments of a failure's stack trace, at any depth of
     * an array. An object is left out, as it can hold the whole test run.
     */
    private static function textInTrace(\Throwable $failure): string
    {
        $text = [];
        $arguments = array_column($failure->getTrace(), 'args');
        array_walk_recursive($arguments, static function ($argument, $name) use (&$text): void {
            $text[] = $name;
            $text[] = is_scalar($argument) ? (string) $argument : '';
        });

        return implode("\n", $text);
    }
}
