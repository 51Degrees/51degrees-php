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

namespace fiftyone\pipeline\agentsignature\tests;

use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldParser;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Each signature header is read as a dictionary once per request, and what
 * was read is dropped with the request.
 */
class HeadersReadOnceTests extends TestCase
{
    /** @var array<string> the headers read as dictionaries, in order */
    public static array $read = [];

    /**
     * The parser takes the length of the header first, so a strlen of its own
     * namespace sees each header it reads.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEachHeaderIsReadOnceForARequest(): void
    {
        eval('namespace fiftyone\pipeline\agentsignature\Parsing;
            function strlen(string $text): int {
                if (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]["function"] === "parseDictionary") {
                    \fiftyone\pipeline\agentsignature\tests\HeadersReadOnceTests::$read[] = $text;
                }
                return \strlen($text);
            }');
        $element = Harness::element(Harness::answering());
        $pipeline = Harness::pipeline([$element]);
        $headers = self::twoSignatures();
        self::check($pipeline, $headers);
        self::$read = [];
        for ($request = 1; $request <= 2; ++$request) {
            self::check($pipeline, $headers);
            $this->assertCount(3 * $request, self::$read);
        }
        $read = array_slice(self::$read, 0, 3);
        sort($read);
        $sent = array_values($headers);
        sort($sent);
        $this->assertSame($sent, $read);
    }

    public function testNothingReadIsKeptAfterTheRequest(): void
    {
        $element = Harness::element(Harness::answering());
        self::check(Harness::pipeline([$element]), self::twoSignatures());
        $kept = new \ReflectionProperty(AgentSignatureElement::class, 'dictionaries');
        if (PHP_VERSION_ID < 80100) {
            $kept->setAccessible(true);
        }
        $this->assertSame([], $kept->getValue($element));
    }

    public function testARepeatedKeyOrParameterHasTheLastValueInTheFirstPlace(): void
    {
        $read = StructuredFieldParser::parseDictionary('a=1, b=2;x=1;y=2;x=3, a=4');
        $this->assertSame(['a', 'b'], array_keys($read));
        $this->assertSame(4, $read['a']->item->value);
        $this->assertSame(['x' => 3, 'y' => 2], $read['b']->parameters);
    }

    /**
     * Two signatures, where the second covers members of all three headers.
     *
     * @return array<string, string>
     */
    private static function twoSignatures(): array
    {
        $first = RequestSigner::sign(['label' => 'sig0', 'tag' => 'another']);
        $value = static fn (string $member): string => substr($member, strlen('sig0='));
        $second = RequestSigner::sign(['extra' => [
            ['"signature";key="sig0"', $value($first['signature'])],
            ['"signature-input";key="sig0"', $value($first['input'])],
        ]]);

        return [
            'Signature' => $first['signature'] . ', ' . $second['signature'],
            'Signature-Input' => $first['input'] . ', ' . $second['input'],
            'Signature-Agent' => (string) $second['agent'],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    private static function check(\fiftyone\pipeline\core\Pipeline $pipeline, array $headers): void
    {
        self::assertSame('Verified', Harness::status(Harness::process($pipeline, $headers)));
    }
}
