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

namespace fiftyone\pipeline\agentsignature\tests;

use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\agentsignature\AgentSignatureElementBuilder;
use fiftyone\pipeline\agentsignature\Http\ChildLookup;
use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lookup process the element's own client starts for a host name: the
 * real command and the code it runs, on localhost so no name outside the
 * machine is looked up, and a process that can't start, that prints
 * nothing, that prints what isn't a list of addresses, or that never ends.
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
        $this->assertFalse($lookup->failed());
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
        $this->assertTrue($lookup->failed());
    }

    public function testAProcessThatPrintsNothingGivesNoAddress(): void
    {
        $lookup = new ChildLookup([PHP_BINARY, '-r', '', '--', 'localhost']);

        $this->assertSame([], self::finish($lookup));
        $this->assertTrue($lookup->failed());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAListOfAddresses(): array
    {
        return [
            'not JSON' => ['echo "127.0.0.1";'],
            'a JSON object' => ['echo json_encode(["a" => "127.0.0.1"]);'],
            'an object with number keys out of order' => ['echo json_encode([1 => "127.0.0.1", 0 => "::1"]);'],
            'numbers' => ['echo json_encode([127, 1]);'],
            'a list then an error' => ['echo json_encode(["127.0.0.1"]); exit(1);'],
        ];
    }

    /**
     * @dataProvider notAListOfAddresses
     */
    #[DataProvider('notAListOfAddresses')]
    public function testAProcessThatPrintsNoListOfAddressesGivesNoAddress(string $code): void
    {
        $lookup = new ChildLookup([PHP_BINARY, '-r', $code, '--', 'localhost']);

        $this->assertSame([], self::finish($lookup));
        $this->assertTrue($lookup->failed());
    }

    public function testAProcessThatPrintsWithoutEndIsStoppedAtItsOutputLimit(): void
    {
        // The process never ends, so only the output limit ends the lookup.
        // It rests after each write, so a lookup with no limit would hold
        // little by the time finish() gives up.
        $lookup = new ChildLookup([
            PHP_BINARY,
            '-r',
            'while (true) { echo str_repeat("1", 8192); usleep(1000); }',
            '--',
            'localhost',
        ]);

        $this->assertSame([], self::finish($lookup));
        $this->assertTrue($lookup->failed());
    }

    public function testAProcessThatPrintsSlowlyIsReadOnlyForTheTimeGiven(): void
    {
        // A byte about every 10 ms for 3 s, then the list. It goes by the
        // clock, as some systems sleep for longer than they are asked to.
        $lookup = new ChildLookup([
            PHP_BINARY,
            '-r',
            '$end = hrtime(true) + 3e9; while (hrtime(true) < $end) { echo " "; usleep(10000); } echo json_encode(["127.0.0.1"]);',
            '--',
            'localhost',
        ]);
        $started = hrtime(true);

        $addresses = $lookup->poll(300);

        $this->assertLessThan(1.5, (hrtime(true) - $started) / 1e9, 'The read went on past the time it was given.');
        $this->assertNull($addresses, 'The read went on until the process ended.');
        $this->assertSame(['127.0.0.1'], self::finish($lookup));
        $this->assertFalse($lookup->failed());
    }

    public function testAProcessWhoseOutputCannotBeWaitedOnIsStopped(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('This test fills the descriptor numbers select can wait on, which Windows does not number that way.');
        }
        // A Mac allows 256 open files unless told otherwise.
        $limits = function_exists('posix_getrlimit') ? posix_getrlimit() : false;
        $soft = is_array($limits) && is_numeric($limits['soft openfiles']) ? (int) $limits['soft openfiles'] : null;
        $hard = is_array($limits) && is_numeric($limits['hard openfiles']) ? (int) $limits['hard openfiles'] : POSIX_RLIMIT_INFINITY;
        if ($soft !== null && $soft < 2048) {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, 2048, $hard);
        }
        // Past the 1,024 descriptors select can wait on, so the process's
        // output gets a number select refuses.
        $files = [];
        try {
            set_error_handler(static fn (): bool => true);
            try {
                while (count($files) < 1100 && is_resource($file = fopen(__FILE__, 'r'))) {
                    $files[] = $file;
                }
            } finally {
                restore_error_handler();
            }
            if (count($files) < 1100) {
                $this->markTestSkipped('This PHP cannot open 1,100 files at once.');
            }
            $lookup = new ChildLookup([PHP_BINARY, '-r', 'usleep(500000); echo json_encode(["127.0.0.1"]);', '--', 'localhost']);
            $started = hrtime(true);

            $addresses = $lookup->poll(2000);
            $seconds = (hrtime(true) - $started) / 1e9;
            $lookup->stop();
        } finally {
            foreach ($files as $file) {
                fclose($file);
            }
            if ($soft !== null && $soft < 2048) {
                posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
            }
        }

        $this->assertSame([], $addresses);
        $this->assertTrue($lookup->failed());
        $this->assertLessThan(1.0, $seconds, 'The read went on waiting on output it could not wait on.');
    }

    public function testASignalWhileTheLookupIsReadDoesNotFailIt(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            $this->markTestSkipped('This test sends a signal, which needs the pcntl and posix extensions.');
        }
        $signals = 0;
        $before = pcntl_signal_get_handler(SIGUSR1);
        // Not restarted, so the signal ends the wait in select.
        pcntl_signal(SIGUSR1, static function () use (&$signals): void {
            $signals++;
        }, false);
        try {
            $lookup = new ChildLookup([
                PHP_BINARY,
                '-r',
                'usleep(100000); posix_kill(posix_getppid(), SIGUSR1); usleep(100000); echo json_encode(["127.0.0.1"]);',
                '--',
                'localhost',
            ]);
            $addresses = self::finish($lookup);
            pcntl_signal_dispatch();
        } finally {
            pcntl_signal(SIGUSR1, $before);
        }

        $this->assertSame(1, $signals, 'The signal did not arrive.');
        $this->assertSame(['127.0.0.1'], $addresses);
        $this->assertFalse($lookup->failed());
    }

    public function testALookupWhoseProcessTheSystemReapsGivesItsAddresses(): void
    {
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('This test ignores SIGCHLD, which needs the pcntl extension.');
        }
        $before = pcntl_signal_get_handler(SIGCHLD);
        pcntl_signal(SIGCHLD, SIG_IGN);
        try {
            $lookup = new ChildLookup([PHP_BINARY, '-r', 'echo json_encode(["127.0.0.1"]);', '--', 'localhost']);
            $addresses = self::finish($lookup);
        } finally {
            pcntl_signal(SIGCHLD, $before);
        }

        $this->assertSame(['127.0.0.1'], $addresses);
        $this->assertFalse($lookup->failed());
    }

    public function testAFetchWhoseLookupProcessFailsSaysSo(): void
    {
        $client = new CurlHttpClient(null, null, null, [PHP_BINARY, '-r', 'exit(1);', '--'], true);

        $transfer = $client->start('https://directory.example/keys', [], 1000, 5000);
        $response = null;
        $end = microtime(true) + 10;
        while ($response === null && microtime(true) < $end) {
            $response = $transfer->wait(200);
        }

        $this->assertNotNull($response);
        $this->assertSame(CurlHttpClient::LOOKUP_FAILED, $response->error);
    }

    public function testWithNoBinaryGivenTheLookupRunsOnTheCommandLineBinaryOrPhpInPhpsBinFolder(): void
    {
        $php = DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';

        $this->assertSame(PHP_BINARY, CurlHttpClient::phpPath('cli'));
        $this->assertSame(PHP_BINDIR . DIRECTORY_SEPARATOR . $php, CurlHttpClient::phpPath('fpm-fcgi'));
        $this->assertSame(PHP_BINDIR . DIRECTORY_SEPARATOR . $php, CurlHttpClient::phpPath('apache2handler'));
    }

    public function testABinaryOutsideOpenBasedirGivesNoCommandAndNoWarning(): void
    {
        // The folder holding vendor, and the one the bootstrap has PHPs it
        // starts log to, but not PHP's bin folder.
        $loader = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        $allowed = [(string) realpath(dirname((string) $loader, 3)), (string) realpath(sys_get_temp_dir())];
        $this->assertStringStartsNotWith($allowed[0], (string) realpath(PHP_BINDIR));
        $this->assertStringStartsNotWith($allowed[1], (string) realpath(PHP_BINDIR));
        $output = [];
        $code = 1;

        exec(
            escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('open_basedir=' . implode(PATH_SEPARATOR, $allowed)) . ' ' .
                escapeshellarg(__DIR__ . '/scripts/lookup-command.php') . ' 2>&1',
            $output,
            $code
        );

        $this->assertSame(0, $code, implode("\n", $output));
        $this->assertSame(['false'], $output);
    }

    public function testALookupPhpPathThatIsNotAnExecutableFileIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('LookupPhpPath');

        (new AgentSignatureElementBuilder())->setLookupPhpPath(__DIR__ . '/scripts/no-such-binary')->build();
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
     * @return array<string, array{string}>
     */
    public static function waysARequestEnds(): array
    {
        return [
            'an exception' => ['exception'],
            'a fatal error' => ['fatal'],
            'running out of memory' => ['memory'],
        ];
    }

    /**
     * @dataProvider waysARequestEnds
     */
    #[DataProvider('waysARequestEnds')]
    public function testALookupStillRunningWhenTheRequestEndsWithAnErrorIsStopped(string $end): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('This test asks whether the lookup process is running with kill, which Windows does not have.');
        }
        if ($end === 'memory' && !self::runsShutdownFunctionsWhenOutOfMemory()) {
            $this->markTestSkipped('This PHP ends without running its shutdown functions where a script runs out of memory, so nothing in PHP can stop the lookup then.');
        }
        $pidFile = sys_get_temp_dir() . '/lookup-' . bin2hex(random_bytes(4)) . '.pid';
        $output = [];
        $code = 0;
        try {
            exec(
                '_51DEGREES_TEST_LOOKUP_PID=' . escapeshellarg($pidFile) . ' ' .
                // The error is the one the script means to end with, so it
                // is neither logged nor shown.
                escapeshellarg(PHP_BINARY) . ' -d log_errors=0 -d display_errors=0 ' .
                escapeshellarg(__DIR__ . '/scripts/fatal-after-lookup.php') . ' ' . $end . ' 2>&1',
                $output,
                $code
            );
            $pid = is_file($pidFile) ? (int) file_get_contents($pidFile) : 0;
        } finally {
            if (is_file($pidFile)) {
                unlink($pidFile);
            }
        }

        $this->assertNotSame(0, $code, 'The request did not end with its error: ' . implode("\n", $output));
        $this->assertGreaterThan(0, $pid, 'The lookup process did not start: ' . implode("\n", $output));
        $running = self::isRunning($pid);
        if ($running) {
            posix_kill($pid, 9);
        }
        $this->assertFalse($running, 'The lookup process is still running after the request ended with an error.');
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

    /**
     * Whether a process with the id is running, as kill -0 tells.
     */
    /**
     * Whether this PHP runs its shutdown functions after a script runs out
     * of memory, which some builds of PHP 8.0 and 8.1 do not.
     */
    private static function runsShutdownFunctionsWhenOutOfMemory(): bool
    {
        $output = [];
        $code = 0;
        exec(
            escapeshellarg(PHP_BINARY) . ' -d log_errors=0 -d display_errors=0 -r ' .
            escapeshellarg('register_shutdown_function(static function (): void { echo "shutdown ran"; }); ' .
                'ini_set("memory_limit", "16M"); str_repeat("x", 64 * 1024 * 1024);') . ' 2>&1',
            $output,
            $code
        );

        return str_contains(implode("\n", $output), 'shutdown ran');
    }

    private static function isRunning(int $pid): bool
    {
        $output = [];
        $code = 1;
        exec('kill -0 ' . $pid . ' 2>/dev/null', $output, $code);

        return $code === 0;
    }
}
