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

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Parsing\SfItem;
use fiftyone\pipeline\agentsignature\Verification\SignatureBase;
use PHPUnit\Framework\TestCase;

/**
 * The signature base holds no more than 64 KB, counted before it is built,
 * and a list of covered components names each identifier once.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#rebuilding-the-signature-base
 */
class SignatureBaseLimitTests extends TestCase
{
    private const PARAMS = '("x");created=1';

    public function testTheLimitIs64KB(): void
    {
        $this->assertSame(65536, Constants::MAX_SIGNATURE_BASE_BYTES);
    }

    public function testABaseOfExactlyTheLimitIsBuilt(): void
    {
        $text = null;

        $result = SignatureBase::build([new SfItem('x', [])], self::PARAMS, self::valueOfBaseLength(65536), $text);

        $this->assertSame(SignatureBase::BUILT, $result);
        $this->assertSame(65536, strlen((string) $text));
    }

    public function testABaseOfOneByteMoreIsNotBuilt(): void
    {
        $text = null;

        $result = SignatureBase::build([new SfItem('x', [])], self::PARAMS, self::valueOfBaseLength(65537), $text);

        $this->assertSame(SignatureBase::TOO_LARGE, $result);
        $this->assertNull($text);
    }

    public function testTheParametersAloneAreBuiltUpToTheLimit(): void
    {
        $text = null;

        $result = SignatureBase::build([], self::paramsOfLineLength(65536), static fn (): ?string => null, $text);

        $this->assertSame(SignatureBase::BUILT, $result);
        $this->assertSame(65536, strlen((string) $text));

        $result = SignatureBase::build([], self::paramsOfLineLength(65537), static fn (): ?string => null, $text);

        $this->assertSame(SignatureBase::TOO_LARGE, $result);
        $this->assertNull($text);
    }

    public function testAFirstComponentThatCannotBeRebuiltDecidesBeforeTheParameters(): void
    {
        $text = null;

        $result = SignatureBase::build([new SfItem('x', [])], self::paramsOfLineLength(65537), static fn (): ?string => null, $text);

        $this->assertSame(SignatureBase::UNAVAILABLE, $result);
        $this->assertNull($text);
    }

    public function testAValueOutsideAsciiBuildsNoBaseWhateverItsLength(): void
    {
        foreach (["\u{e9}", "https\u{a0}", "\xff", str_repeat("\u{e9}", 40000)] as $value) {
            $text = null;

            $result = SignatureBase::build([new SfItem('x', [])], self::PARAMS, static fn (): string => $value, $text);

            $this->assertSame(SignatureBase::UNAVAILABLE, $result);
            $this->assertNull($text);
        }
    }

    public function testNoComponentAfterTheOneThatPassesTheLimitIsRead(): void
    {
        $read = [];
        $text = null;
        $components = [new SfItem('a', []), new SfItem('b', []), new SfItem('c', [])];

        $result = SignatureBase::build(
            $components,
            self::PARAMS,
            static function (string $name) use (&$read): string {
                $read[] = $name;

                return $name === 'b' ? str_repeat('b', 70000) : 'v';
            },
            $text
        );

        $this->assertSame(SignatureBase::TOO_LARGE, $result);
        $this->assertSame(['a', 'b'], $read);
    }

    public function testIdentifiersThatDifferOnlyInAParameterAreDistinct(): void
    {
        $components = [new SfItem('host', ['x' => 1]), new SfItem('host', ['x' => 2])];

        $this->assertFalse(SignatureBase::hasRepeatedIdentifier($components));
    }

    public function testAnIdentifierNamedTwiceIsRepeated(): void
    {
        $components = [new SfItem('@method', []), new SfItem('@method', [])];

        $this->assertTrue(SignatureBase::hasRepeatedIdentifier($components));
    }

    public function testARepeatedIdentifierBuildsNoBase(): void
    {
        $text = null;
        $components = [new SfItem('@method', []), new SfItem('@method', [])];

        $result = SignatureBase::build($components, self::PARAMS, static fn (): string => 'GET', $text);

        $this->assertSame(SignatureBase::UNAVAILABLE, $result);
    }

    /**
     * Parameters that make the signature params line the length given.
     */
    private static function paramsOfLineLength(int $length): string
    {
        return str_repeat('a', $length - strlen('"@signature-params": '));
    }

    /**
     * A resolver giving the one component "x" a value that makes the base
     * the length given, with the line `"x": <value>` and the
     * signature params line.
     */
    private static function valueOfBaseLength(int $length): callable
    {
        $fixed = strlen('"x": ' . "\n" . '"@signature-params": ' . self::PARAMS);

        return static fn (): string => str_repeat('v', $length - $fixed);
    }
}
