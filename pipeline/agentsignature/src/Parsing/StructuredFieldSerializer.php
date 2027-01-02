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

namespace fiftyone\pipeline\agentsignature\Parsing;

/**
 * Writes Structured Field values in the strict RFC 8941 form, which a
 * signature base is built from whatever spacing the header carried.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#rebuilding-the-signature-base
 */
final class StructuredFieldSerializer
{
    public static function member(SfMember $member): string
    {
        if ($member->isInnerList) {
            $parts = [];
            foreach ($member->innerList as $item) {
                $parts[] = self::item($item);
            }

            return '(' . implode(' ', $parts) . ')' . self::parameters($member->parameters);
        }

        return self::item($member->item);
    }

    public static function item(SfItem $item): string
    {
        return self::bareValue($item->value) . self::parameters($item->parameters);
    }

    /**
     * The name an item is known by, as text.
     *
     * @throws \InvalidArgumentException a value is not one a Structured
     *   Field can carry
     */
    public static function itemByName(SfItem $item): string
    {
        $parameters = $item->parameters;
        ksort($parameters, SORT_STRING);

        return self::bareValue($item->value) . self::parameters($parameters);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public static function parameters(array $parameters): string
    {
        $text = '';
        foreach ($parameters as $name => $value) {
            $text .= ';' . $name;
            if ($value === true) {
                continue;
            }
            $text .= '=' . self::bareValue($value);
        }

        return $text;
    }

    /**
     * @param mixed $value
     * @throws \InvalidArgumentException the value is not one a Structured
     *   Field can carry
     */
    public static function bareValue($value): string
    {
        if (is_string($value)) {
            return self::string($value);
        }
        if ($value instanceof SfToken) {
            return $value->value;
        }
        if (is_bool($value)) {
            return $value ? '?1' : '?0';
        }
        if (is_int($value)) {
            if ($value < -999999999999999 || $value > 999999999999999) {
                throw new \InvalidArgumentException('A structured field integer holds at most fifteen digits.');
            }

            return (string) $value;
        }
        if ($value instanceof SfDecimal) {
            return self::decimal($value->text);
        }
        if ($value instanceof SfBytes) {
            return ':' . base64_encode($value->bytes) . ':';
        }

        throw new \InvalidArgumentException('A structured field cannot carry a value of type ' . get_debug_type($value) . '.');
    }

    /**
     * The decimal with no leading zeros beyond one before the point, and no
     * trailing zeros beyond one after it.
     */
    private static function decimal(string $text): string
    {
        $negative = $text[0] === '-';
        [$whole, $fraction] = explode('.', ltrim($text, '-'), 2);
        $whole = ltrim($whole, '0');
        $fraction = rtrim($fraction, '0');
        $result = ($whole === '' ? '0' : $whole) . '.' . ($fraction === '' ? '0' : $fraction);

        return $negative && $result !== '0.0' ? '-' . $result : $result;
    }

    /**
     * @throws \InvalidArgumentException the text holds a character other
     *   than printable ASCII
     */
    private static function string(string $value): string
    {
        $length = strlen($value);
        $text = '"';
        for ($i = 0; $i < $length; ++$i) {
            $character = $value[$i];
            if (ord($character) < 0x20 || ord($character) >= 0x7f) {
                throw new \InvalidArgumentException('A structured field string carries printable ASCII only.');
            }
            if ($character === '"' || $character === '\\') {
                $text .= '\\';
            }
            $text .= $character;
        }

        return $text . '"';
    }
}
