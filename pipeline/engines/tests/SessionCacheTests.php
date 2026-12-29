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

namespace fiftyone\pipeline\engines\tests;

use fiftyone\pipeline\engines\SessionCache;
use PHPUnit\Framework\TestCase;

/**
 * The entries SessionCache keeps in a session.
 */
class SessionCacheTests extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $sessionBefore = [];

    private string $idBefore = '';

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? [];
        $this->idBefore = (string) session_id();
        if ($this->idBefore === '') {
            session_id('sessioncachetests');
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore;
        if ($this->idBefore === '') {
            session_id('');
        }
    }

    public function testEachKeyHasItsOwnEntry(): void
    {
        $keys = [
            'text',
            ['header.user-agent' => 'a'],
            ['header.user-agent' => 'b'],
            ['header.user-agent' => "a\xff"],
            ['header.user-agent' => "b\xfe"],
            ['query.51D_a' => '1|first'],
        ];
        $cache = new SessionCache(100);
        foreach ($keys as $i => $key) {
            $this->assertNull($cache->get($key));
            $cache->set($key, $i);
        }
        foreach ($keys as $i => $key) {
            $this->assertSame($i, $cache->get($key));
        }
        $this->assertCount(count($keys), $_SESSION);
    }

    /**
     * The default session handler can't save a name with a bar in it.
     */
    public function testTheNamesOfTheEntriesCanBeSaved(): void
    {
        (new SessionCache(100))->set(['query.51D_a' => '1|first'], 'value');
        foreach (array_keys($_SESSION) as $name) {
            $this->assertMatchesRegularExpression('/^51D_cache_[0-9a-f]{64}$/', (string) $name);
        }
        $this->assertCount(1, $_SESSION);
    }
}
