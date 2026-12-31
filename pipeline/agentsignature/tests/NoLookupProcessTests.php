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

use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * The client where PHP has no process to look a host name up in.
 */
class NoLookupProcessTests extends TestCase
{
    /**
     * @return array<string, array{array<string>|false, bool}>
     */
    public static function clients(): array
    {
        return [
            'PHP starts no process' => [[PHP_BINARY, '-r', 'echo "[]";', '--'], false],
            'there is no command-line binary' => [false, true],
        ];
    }

    /**
     * @dataProvider clients
     *
     * @param array<string>|false $command
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('clients')]
    public function testAFetchNeedsTheProcessOrALookupOfTheCallersOwn(array|false $command, bool $canStart): void
    {
        $response = $this->fetch(new CurlHttpClient(null, null, null, $command, $canStart), 'https://name.invalid/keys');
        $this->assertSame(CurlHttpClient::LOOKUP_NEEDS_PROCESS, $response);

        $asked = [];
        $own = static function (string $host) use (&$asked): array {
            $asked[] = $host;

            return [];
        };
        $response = $this->fetch(new CurlHttpClient(null, $own, null, $command, $canStart), 'https://name.invalid/keys');
        $this->assertSame(CurlHttpClient::NO_ADDRESS, $response);
        $this->assertSame(['name.invalid'], $asked);
    }

    /**
     * Why a fetch failed.
     */
    private function fetch(CurlHttpClient $client, string $url): ?string
    {
        $response = $client->start($url, [], 1000, 2000)->wait(2000);
        $this->assertNotNull($response, 'The request did not finish.');

        return $response->error;
    }
}
