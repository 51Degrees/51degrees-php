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

namespace fiftyone\pipeline\did\tests;

use DateTimeImmutable;
use DateTimeZone;
use fiftyone\pipeline\did\CloudException;
use fiftyone\pipeline\did\DidClient;
use fiftyone\pipeline\did\FodId;
use fiftyone\pipeline\did\FodIdLayout;
use fiftyone\pipeline\tests\PhpMessage;
use PHPUnit\Framework\TestCase;
use SwanCommunity\Owid\Crypto;
use Throwable;

/**
 * The client's own transport against two stand-in clouds, each a PHP
 * built-in server running redirect-stand-in.php. The first answers every
 * call with a redirect to the second. Each call fails with the endpoint and
 * the status, and the second stand-in receives nothing.
 */
class RedirectTest extends TestCase
{
    private const RESOURCE = 'AQS5HKcyRESOURCE';
    private const LICENCE = 'LICENCEKEYNEVERINURL';
    private const SEALED_RESULT = 'SEALEDRESULTVALUE';
    private const TRANSACTION = 'TRANSACTIONVALUE';

    // How long a stand-in has to start listening.
    private const START_SECONDS = 30;

    // How long to wait before trying a stand-in that is not yet listening
    // again.
    private const RETRY_MICROSECONDS = 100000;

    /**
     * The stand-ins started by the test, each with its process, folder
     * and address.
     *
     * @var array<int, array{process: resource, folder: string, address: string}>
     */
    private array $standIns = [];

    protected function tearDown(): void
    {
        foreach ($this->standIns as $standIn) {
            proc_terminate($standIn['process']);
            proc_close($standIn['process']);
            foreach ((array) glob($standIn['folder'] . '/*') as $file) {
                unlink((string) $file);
            }
            rmdir($standIn['folder']);
        }
        $this->standIns = [];
    }

    public function testNoCallFollowsARedirect(): void
    {
        $second = $this->start();
        $first = $this->start();
        $base = 'http://' . $first['address'] . '/api/v4/';
        foreach ([302, 307] as $status) {
            file_put_contents(
                $first['folder'] . '/answer.json',
                json_encode([
                    'status' => $status,
                    'location' => 'http://' . $second['address'],
                ])
            );
            foreach ($this->everyCall() as $name => [$path, $call]) {
                $about = "{$name}, answered {$status}";
                $this->clear($first);
                $this->clear($second);
                $client = new DidClient(self::RESOURCE, self::LICENCE, $base);
                $thrown = null;
                try {
                    $call($client);
                } catch (Throwable $exception) {
                    $thrown = $exception;
                }
                $this->assertCount(1, $this->requests($first), $about);
                $this->assertSame([], $this->requests($second), $about);
                $this->assertInstanceOf(CloudException::class, $thrown, $about);
                $message = $thrown->getMessage();
                $this->assertSame($status, $thrown->getStatusCode(), $about);
                $this->assertStringContainsString(
                    "The endpoint {$base}{$path} answered {$status}, "
                    . 'a redirect',
                    $message,
                    $about
                );
                foreach ([
                    self::RESOURCE,
                    self::LICENCE,
                    self::SEALED_RESULT,
                    self::TRANSACTION,
                    $second['address'],
                ] as $hidden) {
                    $this->assertStringNotContainsString(
                        $hidden,
                        $message,
                        $about
                    );
                }
                $this->assertSame('', $thrown->getBody(), $about);
            }
        }
    }

    /**
     * Each call the client makes, with the path its errors name.
     *
     * @return array<string, array{string, callable(DidClient): mixed}>
     */
    private function everyCall(): array
    {
        $matchKey = '';
        for ($i = 0; $i < FodIdLayout::MATCH_KEY_LENGTH; $i++) {
            $matchKey .= chr(0x20 + $i);
        }
        $id = FodId::fromOwid(Envelopes::owid(
            Crypto::new(),
            '51degrees.com',
            new DateTimeImmutable('2026-08-03T00:00:00', new DateTimeZone('UTC')),
            chr(0x05) . pack('V', 0x12345678) . $matchKey
        ));
        return [
            'key list' => [
                'id/key',
                static fn (DidClient $client) => $client->publicKeys(),
            ],
            'verify' => [
                'id/verify',
                static fn (DidClient $client) => $client->verify($id),
            ],
            'detailed verify' => [
                'id/verify',
                static fn (DidClient $client) => $client->verifyDetailed($id),
            ],
            'redeem' => [
                'id/redeem',
                static fn (DidClient $client) => $client->redeem(
                    $id,
                    self::SEALED_RESULT,
                    self::TRANSACTION
                ),
            ],
        ];
    }

    /**
     * Starts a stand-in in a folder of its own and waits until it listens.
     *
     * @return array{process: resource, folder: string, address: string}
     */
    private function start(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket, 'No free port was found.');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $folder = sys_get_temp_dir() . '/did-redirect-'
            . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($folder), "{$folder} could not be made.");
        $process = proc_open(
            [
                PHP_BINARY,
                '-S',
                $address,
                '-t',
                $folder,
                __DIR__ . '/redirect-stand-in.php',
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $folder . '/server.log', 'w'],
                2 => ['file', $folder . '/server.log', 'a'],
            ],
            $pipes,
            $folder,
            getenv()
        );
        $this->assertIsResource($process, 'A stand-in could not start.');
        fclose($pipes[0]);
        $standIn = [
            'process' => $process,
            'folder' => $folder,
            'address' => $address,
        ];
        $this->standIns[] = $standIn;
        $deadline = microtime(true) + self::START_SECONDS;
        do {
            $connection = PhpMessage::take(
                static fn () => stream_socket_client("tcp://{$address}")
            );
            if ($connection !== false) {
                fclose($connection);
                return $standIn;
            }
            usleep(self::RETRY_MICROSECONDS);
        } while (microtime(true) < $deadline);
        $this->fail("The stand-in at {$address} did not start listening.");
    }

    /**
     * The requests the stand-in received since it was last cleared, each
     * as its method and its path with the query.
     *
     * @param array{folder: string} $standIn
     * @return string[]
     */
    private function requests(array $standIn): array
    {
        $log = $standIn['folder'] . '/requests.log';
        return is_file($log)
            ? (array) file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            : [];
    }

    /**
     * Forgets the requests the stand-in received.
     *
     * @param array{folder: string} $standIn
     */
    private function clear(array $standIn): void
    {
        $log = $standIn['folder'] . '/requests.log';
        if (is_file($log)) {
            unlink($log);
        }
    }
}
