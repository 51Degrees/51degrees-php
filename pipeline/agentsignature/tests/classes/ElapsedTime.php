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

namespace fiftyone\pipeline\agentsignature\tests\classes {
    /**
     * The time hrtime gives the element and its fetcher, which a test moves
     * forward or stops, and the system time the entries of a shared cache
     * are dated by, which a test can also set. This file declares an hrtime
     * and a microtime in their namespaces, which PHP calls in place of its
     * own, so a test that moves the time loads this file before any test runs.
     */
    final class ElapsedTime
    {
        private static int $added = 0;

        private static float $set = 0.0;

        /** The time the clock stopped at, or null while it runs */
        private static ?int $stopped = null;

        public static function advanceMs(int $milliseconds): void
        {
            self::$added += $milliseconds * 1000000;
        }

        /**
         * Stops the time, so that a slow machine changes nothing.
         */
        public static function stop(): void
        {
            self::$stopped = \hrtime(true);
        }

        public static function start(): void
        {
            self::$stopped = null;
        }

        public static function isStopped(): bool
        {
            return self::$stopped !== null;
        }

        /**
         * Lets time pass, which moves both.
         */
        public static function advance(float $seconds): void
        {
            self::$added += (int) round($seconds * 1000000000);
        }

        /**
         * Sets the system time forward, or back where the seconds are
         * negative.
         */
        public static function setSystemTime(float $seconds): void
        {
            self::$set += $seconds;
        }

        public static function systemTime(): float
        {
            return \microtime(true) + self::$added / 1e9 + self::$set;
        }

        /**
         * @return array{0: int, 1: int}|int
         */
        public static function hrtime(bool $asNumber)
        {
            $time = (self::$stopped ?? \hrtime(true)) + self::$added;

            return $asNumber ? $time : [intdiv($time, 1000000000), $time % 1000000000];
        }
    }

    /**
     * The time FakeHttpClient reads, which is the time the element reads.
     *
     * @return array{0: int, 1: int}|int
     */
    function hrtime(bool $asNumber = false)
    {
        return ElapsedTime::hrtime($asNumber);
    }

    /**
     * How FakeHttpClient takes time. Where the time is stopped, this moves
     * it on by what the client would have slept.
     */
    function usleep(int $microseconds): void
    {
        if (ElapsedTime::isStopped()) {
            ElapsedTime::advance($microseconds / 1e6);
        } else {
            \usleep($microseconds);
        }
    }
}

namespace fiftyone\pipeline\agentsignature {
    use fiftyone\pipeline\agentsignature\tests\classes\ElapsedTime;

    /**
     * @return array{0: int, 1: int}|int
     */
    function hrtime(bool $asNumber = false)
    {
        return ElapsedTime::hrtime($asNumber);
    }
}

namespace fiftyone\pipeline\agentsignature\Keys {
    use fiftyone\pipeline\agentsignature\tests\classes\ElapsedTime;

    /**
     * @return array{0: int, 1: int}|int
     */
    function hrtime(bool $asNumber = false)
    {
        return ElapsedTime::hrtime($asNumber);
    }

    /**
     * @return float|string
     */
    function microtime(bool $asFloat = false)
    {
        return $asFloat ? ElapsedTime::systemTime() : \microtime();
    }
}
