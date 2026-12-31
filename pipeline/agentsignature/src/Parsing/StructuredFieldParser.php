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

namespace fiftyone\pipeline\agentsignature\Parsing;

/**
 * An RFC 8941 Structured Field parser, for the Dictionary, Item, Inner
 * List and parameter forms the three signature headers use. Every method
 * gives null for text that does not parse, and never throws.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
final class StructuredFieldParser
{
    /**
     * A Dictionary, as its members by key in the order they came. A key
     * given twice keeps the place of the first and the value of the last.
     *
     * @return null|array<string, SfMember>
     */
    public static function parseDictionary(string $input): ?array
    {
        $length = strlen($input);
        $position = 0;
        self::skipSpaces($input, $position);
        $dictionary = [];
        while ($position < $length) {
            $key = self::parseKey($input, $position);
            if ($key === null) {
                return null;
            }
            if ($position < $length && $input[$position] === '=') {
                ++$position;
                $member = self::parseMemberValue($input, $position);
                if ($member === null) {
                    return null;
                }
            } else {
                $parameters = self::parseParameters($input, $position);
                if ($parameters === null) {
                    return null;
                }
                $member = SfMember::item(new SfItem(true, $parameters));
            }
            $dictionary[$key] = $member;
            self::skipOptionalWhitespace($input, $position);
            if ($position >= $length) {
                break;
            }
            if ($input[$position] !== ',') {
                return null;
            }
            ++$position;
            self::skipOptionalWhitespace($input, $position);
            if ($position >= $length) {
                return null;
            }
        }

        return $dictionary;
    }

    /**
     * A single Item, with spaces allowed around it.
     */
    public static function parseItem(string $input): ?SfItem
    {
        $position = 0;
        self::skipSpaces($input, $position);
        $item = self::parseItemAt($input, $position);
        if ($item === null) {
            return null;
        }
        self::skipSpaces($input, $position);

        return $position === strlen($input) ? $item : null;
    }

    private static function parseMemberValue(string $input, int &$position): ?SfMember
    {
        if ($position < strlen($input) && $input[$position] === '(') {
            $items = self::parseInnerList($input, $position);
            if ($items === null) {
                return null;
            }
            $parameters = self::parseParameters($input, $position);

            return $parameters === null ? null : SfMember::innerList($items, $parameters);
        }
        $item = self::parseItemAt($input, $position);

        return $item === null ? null : SfMember::item($item);
    }

    /**
     * @return null|array<SfItem>
     */
    private static function parseInnerList(string $input, int &$position): ?array
    {
        $length = strlen($input);
        ++$position;
        $items = [];
        while (true) {
            self::skipSpaces($input, $position);
            if ($position >= $length) {
                return null;
            }
            if ($input[$position] === ')') {
                ++$position;

                return $items;
            }
            $item = self::parseItemAt($input, $position);
            if ($item === null) {
                return null;
            }
            $items[] = $item;
            if ($position < $length &&
                $input[$position] !== ' ' &&
                $input[$position] !== ')') {
                return null;
            }
        }
    }

    private static function parseItemAt(string $input, int &$position): ?SfItem
    {
        $ok = false;
        $value = self::parseBareItem($input, $position, $ok);
        if (!$ok) {
            return null;
        }
        $parameters = self::parseParameters($input, $position);

        return $parameters === null ? null : new SfItem($value, $parameters);
    }

    /**
     * The parameters, in the order they came. A name given twice keeps the
     * place of the first and the value of the last.
     *
     * @return null|array<string, mixed>
     */
    private static function parseParameters(string $input, int &$position): ?array
    {
        $length = strlen($input);
        $parameters = [];
        while ($position < $length && $input[$position] === ';') {
            ++$position;
            self::skipSpaces($input, $position);
            $name = self::parseKey($input, $position);
            if ($name === null) {
                return null;
            }
            $value = true;
            if ($position < $length && $input[$position] === '=') {
                ++$position;
                $ok = false;
                $value = self::parseBareItem($input, $position, $ok);
                if (!$ok) {
                    return null;
                }
            }
            $parameters[$name] = $value;
        }

        return $parameters;
    }

    private static function parseKey(string $input, int &$position): ?string
    {
        $length = strlen($input);
        if ($position >= $length) {
            return null;
        }
        $first = $input[$position];
        if (!self::isLowerAlpha($first) && $first !== '*') {
            return null;
        }
        $start = $position;
        ++$position;
        while ($position < $length) {
            $current = $input[$position];
            if (self::isLowerAlpha($current) || self::isDigit($current) ||
                $current === '_' || $current === '-' ||
                $current === '.' || $current === '*') {
                ++$position;
            } else {
                break;
            }
        }

        return substr($input, $start, $position - $start);
    }

    /**
     * @return mixed
     */
    private static function parseBareItem(string $input, int &$position, bool &$ok)
    {
        $ok = false;
        if ($position >= strlen($input)) {
            return null;
        }
        $current = $input[$position];
        if ($current === '"') {
            return self::parseString($input, $position, $ok);
        }
        if ($current === ':') {
            return self::parseByteSequence($input, $position, $ok);
        }
        if ($current === '?') {
            return self::parseBoolean($input, $position, $ok);
        }
        if ($current === '-' || self::isDigit($current)) {
            return self::parseNumber($input, $position, $ok);
        }
        if (self::isAlpha($current) || $current === '*') {
            return self::parseToken($input, $position, $ok);
        }

        return null;
    }

    private static function parseString(string $input, int &$position, bool &$ok): ?string
    {
        $length = strlen($input);
        ++$position;
        $text = '';
        while ($position < $length) {
            $current = $input[$position];
            ++$position;
            if ($current === '\\') {
                if ($position >= $length) {
                    return null;
                }
                $escaped = $input[$position];
                ++$position;
                if ($escaped !== '"' && $escaped !== '\\') {
                    return null;
                }
                $text .= $escaped;
            } elseif ($current === '"') {
                $ok = true;

                return $text;
            } elseif (ord($current) < 0x20 || ord($current) >= 0x7f) {
                return null;
            } else {
                $text .= $current;
            }
        }

        return null;
    }

    private static function parseByteSequence(string $input, int &$position, bool &$ok): ?SfBytes
    {
        $length = strlen($input);
        ++$position;
        $start = $position;
        while ($position < $length && $input[$position] !== ':') {
            if (!self::isBase64Character($input[$position])) {
                return null;
            }
            ++$position;
        }
        if ($position >= $length) {
            return null;
        }
        $encoded = substr($input, $start, $position - $start);
        ++$position;
        switch (strlen($encoded) % 4) {
            case 1:
                return null;
            case 2:
                $encoded .= '==';
                break;
            case 3:
                $encoded .= '=';
                break;
        }
        // Padding is allowed only at the end, at most two characters of it.
        if (preg_match('~^[A-Za-z0-9+/]*={0,2}$~', $encoded) !== 1) {
            return null;
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false) {
            return null;
        }
        $ok = true;

        return new SfBytes($bytes);
    }

    private static function parseBoolean(string $input, int &$position, bool &$ok): ?bool
    {
        ++$position;
        if ($position >= strlen($input)) {
            return null;
        }
        $current = $input[$position];
        if ($current !== '0' && $current !== '1') {
            return null;
        }
        ++$position;
        $ok = true;

        return $current === '1';
    }

    /**
     * @return null|int|SfDecimal
     */
    private static function parseNumber(string $input, int &$position, bool &$ok)
    {
        $length = strlen($input);
        $start = $position;
        if ($input[$position] === '-') {
            ++$position;
        }
        if ($position >= $length || !self::isDigit($input[$position])) {
            return null;
        }
        $integerDigits = 0;
        $fractionDigits = 0;
        $isDecimal = false;
        $digits = 0;
        while ($position < $length) {
            $current = $input[$position];
            if (self::isDigit($current)) {
                if ($isDecimal) {
                    ++$fractionDigits;
                } else {
                    ++$integerDigits;
                }
                ++$digits;
                ++$position;
            } elseif ($current === '.' && !$isDecimal) {
                if ($integerDigits > 12) {
                    return null;
                }
                $isDecimal = true;
                ++$digits;
                ++$position;
            } else {
                break;
            }
            if ($digits > ($isDecimal ? 16 : 15)) {
                return null;
            }
        }
        if ($isDecimal && ($fractionDigits < 1 || $fractionDigits > 3)) {
            return null;
        }
        $text = substr($input, $start, $position - $start);
        $ok = true;

        return $isDecimal ? new SfDecimal($text) : (int) $text;
    }

    private static function parseToken(string $input, int &$position, bool &$ok): SfToken
    {
        $length = strlen($input);
        $start = $position;
        ++$position;
        while ($position < $length && self::isTokenCharacter($input[$position])) {
            ++$position;
        }
        $ok = true;

        return new SfToken(substr($input, $start, $position - $start));
    }

    private static function isTokenCharacter(string $value): bool
    {
        return self::isAlpha($value) || self::isDigit($value) ||
            strpos("!#$%&'*+-.^_`|~:/", $value) !== false;
    }

    private static function skipSpaces(string $input, int &$position): void
    {
        $length = strlen($input);
        while ($position < $length && $input[$position] === ' ') {
            ++$position;
        }
    }

    private static function skipOptionalWhitespace(string $input, int &$position): void
    {
        $length = strlen($input);
        while ($position < $length &&
            ($input[$position] === ' ' || $input[$position] === "\t")) {
            ++$position;
        }
    }

    private static function isBase64Character(string $value): bool
    {
        return self::isAlpha($value) || self::isDigit($value) ||
            $value === '+' || $value === '/' || $value === '=';
    }

    private static function isLowerAlpha(string $value): bool
    {
        return $value >= 'a' && $value <= 'z';
    }

    private static function isAlpha(string $value): bool
    {
        return ($value >= 'a' && $value <= 'z') || ($value >= 'A' && $value <= 'Z');
    }

    private static function isDigit(string $value): bool
    {
        return $value >= '0' && $value <= '9';
    }
}
