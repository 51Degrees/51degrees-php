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

namespace fiftyone\pipeline\cloudrequestengine;

/**
 * Replaces the License Key, and other values such as a sealed result and a
 * transaction, in a text, however the text writes them. The 51Did package and
 * the Cloud Request Engine each have a copy of this class, as neither needs the
 * other.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md
 *
 * @internal
 */
final class HiddenText
{
    // Parts are taken from the values that come to this many characters. The
    // others are hidden only whole.
    private const PARTS_LENGTH = 65536;

    // How much of a value strpos() is given.
    private const SHORT_LENGTH = 256;

    // How much of a string or a name in a stack trace, and of one trace, has
    // its values replaced one by one. The others are replaced whole.
    private const ARGUMENT_LENGTH = 65536;
    private const TRACE_LENGTH = 131072;

    // What each string, name, and item of an array in a stack trace adds to
    // its length.
    private const ITEM_SIZE = 64;

    // How many arrays deep an array is searched. A deeper one is replaced
    // whole.
    private const DEPTH = 16;

    // How the places of the License Keys, of the other values, and of neither
    // are marked, with one character for each of the text.
    private const OF_KEY = 'k';
    private const OF_OTHER = 'o';
    private const OF_NONE = "\0";

    // Two stretches to search that are this close are searched as one.
    private const CLOSE = 32;

    // The bytes of 1,000 escapes in a table of them.
    private const ENDS_LENGTH = 8000;

    /** @var array<string, bool>|null The parts of the License Keys, once looked for. */
    private ?array $keyParts = null;

    /** @var array<string, bool>|null The parts of the other values, once looked for. */
    private ?array $otherParts = null;

    private const UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const LOWER = 'abcdefghijklmnopqrstuvwxyz';

    /** @var array<int, string> The License Keys, in lower case. */
    private array $keys;

    /** @var array<int, string> The other values. */
    private array $others;

    /** Replaces another value, as (hidden) replaces the License Key. */
    private string $withheld;

    /** The fewest characters in a row that are a part of a value, or 0. */
    private int $part;

    /** @var array<int, string> Texts hidden as the License Key is, whole. */
    private array $whole;

    /** Whether a value has a space, which a form writes as a plus sign. */
    private bool $spaced;

    /**
     * Blank values are left out.
     *
     * @param array<?string> $keys The License Keys, found in any letter case
     * @param array<?string> $others The other values
     * @param string $withheld Replaces another value
     * @param int $part The fewest characters in a row from a value that are
     *     hidden as a part of it, or 0 to hide values only whole
     * @param array<string> $whole More texts to hide as the License Key is,
     *     of which no part is looked for
     */
    public function __construct(
        array $keys,
        array $others = [],
        string $withheld = '(hidden)',
        int $part = 0,
        array $whole = []
    ) {
        $this->keys = self::given($keys, true);
        $this->others = self::given($others);
        $this->withheld = $withheld;
        $this->part = $part;
        $this->whole = self::given($whole, true);
        $this->spaced = strpos(implode('', array_merge($this->keys, $this->others)), ' ') !== false;
    }

    /**
     * What to hide for a License Key setting, being the setting whole and,
     * where it joins several keys with a comma or a vertical bar, each of
     * them.
     *
     * @return array<string>
     */
    public static function licenseKeys(?string $setting): array
    {
        $setting = (string) $setting;

        return self::given(array_merge(
            [$setting],
            array_map('trim', explode('|', str_replace(',', '|', $setting)))
        ));
    }

    /**
     * The text with each value replaced. Every value is looked for in the text
     * as it came. The License Key's places are found first, and a match of
     * another value that overlaps one is left out.
     */
    public function hide(string $text): string
    {
        if (count($this->keys) + count($this->others) + count($this->whole) === 0) {
            return $text;
        }
        $readings = $this->readings($text);
        $places = str_repeat(self::OF_NONE, strlen($text));
        $this->mark($places, $readings, array_merge($this->keys, $this->whole), self::OF_KEY);
        $this->mark($places, $readings, $this->others, self::OF_OTHER);
        $end = strlen($text);
        $from = strspn($places, self::OF_NONE);
        if ($from === $end) {
            return $text;
        }
        $result = substr($text, 0, $from);
        while ($from < $end) {
            $kind = $places[$from];
            $size = strspn($places, $kind, $from);
            $result .= $kind === self::OF_NONE
                ? substr($text, $from, $size)
                : ($kind === self::OF_KEY ? '(hidden)' : $this->withheld);
            $from += $size;
        }

        return $result;
    }

    /**
     * The JSON document with each value left out of every string in it, the
     * names of members included, and with every number that is a License Key
     * left out.
     */
    public function hideInJson(string $json): string
    {
        if ($this->hide($json) === $json) {
            return $json;
        }
        json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->hide($json);
        }
        $hidden = preg_replace_callback(
            '/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|-?[0-9][0-9.eE+-]*+/s',
            function (array $match): string {
                $text = $match[0][0] === '"' ? json_decode($match[0]) : $match[0];
                if ($match[0][0] !== '"' && !in_array(self::lower($text), $this->keys, true)) {
                    return $match[0];
                }
                $safe = $this->hide((string) $text);

                return $safe === $text
                    ? $match[0]
                    : (string) json_encode(
                        $safe,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                    );
            },
            $json
        );

        // Where the expression can't run, the document is searched as text.
        return $hidden ?? $this->hide($json);
    }

    /**
     * The JSON document with each value left out of the text of every member
     * whose name ends with the one given, in any letter case and at any depth.
     * The rest of the document may be written in another way.
     */
    public function hideInMembers(string $json, string $name): string
    {
        // Each string in turn, with the string after its colon where it names
        // a member that holds one.
        $hidden = preg_replace_callback(
            '/("[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+")(?:(\s*+:\s*+)("[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"))?/s',
            function (array $match) use ($name): string {
                if (!isset($match[3]) || !self::endsWith((string) json_decode($match[1]), $name)) {
                    return $match[0];
                }
                $text = (string) json_decode($match[3]);
                $safe = $this->hide($text);

                return $safe === $text
                    ? $match[0]
                    : $match[1] . $match[2] . json_encode(
                        $safe,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                    );
            },
            $json
        );
        if ($hidden !== null) {
            return $hidden;
        }

        // Where the expression can't run, the document is written again, or
        // is searched as text where it is not JSON.
        $document = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->hide($json);
        }

        return (string) json_encode(
            $this->withMembersHidden($document, $name),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
                | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * What {@see HiddenText::hideInMembers()} gives, of a document that is read.
     *
     * @param mixed $value
     * @return mixed
     */
    private function withMembersHidden($value, string $name)
    {
        if (!is_array($value) && !$value instanceof \stdClass) {
            return $value;
        }
        $changed = [];
        foreach ((array) $value as $key => $member) {
            $changed[$key] = is_string($member) && $value instanceof \stdClass && self::endsWith((string) $key, $name)
                ? $this->hide($member)
                : $this->withMembersHidden($member, $name);
        }

        return is_array($value) ? $changed : (object) $changed;
    }

    /** Whether a text ends with another, in any letter case. */
    private static function endsWith(string $text, string $end): bool
    {
        return strcasecmp(substr($text, -strlen($end)), $end) === 0;
    }

    /**
     * The License Key alone, to hide without the other values.
     */
    public function keysOnly(): self
    {
        $keys = clone $this;
        $keys->others = [];
        $keys->otherParts = null;

        return $keys;
    }

    /**
     * Leaves the values out of the message of a failure, and out of the
     * arguments in its stack trace, and gives the same failure back.
     * Nothing else in it is read or changed.
     *
     * @param bool $finished Set to whether all of it was searched
     */
    public function clean(\Throwable $failure, bool &$finished = false): \Throwable
    {
        $finished = false;
        try {
            $property = self::ofFailure($failure, 'message');
            $message = $property->getValue($failure);
            if (is_string($message) && ($safe = $this->hide($message)) !== $message) {
                $property->setValue($failure, $safe);
            }
            $this->cleanArguments($failure);
            $finished = true;
        } catch (\Throwable $fixed) {
            // The failure is worth more than one about it.
        }

        return $failure;
    }

    /**
     * Leaves the values out of the arguments in the stack trace of a failure,
     * and of the failures it came from, and changes nothing else. This is for
     * a failure whose message was made from text that is hidden already.
     */
    public function cleanTrace(\Throwable $failure): \Throwable
    {
        for ($each = $failure; $each !== null; $each = $each->getPrevious()) {
            $this->cleanArguments($each);
        }

        return $failure;
    }

    /**
     * An array with the values left out of its strings and its names. An
     * array past DEPTH is replaced whole.
     *
     * @param array<mixed> $items
     * @return array<mixed>
     */
    public function hideInArray(array $items): array
    {
        $changed = false;

        return $this->cleaned($items, $changed);
    }

    /**
     * Leaves the values out of what var_dump() and print_r() show.
     *
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['values' => count($this->keys) + count($this->others)];
    }

    /** A property that PHP itself gives every failure. */
    private static function ofFailure(\Throwable $failure, string $name): \ReflectionProperty
    {
        $property = new \ReflectionProperty(
            $failure instanceof \Exception ? \Exception::class : \Error::class,
            $name
        );
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property;
    }

    /** Leaves the values out of the arguments in a failure's stack trace. */
    private function cleanArguments(\Throwable $failure): void
    {
        $property = self::ofFailure($failure, 'trace');
        $trace = $property->getValue($failure);
        $changed = false;
        $left = self::TRACE_LENGTH;
        foreach ($trace as $at => $frame) {
            if (isset($frame['args'])) {
                $arguments = $this->cleaned($frame['args'], $changed, $left);
                $trace[$at]['args'] = is_array($arguments) ? $arguments : [$arguments];
            }
        }
        if ($changed) {
            $property->setValue($failure, $trace);
        }
    }

    /**
     * An item of an array or an argument with the values left out of its
     * strings and names. An array with no value in it, an object, and a
     * resource are given back as they are. An array past DEPTH, or that counts
     * for more than $left, is replaced whole.
     *
     * @param mixed $value
     * @param bool $changed Set to true where a value was left out
     * @param ?int $left What is left to count, or null to count nothing
     * @return mixed
     */
    private function cleaned($value, bool &$changed, ?int &$left = null, int $depth = 0)
    {
        if (is_string($value)) {
            $size = strlen($value) + self::ITEM_SIZE;
            if ($left !== null && ($size > $left || strlen($value) > self::ARGUMENT_LENGTH)) {
                $safe = '(hidden)';
            } else {
                $left = $left === null ? null : $left - $size;
                $safe = $this->hide($value);
            }
            $changed = $changed || $safe !== $value;

            return $safe;
        }
        if (is_int($value) && in_array((string) $value, $this->keys, true)) {
            $changed = true;

            return '(hidden)';
        }
        if (!is_array($value) || count($value) === 0) {
            return $value;
        }
        $size = count($value) * self::ITEM_SIZE;
        if ($depth > self::DEPTH || ($left !== null && $size > $left)) {
            $changed = true;

            return '(hidden)';
        }
        $left = $left === null ? null : $left - $size;
        $safe = [];
        $within = false;
        foreach ($value as $name => $item) {
            $safe[$this->cleaned($name, $within, $left)] = $this->cleaned($item, $within, $left, $depth + 1);
        }
        $changed = $changed || $within;

        return $within ? $safe : $value;
    }

    /**
     * Marks where the values are in the text, whole and in parts. The License
     * Keys are marked first, and a match of another value that overlaps one is
     * left out whole. Each reading is searched with marks of its own, which
     * are then put on the text as it is written.
     *
     * @param string $places A mark for each character of the text
     * @param array<int, array{string, array<int, string>}> $readings
     * @param array<int, string> $values
     * @param string $kind How they are marked, OF_KEY or OF_OTHER
     */
    private function mark(string &$places, array $readings, array $values, string $kind): void
    {
        if (count($values) === 0) {
            return;
        }
        if ($this->part === 0) {
            $parts = [];
        } elseif ($kind === self::OF_KEY) {
            $parts = $this->keyParts ?? $this->keyParts = $this->partsOf($this->keys);
        } else {
            $parts = $this->otherParts ?? $this->otherParts = $this->partsOf($this->others);
        }
        foreach ($readings as [$text, $escapes]) {
            $lower = $kind === self::OF_KEY || count($parts) > 0 ? self::lower($text) : '';
            $searched = $kind === self::OF_KEY ? $lower : $text;
            $in = array_filter($values, static function (string $value) use ($searched): bool {
                return strpos($searched, substr($value, 0, self::SHORT_LENGTH)) !== false;
            });
            if (count($in) === 0 && count($parts) === 0) {
                continue;
            }
            $marks = self::marksOf($places, $escapes, strlen($text), $kind);
            $found = false;
            foreach ($in as $value) {
                $found = self::find($marks, $searched, $value, $kind) || $found;
            }
            if (count($parts) > 0) {
                $found = $this->findParts($marks, $lower, $parts, $kind) || $found;
            }
            if ($found) {
                $places = self::placesOf($marks, $escapes, $places, $kind);
            }
        }
    }

    /**
     * Marks where a value is in a reading. Gives whether it is there.
     */
    private static function find(string &$marks, string $text, string $value, string $kind): bool
    {
        $length = strlen($value);
        $first = strpos($text, substr($value, 0, self::SHORT_LENGTH));
        if ($first === false) {
            return false;
        }
        $found = false;
        $shorter = [];
        $last = 0;
        foreach (self::open($marks, $length, $first, $kind) as [$from, $end]) {
            if ($length <= self::SHORT_LENGTH) {
                // The next match is kept from one stretch to another.
                if ($first < $from) {
                    $first = strpos($text, $value, $from);
                }
                while ($first !== false && $first + $length <= $end) {
                    self::add($marks, $first, $first + $length, $kind, $last);
                    $found = true;
                    $first = strpos($text, $value, $first + 1);
                }
                if ($first === false) {
                    break;
                }
                continue;
            }
            if ($shorter === []) {
                // For each part match, the longest shorter one that ends at
                // the same place.
                $shorter = [0];
                for ($i = 1, $matched = 0; $i < $length; ++$i) {
                    while ($matched > 0 && $value[$matched] !== $value[$i]) {
                        $matched = $shorter[$matched - 1];
                    }
                    if ($value[$matched] === $value[$i]) {
                        ++$matched;
                    }
                    $shorter[] = $matched;
                }
            }
            for ($i = $from, $matched = 0; $i < $end; ++$i) {
                while ($matched > 0 && $value[$matched] !== $text[$i]) {
                    $matched = $shorter[$matched - 1];
                }
                if ($value[$matched] === $text[$i]) {
                    ++$matched;
                }
                if ($matched === $length) {
                    $matched = $shorter[$matched - 1];
                    self::add($marks, $i + 1 - $length, $i + 1, $kind, $last);
                    $found = true;
                }
            }
        }

        return $found;
    }

    /**
     * Marks where a reading has a run of characters taken from one of the
     * values, in any letter case, so a part of a value is hidden as the whole
     * is. A value shorter than a part is hidden only whole. Gives whether there
     * is one.
     *
     * @param array<string, bool> $parts
     */
    private function findParts(string &$marks, string $lower, array $parts, string $kind): bool
    {
        $found = false;
        $last = 0;
        foreach (self::open($marks, $this->part, 0, $kind) as [$from, $end]) {
            for ($i = $from, $end -= $this->part; $i <= $end; ++$i) {
                if (isset($parts[substr($lower, $i, $this->part)])) {
                    self::add($marks, $i, $i + $this->part, $kind, $last);
                    $found = true;
                }
            }
        }

        return $found;
    }

    /**
     * The stretches of a reading that can hold a match that marks something
     * new, each with where it starts and ends. A match has at least one
     * character that is not marked yet, so a stretch goes as far past those as
     * a match can. No match of another value has a character of a License Key,
     * so its stretches end there.
     *
     * @param int $length How long a match is
     * @param int $first Where the first match can start
     * @return \Generator<int, array{int, int}>
     */
    private static function open(string &$marks, int $length, int $first, string $kind): \Generator
    {
        $size = strlen($marks);
        for ($start = $first; $start < $size; $start = $end) {
            $end = $size;
            if ($kind !== self::OF_KEY) {
                $start += strspn($marks, self::OF_KEY, $start);
                $end = $start + strcspn($marks, self::OF_KEY, $start);
            }
            if ($end - $start < $length) {
                continue;
            }
            $next = $start + strcspn($marks, self::OF_NONE, $start, $end - $start);
            while ($next < $end) {
                $from = max($start, $next - $length + 1);
                do {
                    $past = $next + strspn($marks, self::OF_NONE, $next, $end - $next);
                    $to = min($end, $past + $length - 1);
                    $next = $past + strcspn($marks, self::OF_NONE, $past, $end - $past);
                } while ($next < $end && $next - $length < $to + self::CLOSE);
                yield [$from, $to];
            }
        }
    }

    /**
     * Marks one match, given in the order the matches are in the reading. What
     * the last one marked is not marked again.
     *
     * @param int $last Where the last match ends
     */
    private static function add(string &$marks, int $from, int $to, string $kind, int &$last): void
    {
        for ($i = max($from, $last); $i < $to; ++$i) {
            $marks[$i] = $kind;
        }
        $last = $to;
    }

    /**
     * The marks of a reading, from those of the text as it is written. A
     * character that an escape stands for is marked where all of the escape
     * is. For the other values, one with a mark of a License Key in it has
     * that mark.
     *
     * @param array<int, string> $escapes
     * @param int $length How long the reading is
     */
    private static function marksOf(string $places, array $escapes, int $length, string $kind): string
    {
        if (count($escapes) === 0) {
            return $places;
        }
        if (strspn($places, self::OF_NONE) === strlen($places)) {
            return str_repeat(self::OF_NONE, $length);
        }
        foreach ($escapes as $ends) {
            $marks = '';
            $passed = 0;
            $from = 0;
            for ($at = 0, $end = strlen($ends); $at < $end; $at += self::ENDS_LENGTH) {
                $some = unpack('V*', substr($ends, $at, self::ENDS_LENGTH));
                for ($i = 1, $count = count($some); $i < $count; $i += 2) {
                    $next = $some[$i + 1];
                    // The last character before the end is the escape's.
                    $plain = $some[$i] - $passed - 1;
                    $start = $from + $plain;
                    $size = $next - $start;
                    $mark = $places[$start];
                    if (strspn($places, $mark, $start, $size) !== $size) {
                        $mark = $kind !== self::OF_KEY && strcspn($places, self::OF_KEY, $start, $size) < $size
                            ? self::OF_KEY
                            : self::OF_NONE;
                    }
                    $marks .= $plain > 0 ? substr($places, $from, $plain) . $mark : $mark;
                    $passed = $some[$i];
                    $from = $next;
                }
            }
            $places = $marks . substr($places, $from);
        }

        return $places;
    }

    /**
     * The marks of the text as it is written, with those of one kind that a
     * reading has added.
     *
     * @param array<int, string> $escapes
     */
    private static function placesOf(string $marks, array $escapes, string $places, string $kind): string
    {
        if (count($escapes) === 0) {
            return $marks;
        }
        $result = '';
        $done = 0;
        $starts = [];
        $stops = [];
        $size = strlen($marks);
        for ($from = strcspn($marks, $kind); $from < $size; $from = $to + strcspn($marks, $kind, $to)) {
            $to = $from + strspn($marks, $kind, $from);
            $start = self::place($escapes, $from, $starts);
            $stop = self::place($escapes, $to, $stops);
            $result .= substr($places, $done, $start - $done) . str_repeat($kind, $stop - $start);
            $done = $stop;
        }

        return $result . substr($places, $done);
    }

    /**
     * Each run of characters of the values that is as long as a part.
     *
     * @param array<int, string> $values
     * @return array<string, bool>
     */
    private function partsOf(array $values): array
    {
        $parts = [];
        $left = self::PARTS_LENGTH;
        foreach ($values as $value) {
            if (strlen($value) <= $left) {
                $left -= strlen($value);
                $value = self::lower($value);
                for ($i = strlen($value) - $this->part; $i >= 0; --$i) {
                    $parts[substr($value, $i, $this->part)] = true;
                }
            }
        }

        return $parts;
    }

    /**
     * The text as it is written, and with its escapes decoded in each way it
     * can be read, each with the escapes that were decoded to give it. One
     * that is the same as another is given once.
     *
     * @return array<int, array{string, array<int, string>}>
     */
    private function readings(string $text): array
    {
        $readings = [[$text, []]];
        // The second time is for JSON quoted in a JSON string.
        for ($i = 0; $i < 2 && isset($readings[$i]) && strpos($readings[$i][0], '\\') !== false; ++$i) {
            self::keep($readings, self::decoded($readings[$i], '\\'));
        }
        foreach ($readings as $reading) {
            if (strpos($reading[0], '%') !== false) {
                self::keep($readings, self::decoded($reading, '%'));
            }
            if ($this->spaced && strpos($reading[0], '+') !== false) {
                self::keep($readings, self::decoded($reading, '%+'));
            }
        }

        return $readings;
    }

    /**
     * Adds a reading that is not there yet. Two with the same text are the
     * same where their places in the text as it is written are as well.
     *
     * @param array<int, array{string, array<int, string>}> $readings
     * @param array{string, array<int, string>} $reading
     */
    private static function keep(array &$readings, array $reading): void
    {
        if (!in_array($reading, $readings, true)) {
            $readings[] = $reading;
        }
    }

    /**
     * The reading with each escape that starts with one of the characters in
     * $marks decoded. Each that is longer than what it stands for is kept as
     * where it ends, in the new reading and in the one it is decoded from.
     *
     * @param array{string, array<int, string>} $reading
     * @return array{string, array<int, string>}
     */
    private static function decoded(array $reading, string $marks): array
    {
        [$text, $escapes] = $reading;
        $result = '';
        $ends = '';
        $length = strlen($text);
        for ($from = 0; $from < $length;) {
            $plain = strcspn($text, $marks, $from);
            $result .= substr($text, $from, $plain);
            $from += $plain;
            if ($from >= $length) {
                break;
            }
            $size = 0;
            $value = $marks === '\\'
                ? self::jsonEscape($text, $from, $size)
                : self::percentEscape($text, $from, $size);
            if ($size === 0) {
                $result .= $text[$from++];
                continue;
            }
            $result .= $value;
            $from += $size;
            // One that is as long as what it stands for moves nothing.
            if ($size !== strlen($value)) {
                $ends .= pack('VV', strlen($result), $from);
            }
        }
        if ($ends !== '') {
            $escapes[] = $ends;
        }

        return [$result, $escapes];
    }

    /** What the JSON escape at a place stands for, and its size. */
    private static function jsonEscape(string $text, int $at, int &$size): string
    {
        $letter = $text[$at + 1] ?? '';
        if ($letter === '"' || $letter === '\\' || $letter === '/') {
            $size = 2;

            return $letter;
        }
        $controls = ['b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t"];
        if (isset($controls[$letter])) {
            $size = 2;

            return $controls[$letter];
        }
        $code = self::unicodeEscape($text, $at);
        if ($code === null) {
            return '';
        }
        $size = 6;
        if ($code >= 0xD800 && $code < 0xDC00) {
            $low = self::unicodeEscape($text, $at + 6);
            if ($low !== null && $low >= 0xDC00 && $low < 0xE000) {
                $size = 12;
                $code = 0x10000 + (($code - 0xD800) << 10) + $low - 0xDC00;

                return chr(0xF0 | $code >> 18) . chr(0x80 | $code >> 12 & 0x3F)
                    . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F);
            }
        }
        if ($code < 0x80) {
            return chr($code);
        }

        return $code < 0x800
            ? chr(0xC0 | $code >> 6) . chr(0x80 | $code & 0x3F)
            : chr(0xE0 | $code >> 12) . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F);
    }

    /** The number in the \u escape at a place, or null where there is none. */
    private static function unicodeEscape(string $text, int $at): ?int
    {
        $digits = substr($text, $at + 2, 4);

        return substr($text, $at, 2) === '\\u' && strlen($digits) === 4 && ctype_xdigit($digits)
            ? (int) hexdec($digits)
            : null;
    }

    /** The byte a percent escape, or a plus sign, stands for, and its size. */
    private static function percentEscape(string $text, int $at, int &$size): string
    {
        if ($text[$at] === '+') {
            $size = 1;

            return ' ';
        }
        $digits = substr($text, $at + 1, 2);
        if (strlen($digits) !== 2 || !ctype_xdigit($digits)) {
            return '';
        }
        $size = 3;

        return chr((int) hexdec($digits));
    }

    /**
     * Where a place in a reading is in the text as it is written. It is asked
     * for places in order.
     *
     * @param array<int, string> $escapes
     * @param array<int, array{int, int, int}> $passed For each of $escapes,
     *     how much of it is passed, where its next escape ends, and what the
     *     last one passed adds
     */
    private static function place(array $escapes, int $at, array &$passed): int
    {
        for ($level = count($escapes) - 1; $level >= 0; --$level) {
            [$read, $next, $adds] = $passed[$level] ?? [0, -1, 0];
            while ($next <= $at) {
                if ($next >= 0) {
                    $adds = unpack('V', $escapes[$level], $read + 4)[1] - $next;
                    $read += 8;
                }
                $next = $read < strlen($escapes[$level])
                    ? unpack('V', $escapes[$level], $read)[1]
                    : PHP_INT_MAX;
            }
            $passed[$level] = [$read, $next, $adds];
            $at += $adds;
        }

        return $at;
    }

    /** The text with A to Z in lower case, whatever the locale is. */
    private static function lower(string $text): string
    {
        return strtr($text, self::UPPER, self::LOWER);
    }

    /**
     * The values that aren't blank, each once.
     *
     * @param array<?string> $values
     * @param bool $anyCase Whether to give them in lower case
     * @return array<int, string>
     */
    private static function given(array $values, bool $anyCase = false): array
    {
        $given = array_filter(
            $values,
            static function (?string $value): bool {
                return $value !== null && trim($value) !== '';
            }
        );

        return array_values(array_unique(
            $anyCase ? array_map([self::class, 'lower'], $given) : $given
        ));
    }
}
