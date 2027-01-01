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

namespace fiftyone\pipeline\agentsignature\Keys;

/**
 * Reads the values of a decoded JSON document without trusting its shape.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class Json
{
    /** The most objects and lists a document may have one inside another, the outermost included. */
    private const MAX_LEVELS = 64;

    /**
     * The document as an object, or null where it is not JSON, is not an
     * object, or has more than MAX_LEVELS levels.
     *
     * @return null|array<string, mixed>
     */
    public static function object(string $json): ?array
    {
        try {
            // json_decode counts a value inside the innermost level as one
            // more, even where that level is empty.
            $value = json_decode($json, false, self::MAX_LEVELS + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }

        return $value instanceof \stdClass ? self::toArray($value) : null;
    }

    /**
     * @param array<string, mixed> $source
     */
    public static function string(array $source, string $name): ?string
    {
        $value = $source[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $source
     */
    public static function integer(array $source, string $name): ?int
    {
        $value = $source[$name] ?? null;
        if (is_int($value)) {
            return $value;
        }
        // As .NET reads a key time, a number written as text is read, and
        // a fraction of a second is dropped.
        if (is_string($value) && preg_match('~^\s*[+-]?\d{1,18}\s*$~', $value) === 1) {
            return (int) trim($value);
        }
        if (is_float($value) && is_finite($value) && abs($value) < 9.2e18) {
            return (int) $value;
        }

        return null;
    }

    /**
     * The value as integer() reads it, or the number itself where it is
     * outside the range of an integer.
     *
     * @param array<string, mixed> $source
     * @return null|int|float
     */
    public static function number(array $source, string $name)
    {
        $value = $source[$name] ?? null;

        return self::integer($source, $name) ?? (is_float($value) ? $value : null);
    }

    /**
     * @param array<string, mixed> $source
     * @return null|array<int, mixed>
     */
    public static function list(array $source, string $name): ?array
    {
        $value = $source[$name] ?? null;

        return $value instanceof JsonList ? $value->items : null;
    }

    /**
     * @param array<string, mixed> $source
     * @return null|array<string, mixed>
     */
    public static function child(array $source, string $name): ?array
    {
        $value = $source[$name] ?? null;

        return is_array($value) ? $value : null;
    }

    /**
     * An object as an array by member name, and each list as a JsonList,
     * so a list and an object stay apart.
     *
     * @return array<string, mixed>
     */
    private static function toArray(\stdClass $value): array
    {
        $result = [];
        foreach (get_object_vars($value) as $name => $member) {
            $result[(string) $name] = self::convert($member);
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function convert($value)
    {
        if ($value instanceof \stdClass) {
            return self::toArray($value);
        }
        if (is_array($value)) {
            return new JsonList(array_map([self::class, 'convert'], $value));
        }

        return $value;
    }
}
