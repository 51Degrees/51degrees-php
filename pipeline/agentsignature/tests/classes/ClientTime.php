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
     * The time the element's own client goes by, which a test can stop and
     * then move itself, so that a slow machine changes nothing. This file
     * declares an hrtime and a curl_multi_select in the client's namespace,
     * which PHP calls in place of its own, so a test that uses it loads this
     * file before any test runs. Until a test stops the time, both do what
     * PHP's own do.
     */
    final class ClientTime
    {
        /**
         * How many times in a row a wait finds nothing before the time moves
         * on anyway, as a curl that connects within its first call can have
         * nothing to report. It is about 10 seconds.
         */
        private const EMPTY_WAITS = 200;

        /** The time the clock stopped at, from PHP's hrtime, or null while it runs. */
        private static ?int $stopped = null;

        private static int $added = 0;

        /** Whether a wait for curl's socket waits, rather than moving the time. */
        private static bool $waits = false;

        private static int $empty = 0;

        /** How far the time moves once curl's socket is ready. */
        private static int $moveOnceReady = 0;

        public static function stop(): void
        {
            self::$stopped = \hrtime(true);
            self::$added = 0;
            self::$waits = false;
            self::$moveOnceReady = 0;
        }

        public static function start(): void
        {
            self::$stopped = null;
        }

        /**
         * The milliseconds the time has moved since it stopped.
         */
        public static function moved(): float
        {
            return self::$added / 1000000;
        }

        public static function move(int $milliseconds): void
        {
            self::$added += $milliseconds * 1000000;
        }

        /**
         * For an address that never answers. Each wait for curl's socket
         * moves the time and doesn't wait.
         */
        public static function moveWhileWaiting(): void
        {
            self::$waits = false;
        }

        /**
         * For an address that answers. Each wait for curl's socket waits,
         * however long that takes, and the time stands still. Once the socket
         * is ready, the time moves by the milliseconds given.
         */
        public static function waitUntilReady(int $thenMove = 0): void
        {
            self::$waits = true;
            self::$empty = 0;
            self::$moveOnceReady = $thenMove;
        }

        /**
         * @return array{0: int, 1: int}|int
         */
        public static function hrtime(bool $asNumber)
        {
            if (self::$stopped === null) {
                return \hrtime($asNumber);
            }
            $time = self::$stopped + self::$added;

            return $asNumber ? $time : [intdiv($time, 1000000000), $time % 1000000000];
        }

        /**
         * @param \CurlMultiHandle|resource $multi
         */
        public static function select($multi, float $seconds): int
        {
            if (self::$stopped === null) {
                return \curl_multi_select($multi, $seconds);
            }
            $ready = \curl_multi_select($multi, self::$waits ? $seconds : 0);
            if (!self::$waits) {
                self::$added += $ready > 0 ? 0 : (int) round($seconds * 1000000000);
            } elseif ($ready > 0 || ++self::$empty >= self::EMPTY_WAITS) {
                self::move(self::$moveOnceReady);
                self::$moveOnceReady = 0;
            }

            return $ready;
        }
    }
}

namespace fiftyone\pipeline\agentsignature\Http {
    use fiftyone\pipeline\agentsignature\tests\classes\ClientTime;

    /**
     * @return array{0: int, 1: int}|int
     */
    function hrtime(bool $asNumber = false)
    {
        return ClientTime::hrtime($asNumber);
    }

    /**
     * @param \CurlMultiHandle|resource $multi
     */
    function curl_multi_select($multi, float $seconds = 1.0): int
    {
        return ClientTime::select($multi, $seconds);
    }
}
