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
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\Keys\DirectoryEntry;
use fiftyone\pipeline\agentsignature\Keys\DirectoryFetcher;
use fiftyone\pipeline\agentsignature\Keys\HostClock;
use fiftyone\pipeline\agentsignature\tests\classes\ArrayCache;
use fiftyone\pipeline\agentsignature\tests\classes\ElapsedTime;
use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\core\FlowData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/classes/ElapsedTime.php';

/**
 * Key directories are cached by each element, and also in a PSR-16 cache
 * where the application supplies one, so they last across requests that
 * each build their own Pipeline.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
class SharedCacheTests extends TestCase
{
    private float $now = Harness::NOW;

    public function testASecondElementReusesTheDirectoryFromASuppliedCache(): void
    {
        $cache = new ArrayCache();
        $first = $this->element(Harness::answering(), $cache);
        $secondClient = new FakeHttpClient();
        $second = $this->element($secondClient, $cache);

        $one = self::processed($first);
        $two = self::processed($second);

        $this->assertSame('Verified', Harness::status($one));
        $this->assertSame('Verified', Harness::status($two));
        $this->assertSame(1, $first->fetchCount());
        $this->assertSame(0, $second->fetchCount());
        $this->assertSame([], $secondClient->started);
        $this->assertTrue(Harness::isCrawler($two));
    }

    public function testWithNoCacheSuppliedEachElementKeepsItsOwnDirectories(): void
    {
        $firstClient = Harness::answering();
        $secondClient = Harness::answering();
        $first = $this->element($firstClient, null);
        $second = $this->element($secondClient, null);

        $this->assertSame('Verified', Harness::status(self::processed($first)));
        $this->assertSame('Verified', Harness::status(self::processed($first)));
        $this->assertSame('Verified', Harness::status(self::processed($second)));

        $this->assertSame(1, $first->fetchCount());
        $this->assertCount(1, $firstClient->started);
        $this->assertSame(1, $second->fetchCount());
        $this->assertCount(1, $secondClient->started);
    }

    public function testAFailureIsNotShared(): void
    {
        $cache = new ArrayCache();
        $failing = (new FakeHttpClient())->addStatus(RequestSigner::DIRECTORY_URL, 500);
        $first = self::processed($this->element($failing, $cache));
        $answering = Harness::answering();

        $second = self::processed($this->element($answering, $cache));

        $this->assertSame('DirectoryUnavailable', Harness::reason($first));
        $this->assertSame('Verified', Harness::status($second));
        $this->assertCount(1, $answering->started);
        $this->assertCount(1, array_filter($cache->values, static fn ($value): bool => isset($value['success'])));
    }

    /**
     * Each request builds an element of its own, as under PHP-FPM. Each
     * warning fills one of 1,000 places, and a failure whose place is filled
     * is logged at debug level.
     */
    public function testEachWarningOfAFailedFetchFillsAPlaceInTheSuppliedCache(): void
    {
        $cache = new ArrayCache();
        $levels = [];
        for ($i = 0; $i < 12000; ++$i) {
            $levels[] = $this->levelOfAFailure('https://agent' . $i . '.example', $cache);
        }

        $this->assertCount(1000, $cache->values);
        $this->assertSame(1000, $cache->writes);
        $this->assertSame(['warning' => 1000, 'debug' => 11000], array_count_values($levels));
        foreach (array_keys($cache->values) as $key) {
            $this->assertMatchesRegularExpression('~^[A-Za-z0-9_.]{1,64}$~', $key);
            $this->assertSame(60 * 60, $cache->ttls[$key]);
        }
    }

    /**
     * Sixteen requests at a time read the cache before any of them writes to
     * it, so only those that share an empty place each write its warning.
     */
    public function testTheLimitHoldsForRequestsThatRunTogether(): void
    {
        $cache = new class () extends ArrayCache {
            /** @var array<string, mixed> */
            public array $waiting = [];

            public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
            {
                $this->waiting[$key] = $value;

                return true;
            }
        };
        $levels = [];
        for ($i = 0; $i < 12000; ++$i) {
            $levels[] = $this->levelOfAFailure('https://agent' . $i . '.example', $cache);
            if ($i % 16 === 15) {
                $cache->values = $cache->waiting + $cache->values;
                $cache->waiting = [];
            }
        }

        $this->assertLessThanOrEqual(1020, array_count_values($levels)['warning']);
        $this->assertCount(1000, $cache->values);
    }

    /**
     * Two requests find the same place empty, and the second writes to it
     * before the first reads back what it wrote, so only the second has the
     * warning.
     */
    public function testARequestThatLosesItsPlaceToAnotherIsLoggedAtDebugLevel(): void
    {
        $cache = new class () extends ArrayCache {
            public ?\Closure $other = null;

            public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
            {
                $other = $this->other;
                $this->other = null;
                if ($other !== null) {
                    // The other request has already found the place empty.
                    $other();

                    return true;
                }

                return parent::set($key, $value, $ttl);
            }
        };
        $second = null;
        $cache->other = function () use ($cache, &$second): void {
            $second = $this->levelOfAFailure('https://agent.example', $cache);
        };

        $first = $this->levelOfAFailure('https://agent.example', $cache);

        $this->assertSame(['debug', 'warning'], [$first, $second]);
        $this->assertCount(1, $cache->values);
    }

    public function testACacheThatFailsAsAPlaceIsReadBackLeavesTheWarning(): void
    {
        $cache = new class () extends ArrayCache {
            public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
            {
                parent::set($key, $value, $ttl);
                $this->broken = true;

                return true;
            }
        };

        $this->assertSame('warning', $this->levelOfAFailure('https://agent.example', $cache));
        $this->assertSame(2, $cache->writes + $cache->reads);
    }

    public function testAnAddressWhosePlaceIsTakenIsLoggedAtDebugLevel(): void
    {
        $cache = new ArrayCache();
        for ($i = 0; $i < 500; ++$i) {
            $url = 'https://agent' . $i . '.example';
            if ($this->levelOfAFailure($url, $cache) === 'debug') {
                $this->assertSame('warning', $this->levelOfAFailure($url, new ArrayCache()));

                return;
            }
        }
        $this->fail('No two of 500 addresses share a place.');
    }

    /**
     * The cache here drops nothing, so it is the clock that ends the hour.
     */
    public function testAPlaceInTheSuppliedCacheIsEmptyAgainAfterAnHour(): void
    {
        $cache = new ArrayCache();
        $levels = [];
        foreach ([0, 60 * 60 - 1, 1, 0] as $seconds) {
            $this->now += $seconds;
            $levels[] = $this->levelOfAFailure('https://agent.example', $cache);
        }

        $this->assertSame(['warning', 'debug', 'warning', 'debug'], $levels);
    }

    public function testAnAddressInTheSuppliedCacheHasAWarningForEachKindOfDocument(): void
    {
        $cache = new ArrayCache();
        $levels = [];
        foreach (['directory', 'directory', 'jwks_uri', 'jwks_uri', 'cimd', 'cimd', 'directory'] as $type) {
            $levels[] = $this->levelOfAFailure('https://agent.example', $cache, $type);
        }

        $this->assertSame(['warning', 'debug', 'warning', 'debug', 'warning', 'debug', 'debug'], $levels);
    }

    public function testAnAddressIsWarnedOfOnceAcrossElementsThatShareACache(): void
    {
        $cache = new ArrayCache();

        $this->assertSame('warning', $this->levelOfAFailure('https://agent.example', $cache));
        $this->assertSame('debug', $this->levelOfAFailure('https://agent.example', $cache));
        $this->assertSame('warning', $this->levelOfAFailure('https://agent.example', new ArrayCache()));
        $this->assertSame('warning', $this->levelOfAFailure('https://agent.example', null));
    }

    public function testACacheThatFailsOrHoldsSomethingElseStillHasTheWarningAndTheAnswer(): void
    {
        $broken = new ArrayCache();
        $broken->broken = true;
        $caches = [$broken];
        foreach (['text', -5, 1.5, null, [], PHP_INT_MAX, new \stdClass()] as $value) {
            $cache = new class ($value) extends ArrayCache {
                private mixed $value;

                public function __construct(mixed $value)
                {
                    $this->value = $value;
                }

                public function get(string $key, mixed $default = null): mixed
                {
                    return $this->value;
                }
            };
            $caches[] = $cache;
        }
        foreach ($caches as $cache) {
            $flowData = self::processed($this->element(new FakeHttpClient(), $cache));

            $this->assertSame([], $flowData->errors);
            $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
            $this->assertSame('warning', $this->levelOfAFailure('https://agent.example', $cache));
        }
    }

    /**
     * @return array<string, array{0: FakeHttpClient, 1: array<string, mixed>, 2: string}>
     */
    public static function notVerified(): array
    {
        return [
            'a key the directory lacks' => [
                (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directoryWithoutTheKey()),
                [],
                'UnknownKey',
            ],
            'a signature that does not check out' => [Harness::answering(), ['host' => 'other.example'], 'SignatureMismatch'],
            'an address that may not be fetched' => [Harness::answering(), ['signatureAgent' => 'https://127.1'], 'DirectoryUnavailable'],
        ];
    }

    /**
     * @dataProvider notVerified
     * @param array<string, mixed> $options
     */
    #[DataProvider('notVerified')]
    public function testADirectoryNoSignatureVerifiedWithIsNotShared(FakeHttpClient $client, array $options, string $reason): void
    {
        $cache = new ArrayCache();

        $flowData = Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client, $cache)]),
            Harness::signed(['created' => (string) RequestSigner::CREATED] + $options)
        );

        $this->assertSame($reason, Harness::reason($flowData));
        $this->assertSame([], $cache->values);
        $this->assertSame(0, $cache->writes);
    }

    public function testAVerifiedDirectoryIsWrittenOnceForEachFetch(): void
    {
        $cache = new ArrayCache();
        $element = $this->element(Harness::answering(), $cache);

        self::processed($element);
        self::processed($element);
        self::processed($this->element(new FakeHttpClient(), $cache));

        $this->assertSame(1, $cache->writes);
    }

    public function testAStaleSharedDirectoryIsReplacedByARefreshThatFinishesInTheWaitBudget(): void
    {
        $cache = new ArrayCache();
        self::processed($this->element(Harness::answering(), $cache));
        $this->pass(24 * 60 * 60 + 1);
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directoryWithoutTheKey());
        $client->needsMs = 50;

        $flowData = self::processed($this->element($client, $cache));

        $this->assertSame(['Invalid', 'UnknownKey'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testAStaleSharedDirectoryAnswersWhereTheRefreshDoesNotFinish(): void
    {
        $cache = new ArrayCache();
        self::processed($this->element(Harness::answering(), $cache));
        $this->pass(24 * 60 * 60 + 1);
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directoryWithoutTheKey());
        $client->needsMs = 1000;

        $flowData = Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), (new AgentSignatureElementBuilder())
                ->setHttpClient($client)->setClock(fn (): float => $this->now)->setCache($cache)->setWaitBudget(50)->build()]),
            Harness::signed(['created' => (string) RequestSigner::CREATED])
        );

        $this->assertSame('Verified', Harness::status($flowData));
    }

    public function testASharedDirectoryOlderThanItsLifetimeIsFetchedAgain(): void
    {
        $cache = new ArrayCache();
        self::processed($this->element(Harness::answering(), $cache));
        $this->pass(24 * 60 * 60 + 1);
        $client = Harness::answering();

        $flowData = self::processed($this->element($client, $cache));

        $this->assertSame('Verified', Harness::status($flowData));
        $this->assertCount(1, $client->started);
    }

    /**
     * An element works out the age of a shared directory once, when it reads
     * it, so setting the system time after that does not change how long the
     * directory is used for.
     */
    public function testSettingTheSystemTimeDoesNotChangeTheAgeOfASharedDirectoryAlreadyRead(): void
    {
        foreach ([-60 * 60, 3 * 24 * 60 * 60] as $forward) {
            $cache = new ArrayCache();
            self::processed($this->element(Harness::answering(), $cache));
            $element = $this->element(Harness::answering(), $cache);

            $counts = [$this->fetchesAfterARequest($element)];
            $this->setSystemTime($forward);
            $counts[] = $this->fetchesAfterARequest($element);
            $this->pass(24 * 60 * 60 - 10);
            $counts[] = $this->fetchesAfterARequest($element);
            // An element whose directory is older than its lifetime reads
            // the cache again, so the cache is emptied here.
            $cache->clear();
            $this->pass(10);
            $counts[] = $this->fetchesAfterARequest($element);

            $this->assertSame([0, 0, 0, 1], $counts, (string) $forward);
        }
    }

    /**
     * An entry dated after the system time, as another host may date it, has
     * an age of zero when it is read, and is used for one lifetime from then.
     */
    public function testASharedDirectoryDatedInTheFutureIsUsedForOneLifetime(): void
    {
        $cache = new ArrayCache();
        self::processed($this->element(Harness::answering(), $cache));
        $key = (string) array_key_first($cache->values);
        $cache->values[$key] = ['fetchedAt' => ElapsedTime::systemTime() + 60 * 60, 'clockId' => 'another'] + $cache->values[$key];
        $element = $this->element(Harness::answering(), $cache);

        $counts = [$this->fetchesAfterARequest($element)];
        $this->pass(24 * 60 * 60 - 10);
        $counts[] = $this->fetchesAfterARequest($element);
        $cache->clear();
        $this->pass(10);
        $counts[] = $this->fetchesAfterARequest($element);

        $this->assertSame([0, 0, 1], $counts);
    }

    /**
     * Which clock gives the age of a shared directory. The values are what
     * the entry holds in place of what was written, null for none, the ID
     * this process has, and whether the entry is on its clock.
     *
     * @return array<string, array{0: array<string, mixed>, 1: ?string, 2: bool}>
     */
    public static function sharedEntries(): array
    {
        return [
            'the same ID' => [['clockId' => 'one'], 'one', true],
            'another ID' => [['clockId' => 'another'], 'one', false],
            'no ID in this process' => [['clockId' => 'one'], null, false],
            'no ID in the entry' => [['clockId' => null], 'one', false],
            'no ID in either' => [['clockId' => null], null, false],
            'an entry with the system time alone' => [['clockId' => null, 'elapsedAt' => null], 'one', false],
            'an ID with no time' => [['clockId' => 'one', 'elapsedAt' => null], 'one', false],
        ];
    }

    /**
     * An element that reads a directory another process kept measures its
     * age on the clock they share, whatever the system time is set to, and
     * otherwise by the system time. The age is never below zero.
     *
     * @dataProvider sharedEntries
     *
     * @param array<string, mixed> $held
     */
    #[DataProvider('sharedEntries')]
    public function testTheAgeOfASharedDirectoryIsMeasuredOnTheClockTheProcessesShare(array $held, ?string $id, bool $shared): void
    {
        $day = 24 * 60 * 60;
        $fetches = function (float $elapsed, float $set) use ($held, $id): int {
            self::setClockId($id);
            $cache = new ArrayCache();
            self::processed($this->element(Harness::answering(), $cache), (int) $this->now);
            $key = (string) array_key_first($cache->values);
            $cache->values[$key] = array_filter(
                $held + $cache->values[$key],
                static fn ($value): bool => $value !== null
            );
            $this->pass($elapsed);
            $this->setSystemTime($set);

            return $this->fetchesAfterARequest($this->element(Harness::answering(), $cache));
        };

        try {
            $this->assertSame(0, $fetches($day - 10, 0), 'within its lifetime');
            $this->assertSame(1, $fetches($day + 10, 0), 'past its lifetime');
            $this->assertSame($shared ? 0 : 1, $fetches(60, 3 * $day), 'set forward');
            $this->assertSame($shared ? 1 : 0, $fetches($day + 10, -60 * 60), 'set back');
            $this->assertSame(0, $fetches(60, -60 * 60), 'dated in the future');
        } finally {
            self::setClockId(null, false);
        }
    }

    /**
     * An entry whose time on the shared clock is still to come has an age of
     * zero.
     */
    public function testATimeStillToComeOnTheSharedClockGivesAnAgeOfZero(): void
    {
        self::setClockId('one');
        try {
            $values = DirectoryEntry::failed(DirectoryEntry::now() + 60 * 60, 'reason')->toArray();
            $entry = DirectoryEntry::fromArray($values);

            $this->assertNotNull($entry);
            $this->assertEqualsWithDelta(0, $entry->age(), 5);
        } finally {
            self::setClockId(null, false);
        }
    }

    /**
     * What a PHP process of its own says the ID is, with the options given,
     * and all it writes besides.
     *
     * @return array<string, array{0: array<string>, 1: bool}>
     */
    public static function phpOptions(): array
    {
        return [
            'none' => [[], true],
            'open_basedir' => [['-d', 'open_basedir=' . dirname(__DIR__)], false],
            'file_get_contents off' => [['-d', 'disable_functions=file_get_contents'], false],
            'readlink off' => [['-d', 'disable_functions=readlink'], false],
        ];
    }

    /**
     * Reading the ID writes nothing, and gives null where this process may
     * not read it. Another process on this host reads the same one.
     *
     * @dataProvider phpOptions
     *
     * @param array<string> $options
     */
    #[DataProvider('phpOptions')]
    public function testReadingTheIdOfTheClockWritesNoWarning(array $options, bool $readable): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('This PHP cannot start a process, as disable_functions turns proc_open off.');
        }
        $code = 'require ' . var_export(dirname(__DIR__) . '/src/Keys/HostClock.php', true) . ';'
            . 'set_error_handler(static function (int $level, string $message): bool { echo $message; return true; });'
            . 'echo json_encode([\\' . HostClock::class . '::id(), \\' . HostClock::class . '::id()]);';
        $process = proc_open(
            array_merge([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1'], $options, ['-r', $code]),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);

        self::setClockId(null, false);
        $id = $readable ? HostClock::id() : null;
        $this->assertSame(json_encode([$id, $id]), $output);
        if ($readable && is_readable('/proc/sys/kernel/random/boot_id')) {
            $this->assertNotNull($id);
        }
    }

    /**
     * The ID holds the boot ID and the time namespace of the process, as
     * each has a part in which clock the process reads.
     */
    public function testTheIdOfTheClockHoldsTheBootIdAndTheTimeNamespace(): void
    {
        $bootId = '/proc/sys/kernel/random/boot_id';
        $namespace = '/proc/self/ns/time';
        if (!is_readable($bootId) || !is_link($namespace)) {
            $this->markTestSkipped('This system gives no boot ID, or its kernel has no time namespaces.');
        }

        self::setClockId(null, false);
        $this->assertSame(trim((string) file_get_contents($bootId)) . ' ' . readlink($namespace), HostClock::id());
    }

    public function testTheEntryIsKeptForTwoLifetimesAndItsKeyIsOnePsr16Allows(): void
    {
        $cache = new ArrayCache();

        self::processed($this->element(Harness::answering(), $cache));

        $this->assertCount(1, $cache->values);
        $key = (string) array_key_first($cache->values);
        $this->assertMatchesRegularExpression('~^[A-Za-z0-9_.]{1,64}$~', $key);
        $this->assertSame(2 * 24 * 60 * 60, $cache->ttls[$key]);
        $this->assertTrue($cache->values[$key]['success']);
        $this->assertIsArray($cache->values[$key]);
    }

    public function testACacheThatFailsIsLeftOutAndTheElementStillWorks(): void
    {
        $cache = new ArrayCache();
        $cache->broken = true;

        $flowData = self::processed($this->element(Harness::answering(), $cache));

        $this->assertSame([], $flowData->errors);
        $this->assertSame('Verified', Harness::status($flowData));
    }

    public function testAStoredEntryThatCannotBeReadIsFetchedAgain(): void
    {
        $cache = new ArrayCache();
        self::processed($this->element(Harness::answering(), $cache));
        $key = (string) array_key_first($cache->values);
        $cache->values[$key] = ['success' => true, 'directory' => '{"keys":"none"}'];
        $client = Harness::answering();

        $flowData = self::processed($this->element($client, $cache));

        $this->assertSame('Verified', Harness::status($flowData));
        $this->assertCount(1, $client->started);
    }

    public function testTheBuilderTakesTheCacheAndTheOtherSettings(): void
    {
        $cache = new ArrayCache();
        $element = (new AgentSignatureElementBuilder())
            ->setCache($cache)
            ->setHttpClient(Harness::answering())
            ->setClock(fn (): float => $this->now)
            ->setWaitBudget(100)
            ->setTrustForwardedEvidence(true)
            ->build();

        $this->assertTrue($element->filterEvidenceKey('query.signature'));
        $this->assertSame('Verified', Harness::status(self::processed($element)));
        $this->assertCount(1, $cache->values);
    }

    public function testASettingThatIsNotAPsr16CacheIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AgentSignatureElement(['Cache' => new \stdClass()]);
    }

    /**
     * Has HostClock give the ID, or read its own again where $read is false.
     */
    private static function setClockId(?string $id, bool $read = true): void
    {
        foreach (['id' => $id, 'read' => $read] as $name => $value) {
            $property = new \ReflectionProperty(HostClock::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue(null, $value);
        }
    }

    /**
     * How many fetches the element has made in all once it has verified one
     * more request.
     */
    private function fetchesAfterARequest(AgentSignatureElement $element): int
    {
        $this->assertSame('Verified', Harness::status(self::processed($element, (int) $this->now)));

        return $element->fetchCount();
    }

    /**
     * Moves the element's clock, the system time, and the time hrtime gives.
     */
    private function pass(float $seconds): void
    {
        $this->now += $seconds;
        ElapsedTime::advance($seconds);
    }

    /**
     * Sets the element's clock and the system time forward, or back where
     * the seconds are negative.
     */
    private function setSystemTime(float $seconds): void
    {
        $this->now += $seconds;
        ElapsedTime::setSystemTime($seconds);
    }

    private function element(FakeHttpClient $client, ?ArrayCache $cache): AgentSignatureElement
    {
        $builder = (new AgentSignatureElementBuilder())
            ->setHttpClient($client)
            ->setClock(fn (): float => $this->now);
        if ($cache !== null) {
            $builder->setCache($cache);
        }

        return $builder->build();
    }

    /**
     * The level at which a fetcher made for this one fetch logs that it
     * failed.
     */
    private function levelOfAFailure(string $url, ?ArrayCache $cache, string $type = 'jwks_uri'): string
    {
        $levels = [];
        $fetcher = new DirectoryFetcher(
            fn (): float => $this->now,
            static function (string $level) use (&$levels): void {
                $levels[] = $level;
            },
            $cache
        );
        $fetch = $fetcher->fetch($url, $type);
        $fetch->current();
        $fetch->send(new HttpResponse(500, [], '', $url));
        $this->assertCount(1, $levels);

        return $levels[0];
    }

    private static function processed(AgentSignatureElement $element, int $created = RequestSigner::CREATED): FlowData
    {
        return Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), $element]),
            Harness::signed(['created' => (string) $created])
        );
    }
}
