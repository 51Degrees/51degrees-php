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

namespace fiftyone\pipeline\engines;

/**
 * An extension of the cache class that stores a cache in a user's session
 * if PHP sessions are active.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/caching.md#cache-implementation
 */
class SessionCache extends DataKeyedCache
{
    private int $cacheTime;

    public function __construct(int $cacheTime = 0)
    {
        $this->cacheTime = $cacheTime;
    }

    /**
     * @param string|array<string, mixed> $key
     * @param mixed $value
     */
    public function set($key, $value): void
    {
        $cacheKey = self::sessionKey($key);

        if (session_id()) {
            $cacheEntry = [
                'time' => time(),
                'data' => serialize($value)
            ];

            $_SESSION[$cacheKey] = $cacheEntry;
        }
    }

    /**
     * @param string|array<string, mixed> $key
     * @return mixed
     */
    public function get($key)
    {
        $cacheKey = self::sessionKey($key);

        if (session_id() && isset($_SESSION[$cacheKey])) {
            $cacheEntry = $_SESSION[$cacheKey];

            // Check if timestamp greater than that set

            if (time() - $cacheEntry['time'] < $this->cacheTime) {
                return unserialize($cacheEntry['data']);
            }
            unset($_SESSION[$cacheKey]);

            return null;
        }
    }

    /**
     * The name a cache key's entry has in the session, being a hash, so it
     * holds only characters every session handler can save.
     *
     * @param array<string, mixed>|string $key
     */
    private static function sessionKey($key): string
    {
        $text = json_encode($key);
        if ($text === false) {
            // JSON has no form for some values, such as text that isn't UTF-8.
            try {
                $text = serialize($key);
            } catch (\Throwable $e) {
                $text = '';
            }
        }

        return '51D_cache_' . hash('sha256', $text);
    }
}
