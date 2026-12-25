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

use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\agentsignature\AgentSignatureElementBuilder;
use fiftyone\pipeline\agentsignature\Http\ChildLookup;
use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * The lookup process the element's own client starts for a host name: the
 * real command and the code it runs, on a name the hosts file gives so no
 * network is used, and a process that can't start, that prints nothing,
 * that prints what isn't a list of addresses, or that never ends.
 */
class ChildLookupTests extends TestCase
{
    protected function setUp(): void
    {
        if (!ChildLookup::canStart()) {
            $this->markTestSkipped('This PHP cannot start a process, as disable_functions turns proc_open off.');
        }
    }

    public function testTheLookupCommandGivesTheAddressOfANameInTheHostsFile(): void
    {
        $command = CurlHttpClient::lookupCommand(null);
        $this->assertIsArray($command, 'There is no PHP command-line binary to run the lookup with.');

        $lookup = new ChildLookup(array_merge($command, ['localhost']));
        $addresses = self::finish($lookup);

        $this->assertContains('127.0.0.1', $addresses);
    }

    public function testTheLookupCommandGivesTheNameAsTheCodesOneArgument(): void
    {
        $command = CurlHttpClient::lookupCommand(PHP_BINARY);
        $this->assertIsArray($command);
        // The command as the client makes it, with code that prints the
        // arguments it gets in place of the lookup.
        $code = array_search(ChildLookup::CODE, $command, true);
        $this->assertIsInt($code, 'The command does not run the lookup code.');
        $command[$code] = 'echo json_encode(array_slice($argv, 1));';

        $addresses = self::finish(new ChildLookup(array_merge($command, ['-n.example'])));

        $this->assertSame(['-n.example'], $addresses);
    }

    public function testAProcessThatCannotStartGivesNoAddress(): void
    {
        $lookup = new ChildLookup([__DIR__ . '/scripts/no-such-binary', '--', 'localhost']);

        $this->assertSame([], self::finish($lookup));
    }

    public function testAProcessThatPrintsNothingGivesNoAddress(): void
    {
        $lookup = new ChildLookup([PHP_BINARY, '-r', '', '--', 'localhost']);

        $this->assertSame([], self::finish($lookup));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAListOfAddresses(): array
    {
        return [
            'not JSON' => ['echo "127.0.0.1";'],
            'numbers' => ['echo json_encode([127, 1]);'],
        ];
    }

    /**
     * @dataProvider notAListOfAddresses
     */
    public function testAProcessThatPrintsNoListOfAddressesGivesNoAddress(string $code): void
    {
        $lookup = new ChildLookup([PHP_BINARY, '-r', $code, '--', 'localhost']);

        $this->assertSame([], self::finish($lookup));
    }

    public function testWithNoBinaryGivenTheLookupRunsOnTheCommandLineBinaryOrPhpInPhpsBinFolder(): void
    {
        $php = DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';

        $this->assertSame(PHP_BINARY, CurlHttpClient::phpPath('cli'));
        $this->assertSame(PHP_BINDIR . DIRECTORY_SEPARATOR . $php, CurlHttpClient::phpPath('fpm-fcgi'));
        $this->assertSame(PHP_BINDIR . DIRECTORY_SEPARATOR . $php, CurlHttpClient::phpPath('apache2handler'));
    }

    public function testALookupPhpPathThatIsNotAStringIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('LookupPhpPath');

        new AgentSignatureElement(['LookupPhpPath' => 42]);
    }

    public function testALookupPhpPathThatIsAPhpBinaryIsTaken(): void
    {
        $element = (new AgentSignatureElementBuilder())->setLookupPhpPath(PHP_BINARY)->build();

        $this->assertNotNull($element);
        $this->assertSame([PHP_BINARY, '-d', 'display_errors=0', '-r', ChildLookup::CODE, '--'], CurlHttpClient::lookupCommand(PHP_BINARY));
        $this->assertFalse(CurlHttpClient::lookupCommand(__DIR__ . '/scripts/no-such-binary'));
    }

    /**
     * Polls the lookup until it gives its addresses, for up to 10 s.
     *
     * @return array<string>
     */
    private static function finish(ChildLookup $lookup): array
    {
        $end = microtime(true) + 10;
        while (microtime(true) < $end) {
            $addresses = $lookup->poll(200);
            if ($addresses !== null) {
                return $addresses;
            }
        }
        self::fail('The lookup gave no answer within 10 s.');
    }
}
