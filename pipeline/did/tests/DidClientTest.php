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

namespace fiftyone\pipeline\did\tests;

use ArgumentCountError;
use DateTimeImmutable;
use DateTimeZone;
use fiftyone\pipeline\did\CloudException;
use fiftyone\pipeline\did\ContextOutcome;
use fiftyone\pipeline\did\DidClient;
use fiftyone\pipeline\did\FactorOutcome;
use fiftyone\pipeline\did\FodId;
use fiftyone\pipeline\did\FodIdLayout;
use fiftyone\pipeline\did\FodIdParseStatus;
use fiftyone\pipeline\did\HumanConfidence;
use fiftyone\pipeline\did\NotSupportedException;
use fiftyone\pipeline\did\RedeemResult;
use fiftyone\pipeline\did\RedeemStatus;
use fiftyone\pipeline\did\SignatureCheck;
use fiftyone\pipeline\did\SignatureOutcome;
use fiftyone\pipeline\did\VerifyResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use SwanCommunity\Owid\Crypto;
use SwanCommunity\Owid\ParseStatus;
use SwanCommunity\Owid\Version;
use Throwable;

/**
 * Unit tests for {@see DidClient} with an injected transport, no network.
 */
class DidClientTest extends TestCase
{
    private const RESOURCE = 'AQS5HKcyRESOURCE';
    private const LICENCE = 'LICENCEKEYNEVERINURL';
    private const ENDPOINT = 'https://cloud.example/api/v4/';
    private const DOMAIN = '51degrees.com';

    /**
     * The environment variable the endpoint is read from, written out so
     * that a test of what the client reads does not depend on the client's
     * constants.
     */
    private const NEW_VARIABLE = '_51DEGREES_CLOUD_ENDPOINT';
    private const OLD_VARIABLE = 'FOD_CLOUD_API_URL';

    /** The message the cloud sends for a value that does not parse. */
    private const NOT_A_51DID =
        'Value for 51did is not a valid Base64-encoded 51Did.';

    /** A week, the spacing the key generators currently write. */
    private const WEEK = 7 * 24 * 60 * 60;

    /** Start of the first key of the schedule under test. */
    private const T0 = '2026-08-03T00:00:00+00:00';

    /**
     * The four factors cloud release 4.4.38 reports where it used to
     * report a single browser factor, in the order the cloud lists them.
     */
    private const BROWSER_FACTORS = [
        'platformname', 'platformversion', 'browsername', 'browserversion',
    ];

    /**
     * A redeem `factors` object as cloud release 4.4.38 sends it, holding
     * an operating system upgrade (a version mismatch beside a verified
     * name), a different browser (a mismatched name), and one factor the
     * service could not check.
     */
    private const NINE_FACTORS = [
        'transport' => 'verified', 'device' => 'mismatch',
        'browserip' => 'verified', 'connectionip' => 'verified',
        'asn' => 'verified',
        'platformname' => 'verified', 'platformversion' => 'mismatch',
        'browsername' => 'mismatch', 'browserversion' => 'misconfigured',
    ];

    /** Recorded transport calls, each with method, url, headers and body. */
    private array $requests = [];

    /** Queued transport answers, each with status and body, used in order. */
    private array $responses = [];

    /** The clock the client under test reads. */
    private int $now;

    private Crypto $keyA;
    private Crypto $keyB;
    private Crypto $keyC;

    protected function setUp(): void
    {
        $this->requests = [];
        $this->responses = [];
        $this->now = self::at(self::T0)->getTimestamp() + self::WEEK;
        $this->keyA = Crypto::new();
        $this->keyB = Crypto::new();
        $this->keyC = Crypto::new();
    }

    // ----- Helpers -----

    private static function at(string $iso): DateTimeImmutable
    {
        return new DateTimeImmutable($iso, new DateTimeZone('UTC'));
    }

    private static function shift(
        DateTimeImmutable $at,
        int $seconds
    ): DateTimeImmutable {
        return $at->setTimestamp($at->getTimestamp() + $seconds);
    }

    /** A canonical Probabilistic payload, header plus a 32 byte match key. */
    private static function payload(): string
    {
        $matchKey = '';
        for ($i = 0; $i < FodIdLayout::MATCH_KEY_LENGTH; $i++) {
            $matchKey .= chr(0x20 + $i);
        }
        return chr(0x05) . pack('V', 0x12345678) . $matchKey;
    }

    /**
     * A 51Did dated as given and signed with the crypto given, so the
     * envelope carries a chosen date rather than the time of signing.
     */
    private function signedAt(
        DateTimeImmutable $date,
        Crypto $crypto,
        ?string $payload = null,
        Version $version = Version::Version3,
        string $domain = self::DOMAIN
    ): FodId {
        return FodId::fromOwid(Envelopes::owid(
            $crypto,
            $domain,
            $date,
            $payload ?? self::payload(),
            $version
        ));
    }

    /**
     * A well formed identifier in the URL-safe form a page sends, for the
     * tests whose subject is what the cloud answers rather than the value.
     */
    private function someId(): string
    {
        return $this->signedAt(self::at(self::T0), $this->keyA)->asBase64Url();
    }

    /**
     * A three key schedule starting at T0 with a week between starts, keyed
     * A, B, C, as the cloud's key endpoint answers it.
     *
     * @return array<int, array<string, string>>
     */
    private function schedule(string $startField = 'startsAt'): array
    {
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        return [
            [$startField => $t0->format('c'),
                'publicKey' => $this->keyA->publicKeyPem()],
            [$startField => $t1->format('c'),
                'publicKey' => $this->keyB->publicKeyPem()],
            [$startField => $t2->format('c'),
                'publicKey' => $this->keyC->publicKeyPem()],
        ];
    }

    /**
     * A moment as the cloud writes it, UTC with seven fractional digits.
     */
    private static function wire(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.u') . '0Z';
    }

    /**
     * One entry as the cloud's key endpoint answers it where it sends
     * `endsAt`.
     *
     * @return array<string, string>
     */
    private static function entry(
        DateTimeImmutable $startsAt,
        Crypto $crypto,
        DateTimeImmutable $endsAt
    ): array {
        return [
            'startsAt' => self::wire($startsAt),
            'endsAt' => self::wire($endsAt),
            'publicKey' => $crypto->publicKeyPem(),
        ];
    }

    /**
     * The same schedule as the cloud answers it where it publishes only
     * the keys whose period has started, each with its end. A from T0 to
     * T1 and B from T1 to T2, with C not yet published.
     *
     * @return array<int, array<string, string>>
     */
    private function startedSchedule(): array
    {
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        return [
            self::entry($t0, $this->keyA, $t1),
            self::entry($t1, $this->keyB, $t2),
        ];
    }

    /** The moment a recorded key request sent as `datetime`, or null. */
    private static function datetimeOf(array $request): ?int
    {
        $query = parse_url($request['url'], PHP_URL_QUERY);
        if (!is_string($query)) {
            return null;
        }
        parse_str($query, $values);
        return isset($values['datetime'])
            ? self::at($values['datetime'])->getTimestamp()
            : null;
    }

    private function queue(int $status, string $body): void
    {
        $this->responses[] = ['status' => $status, 'body' => $body];
    }

    private function queueJson(int $status, array $json): void
    {
        $this->queue($status, json_encode($json));
    }

    private function client(?string $licence = self::LICENCE): DidClient
    {
        $transport = function (
            string $method,
            string $url,
            array $headers,
            string $body
        ): array {
            $this->requests[] = compact('method', 'url', 'headers', 'body');
            if ($this->responses === []) {
                throw new RuntimeException("No response queued for {$url}.");
            }
            return array_shift($this->responses);
        };
        return new DidClient(
            self::RESOURCE,
            $licence,
            self::ENDPOINT,
            $transport,
            fn (): int => $this->now
        );
    }

    private function lastRequest(): array
    {
        return $this->requests[count($this->requests) - 1];
    }

    /**
     * The client's own boundary tolerance, read from the implementation so
     * that the selection rule and these tests cannot drift apart and the
     * figure lives in one place.
     */
    private static function tolerance(): int
    {
        return (new ReflectionClass(DidClient::class))
            ->getConstant('BOUNDARY_TOLERANCE_SECONDS');
    }

    /**
     * The shortest gap between fetches made for a date the keys held do
     * not reach or for a failed signature, read from the implementation
     * for the same reason as the tolerance.
     */
    private static function refetchInterval(): int
    {
        return (new ReflectionClass(DidClient::class))
            ->getConstant('REFETCH_INTERVAL_SECONDS');
    }

    /**
     * A creator domain longer than the public cloud's, as a self-hosted
     * container deployed under its own name would sign with.
     */
    private static function longDomain(): string
    {
        return str_repeat('creator-context-', 8) . 'example.com';
    }

    /** A payload with a creator context section longer than today's. */
    private static function longContextPayload(): string
    {
        return self::payload() . "\x00" . str_repeat("\xAB", 200);
    }

    // ----- Construction -----

    public function testEmptyResourceKeyThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DidClient('');
    }

    public function testEndpointIsNormalisedToOneTrailingSlash(): void
    {
        $given = [
            'https://cloud.example/api/v4',
            'https://cloud.example/api/v4//',
        ];
        foreach ($given as $endpoint) {
            $client = new DidClient(self::RESOURCE, null, $endpoint);
            $this->assertSame(
                'https://cloud.example/api/v4/',
                $client->getEndpoint()
            );
        }
    }

    public function testEndpointReadsEnvironmentVariableWhenAbsent(): void
    {
        $logged = $this->withEndpointVariables(
            'https://other.example/api/v4',
            null,
            function (): void {
                $this->assertSame(
                    'https://other.example/api/v4/',
                    (new DidClient(self::RESOURCE))->getEndpoint()
                );
            }
        );
        $this->assertSame([], $logged);
    }

    public function testEndpointReadsOldVariableWhenNewOneIsUnset(): void
    {
        $this->withEndpointVariables(
            null,
            'https://old.example/api/v4',
            function (): void {
                $this->assertSame(
                    'https://old.example/api/v4/',
                    (new DidClient(self::RESOURCE))->getEndpoint()
                );
            }
        );
    }

    public function testEndpointReadsOldVariableWhenNewOneIsEmpty(): void
    {
        $this->withEndpointVariables(
            '',
            'https://old.example/api/v4',
            function (): void {
                $this->assertSame(
                    'https://old.example/api/v4/',
                    (new DidClient(self::RESOURCE))->getEndpoint()
                );
            }
        );
    }

    public function testEndpointReadsNewVariableWhenBothAreSet(): void
    {
        $logged = $this->withEndpointVariables(
            'https://other.example/api/v4',
            'https://old.example/api/v4',
            function (): void {
                $this->assertSame(
                    'https://other.example/api/v4/',
                    (new DidClient(self::RESOURCE))->getEndpoint()
                );
            }
        );
        $this->assertSame([], $logged);
    }

    public function testEndpointDefaultsToThePublicCloud(): void
    {
        $logged = $this->withEndpointVariables(
            null,
            null,
            function (): void {
                $this->assertSame(
                    DidClient::DEFAULT_ENDPOINT,
                    (new DidClient(self::RESOURCE))->getEndpoint()
                );
            }
        );
        $this->assertSame([], $logged);
    }

    public function testEndpointArgumentIsUsedBeforeTheOldVariable(): void
    {
        $logged = $this->withEndpointVariables(
            null,
            'https://old.example/api/v4',
            function (): void {
                $client = new DidClient(self::RESOURCE, null, self::ENDPOINT);
                $this->assertSame(self::ENDPOINT, $client->getEndpoint());
            }
        );
        $this->assertSame([], $logged);
    }

    public function testOldVariableInUseIsLoggedOnce(): void
    {
        $logged = $this->withEndpointVariables(
            null,
            'https://old.example/api/v4',
            function (): void {
                new DidClient(self::RESOURCE);
                new DidClient(self::RESOURCE);
            }
        );
        $this->assertCount(1, $logged);
        $this->assertStringContainsString(self::OLD_VARIABLE, $logged[0]);
        $this->assertStringContainsString('deprecated', $logged[0]);
        $this->assertStringContainsString(self::NEW_VARIABLE, $logged[0]);
    }

    public function testEndpointConstantsKeepTheirNamesAndValues(): void
    {
        $this->assertSame(self::OLD_VARIABLE, DidClient::ENDPOINT_VARIABLE);
        $this->assertSame(
            self::NEW_VARIABLE,
            DidClient::CLOUD_ENDPOINT_VARIABLE
        );

        $comment = (string) (new ReflectionClass(DidClient::class))
            ->getReflectionConstant('ENDPOINT_VARIABLE')
            ->getDocComment();
        $this->assertStringContainsString('@deprecated', $comment);
        $this->assertStringContainsString('CLOUD_ENDPOINT_VARIABLE', $comment);
    }

    /**
     * Runs the action with the two endpoint variables set as given, null
     * for one that is not set, and with the old variable not yet reported.
     * Returns the lines written to the PHP error log meanwhile, and puts
     * the environment and the log back as they were.
     *
     * @return string[]
     */
    private function withEndpointVariables(
        ?string $new,
        ?string $old,
        callable $action
    ): array {
        $given = [self::NEW_VARIABLE => $new, self::OLD_VARIABLE => $old];
        $previous = [];
        foreach ($given as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($value === null ? $name : $name . '=' . $value);
        }
        $class = new ReflectionClass(DidClient::class);
        if ($class->hasProperty('oldEndpointVariableReported')) {
            $class->getProperty('oldEndpointVariableReported')
                ->setValue(null, false);
        }
        $log = (string) tempnam(sys_get_temp_dir(), 'did');
        ini_set('error_log', $log);
        try {
            $action();

            return array_values(array_filter(
                array_map('trim', (array) file($log)),
                static fn (string $line): bool => $line !== ''
            ));
        } finally {
            ini_restore('error_log');
            unlink($log);
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    // ----- Key list -----

    public function testPublicKeysReadsStartsAt(): void
    {
        $this->queueJson(200, $this->schedule());
        $keys = $this->client()->publicKeys();
        $this->assertCount(3, $keys);
        $this->assertSame(
            self::at(self::T0)->getTimestamp(),
            $keys[0]->startsAt->getTimestamp()
        );
        $this->assertSame($this->keyA->publicKeyPem(), $keys[0]->pem);
        $request = $this->lastRequest();
        $this->assertSame('GET', $request['method']);
        $this->assertSame(
            self::ENDPOINT . 'id/key/' . self::RESOURCE,
            $request['url']
        );
        $this->assertStringNotContainsString(self::LICENCE, $request['url']);
        $this->assertMatchesRegularExpression(
            '#^User-Agent: 51degrees/fiftyone\.pipeline\.did/\S+$#',
            $request['headers'][0]
        );
    }

    public function testPublicKeysFallsBackToCreated(): void
    {
        $this->queueJson(200, $this->schedule('created'));
        $keys = $this->client()->publicKeys();
        $this->assertCount(3, $keys);
        $this->assertSame(
            self::at(self::T0)->getTimestamp() + self::WEEK,
            $keys[1]->startsAt->getTimestamp()
        );
    }

    public function testPublicKeysIgnoresWeekStart(): void
    {
        $schedule = $this->schedule();
        $schedule[0]['weekStart'] = '2000-01-01T00:00:00Z';
        $this->queueJson(200, $schedule);
        $keys = $this->client()->publicKeys();
        $this->assertSame(
            self::at(self::T0)->getTimestamp(),
            $keys[0]->startsAt->getTimestamp()
        );
    }

    public function testPublicKeysReadsEndsAtWherePresent(): void
    {
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        $schedule = $this->schedule();
        $schedule[1]['endsAt'] = self::wire($t2);
        $schedule[2]['endsAt'] = null;
        $this->queueJson(200, $schedule);
        $keys = $this->client()->publicKeys();
        $this->assertCount(3, $keys);
        $this->assertNull($keys[0]->endsAt);
        $this->assertSame(
            $t1->getTimestamp(),
            $keys[1]->startsAt->getTimestamp()
        );
        $this->assertSame(
            $t2->getTimestamp(),
            $keys[1]->endsAt->getTimestamp()
        );
        $this->assertNull($keys[2]->endsAt);
    }

    public function testPublicKeysAnswersFromCacheOnSecondCall(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $client->publicKeys();
        $this->assertCount(1, $this->requests);
    }

    public function testPublicKeysErrorStatusThrowsCloudException(): void
    {
        $this->queueJson(401, ['errors' => ['bad resource key']]);
        try {
            $this->client()->publicKeys();
            $this->fail('Expected a CloudException.');
        } catch (CloudException $exception) {
            $this->assertSame(401, $exception->getStatusCode());
            $this->assertStringContainsString(
                'bad resource key',
                $exception->getBody()
            );
        }
    }

    public function testPublicKeysInvalidJsonThrows(): void
    {
        $this->queue(200, 'not json');
        $this->expectException(RuntimeException::class);
        $this->client()->publicKeys();
    }

    public function testPublicKeysJsonObjectThrows(): void
    {
        $this->queue(200, '{"publicKey":"not a list"}');
        $this->expectException(RuntimeException::class);
        $this->client()->publicKeys();
    }

    public function testPublicKeysRejectsAnyMalformedEntry(): void
    {
        $malformed = [
            'not an object',
            ['publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => self::T0],
            ['startsAt' => 123, 'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => 'not a date',
                'publicKey' => $this->keyA->publicKeyPem()],
            // A loose word, an empty string or a space must not be read as
            // the current time, which would put a key that never existed at
            // the head of the schedule.
            ['startsAt' => '', 'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => ' ', 'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => 'now', 'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => 'x', 'publicKey' => $this->keyA->publicKeyPem()],
            // An end is read as strictly as a start, and comes after it.
            ['startsAt' => self::T0, 'endsAt' => self::T0,
                'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => self::T0, 'endsAt' => 123,
                'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => self::T0, 'endsAt' => '',
                'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => self::T0, 'endsAt' => 'now',
                'publicKey' => $this->keyA->publicKeyPem()],
            ['startsAt' => self::T0, 'endsAt' => '2026-08-02T00:00:00Z',
                'publicKey' => $this->keyA->publicKeyPem()],
        ];
        foreach ($malformed as $entry) {
            $schedule = $this->schedule();
            array_splice($schedule, 1, 0, [$entry]);
            $this->queueJson(200, $schedule);
            $client = $this->client();
            try {
                $client->publicKeys();
                $this->fail('Expected a malformed key entry to be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString(
                    'Key list entry 1',
                    $exception->getMessage()
                );
            }
            $this->queueJson(200, $this->schedule());
            $this->assertCount(3, $client->publicKeys());
        }
    }

    public function testPublicKeyForNoRefetchInsideTheSchedule(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $key = $client->publicKeyFor($this->signedAt($inside, $this->keyB));
        $this->assertSame($this->keyB->publicKeyPem(), $key->pem);
        $this->assertCount(1, $this->requests);
    }

    public function testPublicKeyForRefetchesWhenDateIsLaterThanNewestStart(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $t0 = self::at(self::T0);
        $newer = Crypto::new();
        $schedule = $this->schedule();
        $schedule[] = [
            'startsAt' => self::shift($t0, 3 * self::WEEK)->format('c'),
            'publicKey' => $newer->publicKeyPem(),
        ];
        $this->queueJson(200, $schedule);
        $later = self::shift($t0, 3 * self::WEEK + 60);
        $key = $client->publicKeyFor($this->signedAt($later, $newer));
        $this->assertCount(2, $this->requests);
        $this->assertSame($newer->publicKeyPem(), $key->pem);
    }

    public function testPublicKeyForAnswersADateBeforeTheSchedule(): void
    {
        // The whole list holds every key published, so no fetch can find
        // a key for a date before its first.
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $before = self::shift(self::at(self::T0), -self::WEEK);
        $this->assertNull($client->publicKeyFor($this->signedAt($before, $this->keyA)));
        $this->assertCount(1, $this->requests);
    }

    public function testPublicKeyForRefetchesWhenTheListIsADayOld(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $this->now += DidClient::KEY_LIST_MAX_AGE_SECONDS + 1;
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), 3600);
        $client->publicKeyFor($this->signedAt($inside, $this->keyA));
        $this->assertCount(2, $this->requests);
    }

    public function testPublicKeyForDoesNotRefetchWhenTheListIsYoungerThanADay(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $this->now += DidClient::KEY_LIST_MAX_AGE_SECONDS - 60;
        $inside = self::shift(self::at(self::T0), 3600);
        $client->publicKeyFor($this->signedAt($inside, $this->keyA));
        $this->assertCount(1, $this->requests);
    }

    // ----- Key list end dates -----

    public function testNoRequestForDatesInsideTheNewestKeysPeriod(): void
    {
        // The newest entry carries its end, so every 51Did dated inside
        // its period verifies with the keys held, up to an hour before
        // that end.
        $t2 = self::shift(self::at(self::T0), 2 * self::WEEK);
        $this->now = $t2->getTimestamp() - 20 * 3600;
        $this->queueJson(200, $this->startedSchedule());
        $client = $this->client();
        $client->publicKeys();
        foreach ([19, 15, 10, 5, 1] as $hoursBeforeTheEnd) {
            $at = self::shift($t2, -$hoursBeforeTheEnd * 3600);
            $this->now = $at->getTimestamp();
            $this->assertSame(
                SignatureCheck::Verified,
                $client->verifySignatureDetailed(
                    $this->signedAt($at, $this->keyB)
                )
            );
        }
        $this->assertCount(1, $this->requests);
    }

    public function testOneFetchWhenADateReachesTheEndLessTheTolerance(): void
    {
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        $this->now = $t2->getTimestamp() - 2 * 3600;
        $this->queueJson(200, $this->startedSchedule());
        $client = $this->client();
        $client->publicKeys();
        // C starts at the end of B, and is published once the moment is
        // within the tolerance of that start.
        $at = self::shift($t2, -self::tolerance());
        $this->now = $at->getTimestamp();
        $this->queueJson(200, [
            self::entry($t1, $this->keyB, $t2),
            self::entry($t2, $this->keyC, self::shift($t2, self::WEEK)),
        ]);
        $fodId = $this->signedAt($at, $this->keyC);
        // publicKeyFor makes no signature check, so its fetch can only be
        // the one for a date at the end of the keys held less the
        // tolerance. B is still the key in force at that date.
        $this->assertSame(
            $this->keyB->publicKeyPem(),
            $client->publicKeyFor($fodId)->pem
        );
        $this->assertCount(2, $this->requests);
        // The first fetch held nothing and asked for every key. The second
        // asked for the entries from the newest start held.
        $this->assertNull(self::datetimeOf($this->requests[0]));
        $this->assertSame(
            $t1->getTimestamp(),
            self::datetimeOf($this->requests[1])
        );
        // The 51Did verifies with the newly published key and no further
        // request.
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed($fodId)
        );
        $this->assertCount(2, $this->requests);
        // Merged, with A kept although the answer left it out.
        $keys = $client->publicKeys();
        $this->assertSame(
            [
                $this->keyA->publicKeyPem(),
                $this->keyB->publicKeyPem(),
                $this->keyC->publicKeyPem(),
            ],
            array_map(static fn ($key): string => $key->pem, $keys)
        );
        $this->assertSame(
            self::shift($t2, self::WEEK)->getTimestamp(),
            $keys[2]->endsAt->getTimestamp()
        );
    }

    public function testNoRequestForACurrent51DidWithKeysPublishedAhead(): void
    {
        // No endsAt and keys ahead of their start, so the newest start
        // held, a week ahead, is the end of what the keys cover.
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $t1 = self::shift(self::at(self::T0), self::WEEK);
        foreach ([1, 6, 12, 18, 23] as $hours) {
            $at = self::shift($t1, $hours * 3600);
            $this->now = $at->getTimestamp();
            $this->assertSame(
                SignatureCheck::Verified,
                $client->verifySignatureDetailed(
                    $this->signedAt($at, $this->keyB)
                )
            );
        }
        $this->assertCount(1, $this->requests);
    }

    public function testDatesPastTheEndFetchAtMostOnceAMinute(): void
    {
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        $this->now = $t2->getTimestamp() - 2 * 3600;
        $this->queueJson(200, $this->startedSchedule());
        $client = $this->client();
        $client->publicKeys();
        // Signed with a key the cloud has not published, and dated far
        // enough past the end of B that the tolerance does not reach it.
        $unpublished = Crypto::new();
        $first = self::shift($t2, self::tolerance() + 3600);
        $this->now = $first->getTimestamp();
        $this->queueJson(200, [self::entry($t1, $this->keyB, $t2)]);
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed(
                $this->signedAt($first, $unpublished)
            )
        );
        $this->assertCount(2, $this->requests);
        // A second inside the minute, here with a forged date a month
        // ahead, is answered from the keys held.
        $this->now += 30;
        $forged = $this->signedAt(
            self::shift($t2, 30 * 24 * 3600),
            $unpublished
        );
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed($forged)
        );
        $this->assertNull($client->publicKeyFor($forged));
        $this->assertCount(2, $this->requests);
        // Once the minute has passed, such a date may fetch again.
        $this->now += self::refetchInterval();
        $this->queueJson(200, [self::entry($t1, $this->keyB, $t2)]);
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed($forged)
        );
        $this->assertCount(3, $this->requests);
    }

    public function testALaterAnswerWithAnEndReplacesTheEntryWithout(): void
    {
        $t0 = self::at(self::T0);
        $t2 = self::shift($t0, 2 * self::WEEK);
        $t3 = self::shift($t0, 3 * self::WEEK);
        // Held without ends, with C ahead of its start.
        $this->now = $t2->getTimestamp() - 2 * 3600;
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        // A date within the tolerance of C's start, where the keys held
        // stop, asks for the entries from that start, and the answer
        // carries C's end.
        $at = self::shift($t2, -self::tolerance());
        $this->now = $at->getTimestamp();
        $this->queueJson(200, [self::entry($t2, $this->keyC, $t3)]);
        $this->assertSame(
            $this->keyB->publicKeyPem(),
            $client->publicKeyFor($this->signedAt($at, $this->keyB))->pem
        );
        $this->assertCount(2, $this->requests);
        $this->assertSame(
            $t2->getTimestamp(),
            self::datetimeOf($this->lastRequest())
        );
        $keys = $client->publicKeys();
        $this->assertCount(3, $keys);
        $this->assertNull($keys[0]->endsAt);
        $this->assertNull($keys[1]->endsAt);
        $this->assertSame(
            $t3->getTimestamp(),
            $keys[2]->endsAt->getTimestamp()
        );
        // The keys held now reach C's end, so a date in C's period makes no
        // request, where C's start alone would have been reached.
        $inC = self::shift($t2, 3600);
        $this->now = $inC->getTimestamp();
        $this->assertSame(
            $this->keyC->publicKeyPem(),
            $client->publicKeyFor($this->signedAt($inC, $this->keyC))->pem
        );
        $this->assertCount(2, $this->requests);
    }

    public function testAKeyReplacedMidPeriodIsPickedUpOnTheFirstFailure(): void
    {
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        $replacedAt = self::shift($t1, 3 * 24 * 3600);
        $this->now = $replacedAt->getTimestamp() - 3600;
        $this->queueJson(200, $this->startedSchedule());
        $client = $this->client();
        $client->publicKeys();
        // B is replaced part way through its period. B's entry now ends at
        // the replacement's start, and the replacement runs to T2.
        $replacement = Crypto::new();
        $at = self::shift($replacedAt, 2 * 3600);
        $this->now = $at->getTimestamp();
        $this->queueJson(200, [
            self::entry($t1, $this->keyB, $replacedAt),
            self::entry($replacedAt, $replacement, $t2),
        ]);
        // A genuine 51Did from the replacement fails with B, which the keys
        // held still have in force, so the list is fetched once and the
        // check made again.
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed(
                $this->signedAt($at, $replacement)
            )
        );
        $this->assertCount(2, $this->requests);
        $this->assertSame(
            $t1->getTimestamp(),
            self::datetimeOf($this->lastRequest())
        );
        // One signed with B and dated after the replacement is refused.
        $oldKey = $this->signedAt($at, $this->keyB);
        $this->assertSame(
            SignatureCheck::Invalid,
            $client->verifySignatureDetailed($oldKey)
        );
        $this->assertCount(2, $this->requests);
        // A minute on, the refusal stands against a fresh list, fetched
        // once.
        $this->now += self::refetchInterval();
        $this->queueJson(200, [
            self::entry($t1, $this->keyB, $replacedAt),
            self::entry($replacedAt, $replacement, $t2),
        ]);
        $this->assertSame(
            SignatureCheck::Invalid,
            $client->verifySignatureDetailed($oldKey)
        );
        $this->assertCount(3, $this->requests);
        // One signed with B before the replacement still verifies, and so
        // does one dated inside the tolerance after the replacement starts,
        // where B stays a neighbouring candidate as the cloud's own
        // selection has it.
        $before = self::shift($replacedAt, -2 * 3600);
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed(
                $this->signedAt($before, $this->keyB)
            )
        );
        $justAfter = self::shift($replacedAt, self::tolerance() - 60);
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed(
                $this->signedAt($justAfter, $this->keyB)
            )
        );
        $this->assertCount(3, $this->requests);
    }

    public function testTheFetchAfterAFailureAsksFromTheKeyForTheDate(): void
    {
        // Held without ends, with C ahead of its start, so the newest start
        // held is C's and not the start of B, the key for the date.
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $t1 = self::shift(self::at(self::T0), self::WEEK);
        $t2 = self::shift($t1, self::WEEK);
        $replacedAt = self::shift($t1, 6 * 3600);
        $replacement = Crypto::new();
        $at = self::shift($replacedAt, 2 * 3600);
        $this->now = $at->getTimestamp();
        // Asking from B's start brings B's moved end and its replacement.
        $this->queueJson(200, [
            self::entry($t1, $this->keyB, $replacedAt),
            self::entry($replacedAt, $replacement, $t2),
        ]);
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed(
                $this->signedAt($at, $replacement)
            )
        );
        $this->assertCount(2, $this->requests);
        $this->assertSame(
            $t1->getTimestamp(),
            self::datetimeOf($this->lastRequest())
        );
    }

    public function testOnlyTheDailyRefreshFetchesTheWholeList(): void
    {
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        $t3 = self::shift($t0, 3 * self::WEEK);
        $primedAt = $t2->getTimestamp() - DidClient::KEY_LIST_MAX_AGE_SECONDS
            + 300;
        $this->now = $primedAt;
        $this->queueJson(200, $this->startedSchedule());
        $client = $this->client();
        $client->publicKeys();
        // Just before the list is a day old, a date past the end of B asks
        // for the entries from B's start.
        $this->now = $primedAt + DidClient::KEY_LIST_MAX_AGE_SECONDS - 10;
        $at = self::at('@' . $this->now);
        $this->queueJson(200, [
            self::entry($t1, $this->keyB, $t2),
            self::entry($t2, $this->keyC, $t3),
        ]);
        $fodId = $this->signedAt($at, $this->keyC);
        $this->assertSame(
            $this->keyC->publicKeyPem(),
            $client->publicKeyFor($fodId)->pem
        );
        $this->assertSame(
            $t1->getTimestamp(),
            self::datetimeOf($this->requests[1])
        );
        // That fetch left the age alone, so the whole list is fetched when
        // the day is up, and the minute since that fetch does not hold it
        // back.
        $this->now += 11;
        $this->queueJson(200, [
            self::entry($t0, $this->keyA, $t1),
            self::entry($t1, $this->keyB, $t2),
            self::entry($t2, $this->keyC, $t3),
        ]);
        $client->publicKeyFor($fodId);
        $this->assertCount(3, $this->requests);
        $this->assertNull(self::datetimeOf($this->requests[2]));
        // The whole list resets the age, so a lookup an hour later makes
        // no request.
        $this->now += 3600;
        $client->publicKeyFor($fodId);
        $this->assertCount(3, $this->requests);
    }

    public function testTheDailyRefreshPicksUpAReplacedKeyStillTrusted(): void
    {
        // Held without ends, with C ahead of its start. B is replaced part
        // way through its period after the list was fetched.
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $t0 = self::at(self::T0);
        $t1 = self::shift($t0, self::WEEK);
        $t2 = self::shift($t0, 2 * self::WEEK);
        $replacedAt = self::shift($t1, 6 * 3600);
        $replacement = Crypto::new();
        $at = self::shift($replacedAt, 2 * 3600);
        $oldKey = $this->signedAt($at, $this->keyB);
        // Until the list is a day old, a 51Did signed with B after the
        // replacement still verifies with the keys held.
        $this->now = $at->getTimestamp();
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed($oldKey)
        );
        $this->assertCount(1, $this->requests);
        // The daily fetch of the whole list brings B's moved end and its
        // replacement, and the same 51Did is then refused.
        $this->now = $t1->getTimestamp()
            + DidClient::KEY_LIST_MAX_AGE_SECONDS + 1;
        $this->queueJson(200, [
            self::entry($t0, $this->keyA, $t1),
            self::entry($t1, $this->keyB, $replacedAt),
            self::entry($replacedAt, $replacement, $t2),
        ]);
        $this->assertSame(
            SignatureCheck::Invalid,
            $client->verifySignatureDetailed($oldKey)
        );
        $this->assertCount(2, $this->requests);
        $this->assertNull(self::datetimeOf($this->lastRequest()));
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed(
                $this->signedAt($at, $replacement)
            )
        );
        $this->assertCount(2, $this->requests);
    }

    public function testAFailureOutsideTheKeysHeldMakesNoRequest(): void
    {
        // Just before the first key, which the tolerance makes a candidate
        // although no key held starts by then. With no key for the date
        // there is no replacement to ask for.
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $before = self::shift(self::at(self::T0), -(self::tolerance() - 60));
        $this->assertSame(
            SignatureCheck::Invalid,
            $client->verifySignatureDetailed(
                $this->signedAt($before, $this->keyC)
            )
        );
        $this->assertCount(1, $this->requests);
    }

    public function testAnEmptyListIsFetchedAgainAtMostOnceAMinute(): void
    {
        // An empty answer has no end, so the next lookup fetches again,
        // with no datetime because no start is held, and the one after
        // waits a minute.
        $this->queueJson(200, []);
        $client = $this->client();
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $fodId = $this->signedAt($inside, $this->keyB);
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed($fodId)
        );
        $this->queueJson(200, []);
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed($fodId)
        );
        $this->assertCount(2, $this->requests);
        $this->assertNull(self::datetimeOf($this->lastRequest()));
        $this->now += 30;
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed($fodId)
        );
        $this->assertCount(2, $this->requests);
        // A minute on, the keys now published verify.
        $this->now += self::refetchInterval();
        $this->queueJson(200, $this->schedule());
        $this->assertSame(
            SignatureCheck::Verified,
            $client->verifySignatureDetailed($fodId)
        );
        $this->assertCount(3, $this->requests);
    }

    public function testAFailedFetchAlsoWaitsTheMinute(): void
    {
        // The time of a fetch limited to once a minute is recorded before
        // the request, so a cloud that cannot answer is not asked again on
        // every lookup. The failure itself is raised, as for any key fetch.
        $t2 = self::shift(self::at(self::T0), 2 * self::WEEK);
        $this->now = $t2->getTimestamp() - 2 * 3600;
        $this->queueJson(200, $this->startedSchedule());
        $client = $this->client();
        $client->publicKeys();
        $past = self::shift($t2, self::tolerance() + 3600);
        $this->now = $past->getTimestamp();
        $fodId = $this->signedAt($past, Crypto::new());
        $this->queue(500, 'key service down');
        try {
            $client->verifySignatureDetailed($fodId);
            $this->fail('Expected a CloudException.');
        } catch (CloudException $exception) {
            $this->assertSame(500, $exception->getStatusCode());
        }
        $this->now += 30;
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed($fodId)
        );
        $this->assertCount(2, $this->requests);
    }

    public function testAClockSetBackDoesNotHoldAFetchBack(): void
    {
        $t2 = self::shift(self::at(self::T0), 2 * self::WEEK);
        $this->now = $t2->getTimestamp() - 2 * 3600;
        $this->queueJson(200, $this->startedSchedule());
        $client = $this->client();
        $client->publicKeys();
        $past = $this->signedAt(
            self::shift($t2, self::tolerance() + 3600),
            Crypto::new()
        );
        $this->queueJson(200, $this->startedSchedule());
        $client->publicKeyFor($past);
        $this->assertCount(2, $this->requests);
        // Set back an hour, so the clock reads before that fetch, and the
        // next date past the end still fetches.
        $this->now -= 3600;
        $this->queueJson(200, $this->startedSchedule());
        $client->publicKeyFor($past);
        $this->assertCount(3, $this->requests);
    }

    // ----- Selection -----

    public function testPublicKeyForIsTheLatestStartOnOrBeforeTheDate(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $t0 = self::at(self::T0);
        $this->assertSame(
            $this->keyA->publicKeyPem(),
            $client->publicKeyFor($this->signedAt($t0, $this->keyA))->pem
        );
        $inB = self::shift($t0, self::WEEK);
        $this->assertSame(
            $this->keyB->publicKeyPem(),
            $client->publicKeyFor($this->signedAt($inB, $this->keyB))->pem
        );
        // A date after the newest start held triggers one refetch, and the
        // newest key is still the answer when the list has not grown.
        $this->queueJson(200, $this->schedule());
        $inC = self::shift($t0, 5 * self::WEEK);
        $this->assertSame(
            $this->keyC->publicKeyPem(),
            $client->publicKeyFor($this->signedAt($inC, $this->keyC))->pem
        );
        $this->assertCount(2, $this->requests);
    }

    public function testEarlierNeighbourAcceptedWithinToleranceAfterBoundary(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $boundary = self::shift(self::at(self::T0), self::WEEK);
        $tolerance = self::tolerance();
        // A minute inside the tolerance, where the earlier key is tried,
        // and an hour outside it, where it is not. The two sit far apart on
        // purpose, because a pair of dates a minute either side of the real
        // figure would tell a reader where that figure falls.
        $justAfter = self::shift($boundary, $tolerance - 60);
        $this->assertTrue($client->verifySignature(
            $this->signedAt($justAfter, $this->keyA)
        ));
        $wellAfter = self::shift($boundary, $tolerance + 3600);
        // The failure is checked once more against a fresh answer.
        $this->queueJson(200, $this->schedule());
        $this->assertFalse($client->verifySignature(
            $this->signedAt($wellAfter, $this->keyA)
        ));
        $this->assertCount(2, $this->requests);
    }

    public function testLaterNeighbourAcceptedWithinToleranceBeforeBoundary(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $boundary = self::shift(self::at(self::T0), self::WEEK);
        $tolerance = self::tolerance();
        // A minute inside the tolerance and an hour outside it, as above.
        $justBefore = self::shift($boundary, -($tolerance - 60));
        $this->assertTrue($client->verifySignature(
            $this->signedAt($justBefore, $this->keyB)
        ));
        $wellBefore = self::shift($boundary, -($tolerance + 3600));
        // The failure is checked once more against a fresh answer.
        $this->queueJson(200, $this->schedule());
        $this->assertFalse($client->verifySignature(
            $this->signedAt($wellBefore, $this->keyB)
        ));
        $this->assertCount(2, $this->requests);
    }

    public function testNoCandidateBeforeTheSchedule(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        // Primed, so the request count below shows that a date nothing
        // covers is answered from the keys held.
        $client->publicKeys();
        $tolerance = self::tolerance();
        // Far enough before the first key that the tolerance does not
        // reach the date, so nothing in the schedule can have signed it.
        $before = self::shift(self::at(self::T0), -($tolerance + 3600));
        $fodId = $this->signedAt($before, $this->keyA);
        $this->assertFalse($client->verifySignature($fodId));
        $this->assertNull($client->publicKeyFor($fodId));
        $this->assertCount(1, $this->requests);
    }

    // ----- Offline verification -----

    public function testVerifySignatureTrueWithTheKeyInForce(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $this->assertTrue($this->client()->verifySignature(
            $this->signedAt($inside, $this->keyB)
        ));
    }

    public function testVerifySignatureFalseWithTheWrongKey(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $this->assertFalse($this->client()->verifySignature(
            $this->signedAt($inside, $this->keyC)
        ));
    }

    public function testVerifySignatureFalseForVersion2(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $fodId = $this->signedAt($inside, $this->keyB, null, Version::Version2);
        $this->assertSame(Version::Version2, $fodId->getVersion());
        $this->assertFalse($this->client()->verifySignature($fodId));
        $this->assertCount(0, $this->requests);
    }

    public function testVerifySignatureFalseForPayloadShorterThanBase(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        // A Reserved type header-only payload parses as a FodId but is
        // shorter than the base for a 32 byte match key.
        $payload = chr(0b1100_0001)
            . str_repeat("\x00", FodIdLayout::HEADER_LENGTH - 1);
        $fodId = $this->signedAt($inside, $this->keyB, $payload);
        $this->assertFalse($this->client()->verifySignature($fodId));
        $this->assertCount(0, $this->requests);
    }

    public function testVerifySignatureTrueForPayloadLongerThanBase(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        // A creator context section after the base, which the signature
        // covers.
        $payload = self::payload() . "\x00" . str_repeat("\xAB", 18);
        $this->assertTrue($this->client()->verifySignature(
            $this->signedAt($inside, $this->keyB, $payload)
        ));
    }

    public function testVerifySignatureTrueForALongContextSection(): void
    {
        // The service accepts a context section of a version it does not
        // implement at any length, so an older verifier keeps working when
        // a newer version ships, and this client must do the same.
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $this->assertTrue($this->client()->verifySignature(
            $this->signedAt($inside, $this->keyB, self::longContextPayload())
        ));
    }

    public function testVerifySignatureTrueForALongCreatorDomain(): void
    {
        // The creator domain is a deployment parameter, so a self-hosted
        // container may sign with a longer one and its identifiers must
        // still verify.
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $fodId = $this->signedAt(
            $inside,
            $this->keyB,
            null,
            Version::Version3,
            self::longDomain()
        );
        $this->assertSame(self::longDomain(), $fodId->getDomain());
        $this->assertTrue($this->client()->verifySignature($fodId));
    }

    public function testVerifySignatureFalseForATamperedSignature(): void
    {
        // Structurally sound and cryptographically wrong. The value reads
        // as a 51Did and the offline check then says it does not verify.
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $raw = $this->signedAt($inside, $this->keyB)->asByteArray();
        $raw[strlen($raw) - 1] = $raw[strlen($raw) - 1] ^ "\xFF";
        $read = FodId::tryFromByteArray($raw);
        $this->assertTrue($read->ok);
        $this->assertSame(ParseStatus::Parsed, $read->status);
        $this->assertFalse($this->client()->verifySignature($read->fodId));
    }

    public function testKeyEndpointFailureIsRaisedAndNeverAnInvalidSignature(): void
    {
        // A key that cannot be obtained leaves the signature unjudged, so
        // the answer is the failure itself and not false.
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $fodId = $this->signedAt($inside, $this->keyB);
        $this->queue(500, 'key service down');
        try {
            $this->client()->verifySignature($fodId);
            $this->fail('Expected a CloudException.');
        } catch (CloudException $exception) {
            $this->assertSame(500, $exception->getStatusCode());
        }
        $unreachable = new DidClient(
            self::RESOURCE,
            null,
            self::ENDPOINT,
            function (): array {
                throw new RuntimeException('No response from the cloud.');
            }
        );
        $this->expectException(RuntimeException::class);
        $unreachable->verifySignature($fodId);
    }

    public function testVerifySignatureTrueForRandomIdentifier(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $payload = chr((1 << 6) | 0b001) . pack('V', 1)
            . str_repeat("\x42", FodIdLayout::GUID_LENGTH);
        $this->assertTrue($this->client()->verifySignature(
            $this->signedAt($inside, $this->keyB, $payload)
        ));
    }

    // ----- Cloud verification -----

    public function testVerifyValid(): void
    {
        $this->queueJson(200, ['valid' => true]);
        $fodId = $this->signedAt(self::at(self::T0), $this->keyA);
        $this->assertTrue($this->client()->verify($fodId));
        $request = $this->lastRequest();
        $this->assertSame('GET', $request['method']);
        // Both names, so a cloud reading only the older owid name and one
        // reading 51did first both find the identifier.
        $this->assertSame(
            self::ENDPOINT . 'id/verify/' . self::RESOURCE
                . '?51did=' . $fodId->asBase64Url()
                . '&owid=' . $fodId->asBase64Url(),
            $request['url']
        );
        $this->assertStringNotContainsString(self::LICENCE, $request['url']);
    }

    public function testVerifyInvalid(): void
    {
        $this->queueJson(400, ['valid' => false]);
        $this->assertFalse($this->client()->verify($this->someId()));
    }

    public function testVerifyErrorsThrowsWithTheCloudMessage(): void
    {
        // A value that reads as a 51Did here can still be refused by the
        // cloud, and then the cloud's own message is what the caller sees.
        $this->queueJson(400, ['errors' => [self::NOT_A_51DID]]);
        try {
            $this->client()->verify($this->someId());
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                self::NOT_A_51DID,
                $exception->getMessage()
            );
        }
        $this->assertCount(1, $this->requests);
    }

    /**
     * Values that are not a 51Did, each with the status the read reports,
     * so a test can show the reason reached the caller unchanged.
     *
     * @return array<int, array{string, ParseStatus|FodIdParseStatus}>
     */
    private function malformedValues(): array
    {
        // A sound envelope whose payload is one byte short for its type,
        // written as bytes because no FodId can exist for it.
        $short = Envelopes::bytes(
            $this->keyA,
            self::DOMAIN,
            self::at(self::T0),
            substr(self::payload(), 0, FodIdLayout::PAYLOAD_LENGTH - 1)
        );
        $good = $this->signedAt(self::at(self::T0), $this->keyA)->asByteArray();
        return [
            ['not a 51did', ParseStatus::InvalidBase64],
            ['AzUxZC5jb20A', ParseStatus::UnexpectedEnd],
            ['', ParseStatus::MissingInput],
            [base64_encode("\x00"), ParseStatus::AbsentNode],
            [base64_encode($good . "\x00"), ParseStatus::ByteCountMismatch],
            [base64_encode($short), FodIdParseStatus::InvalidTypePayloadLength],
        ];
    }

    public function testVerifyRefusesAMalformedValueBeforeAnyRequest(): void
    {
        foreach ($this->malformedValues() as [$value, $status]) {
            // A key list is queued so that a fetch, were one attempted,
            // would succeed and be counted rather than fail for want of an
            // answer.
            $this->requests = [];
            $this->queueJson(200, $this->schedule());
            try {
                $this->client()->verify($value);
                $this->fail('Expected a malformed value to be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString(
                    $status->value,
                    $exception->getMessage()
                );
                $this->assertStringNotContainsString(
                    'far longer',
                    $exception->getMessage()
                );
            }
            // Neither a key fetch nor the verify call reached the transport.
            $this->assertCount(0, $this->requests);
        }
    }

    public function testRedeemRefusesAMalformedValueBeforeAnyRequest(): void
    {
        foreach ($this->malformedValues() as [$value, $status]) {
            $this->requests = [];
            $this->queueJson(200, $this->schedule());
            try {
                $this->client()->redeem($value, 'SEALED', 'C');
                $this->fail('Expected a malformed value to be refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString(
                    $status->value,
                    $exception->getMessage()
                );
            }
            $this->assertCount(0, $this->requests);
        }
    }

    /**
     * A value whose payload names a version this package does not know is
     * refused with the version and the status in the message.
     */
    public function testAnUnknownPayloadVersionIsNamedInTheRefusal(): void
    {
        foreach ([1 => "\x15", 2 => "\x25", 3 => "\x35"] as $version => $flags) {
            $value = base64_encode(Envelopes::bytes(
                $this->keyA,
                self::DOMAIN,
                self::at(self::T0),
                $flags . substr(self::payload(), 1)
            ));
            foreach ([
                fn () => $this->client()->verify($value),
                fn () => $this->client()->redeem($value, 'SEALED', 'C'),
            ] as $call) {
                try {
                    $call();
                    $this->fail('Expected the value to be refused.');
                } catch (InvalidArgumentException $exception) {
                    $this->assertStringContainsString(
                        "(UnsupportedPayloadVersion, payload version $version)",
                        $exception->getMessage()
                    );
                }
            }
        }
        $this->assertCount(0, $this->requests);
    }

    public function testAWellFormedStringIsSentAsGiven(): void
    {
        // The read is a check and not a rewrite. The cloud receives the
        // value in whichever alphabet the caller was handed.
        $fodId = $this->signedAt(self::at(self::T0), $this->keyA);
        foreach ([$fodId->asBase64(), $fodId->asBase64Url()] as $given) {
            $this->queueJson(200, ['valid' => true]);
            $this->assertTrue($this->client()->verify($given));
            $this->assertSame(
                self::ENDPOINT . 'id/verify/' . self::RESOURCE
                    . '?51did=' . rawurlencode($given)
                    . '&owid=' . rawurlencode($given),
                $this->lastRequest()['url']
            );
        }
    }

    public function testVerifyAcceptsPaddedAndUnpaddedValues(): void
    {
        // A long domain and a long context section change nothing about
        // which forms the cloud is sent.
        $fodId = $this->signedAt(
            self::at(self::T0),
            $this->keyA,
            self::longContextPayload(),
            Version::Version3,
            self::longDomain()
        );
        $padded = $fodId->asBase64();
        $unpadded = $fodId->asBase64Url();
        $this->assertSame(rtrim(strtr($padded, '+/', '-_'), '='), $unpadded);
        $this->queueJson(200, ['valid' => true]);
        $this->queueJson(200, ['valid' => true]);
        $client = $this->client();
        $this->assertTrue($client->verify($padded));
        $this->assertTrue($client->verify($unpadded));
        $this->assertCount(2, $this->requests);
    }

    public function testVerifyRefusesAnAbsurdlyLongValueBeforeTransport(): void
    {
        // The guard is client policy and fires before the value is read, so
        // the message names the length and not a parse status, even for a
        // value that would also fail to read.
        foreach ([str_repeat('A', 8192), str_repeat('!', 8192)] as $value) {
            try {
                $this->client()->verify($value);
                $this->fail('Expected an InvalidArgumentException.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString(
                    'far longer',
                    $exception->getMessage()
                );
                $this->assertStringNotContainsString(
                    'not a 51Did',
                    $exception->getMessage()
                );
            }
        }
        // Neither a key fetch nor the verify call reached the transport.
        $this->assertCount(0, $this->requests);
    }

    public function testVerifyOtherStatusThrowsCloudException(): void
    {
        $this->queue(500, 'boom');
        $this->expectException(CloudException::class);
        $this->client()->verify($this->someId());
    }

    // ----- Redeem -----

    public function testRedeemSendsAPostFormWithTheFields(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'verified',
            'verifiedAt' => '2026-08-07T09:15:32Z',
            'secondsSinceVerified' => 2,
        ]);
        $fodId = $this->signedAt(self::at(self::T0), $this->keyA);
        $this->client()->redeem($fodId, 'SEALED', 'TRANSACTION');
        $request = $this->lastRequest();
        $this->assertSame('POST', $request['method']);
        // The bare path. The cloud's POST route takes the resource key from
        // the form, and neither key is in the URL.
        $this->assertSame(self::ENDPOINT . 'id/redeem', $request['url']);
        $this->assertStringNotContainsString(self::LICENCE, $request['url']);
        $this->assertStringNotContainsString(self::RESOURCE, $request['url']);
        $this->assertStringNotContainsString('?', $request['url']);
        parse_str($request['body'], $form);
        $this->assertSame([
            'resource' => self::RESOURCE,
            '51did' => $fodId->asBase64Url(),
            'sealedResult' => 'SEALED',
            'result' => 'SEALED',
            'transaction' => 'TRANSACTION',
            'challenge' => 'TRANSACTION',
            'license' => self::LICENCE,
        ], $form);
        $this->assertContains(
            'Content-Type: application/x-www-form-urlencoded',
            $request['headers']
        );
    }

    /**
     * A client built with the arguments given by name, and the test's
     * endpoint, transport and clock.
     *
     * @param array<string, string|null> $arguments
     */
    private function clientNamed(array $arguments): DidClient
    {
        return new DidClient(self::RESOURCE, ...array_merge($arguments, [
            'endpoint' => self::ENDPOINT,
            'transport' => function (
                string $method,
                string $url,
                array $headers,
                string $body
            ): array {
                $this->requests[] = compact('method', 'url', 'headers', 'body');
                if ($this->responses === []) {
                    throw new RuntimeException("No response queued for {$url}.");
                }
                return array_shift($this->responses);
            },
            'clock' => fn (): int => $this->now,
        ]));
    }

    /**
     * The License Key given by name as licenseKey is held and sent with
     * redeem as `license`.
     */
    public function testTheLicenseKeyIsGivenByNameAsLicenseKey(): void
    {
        $client = $this->clientNamed(['licenseKey' => self::LICENCE]);
        $this->assertTrue($client->hasLicenseKey());
        $this->queueJson(200, ['context' => 'unreadable']);
        $client->redeem($this->someId(), 'SEALED', 'TRANSACTION');
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame(self::LICENCE, $form['license'] ?? null);
    }

    /**
     * The deprecated name licenceKey still gives the License Key, which
     * is held and sent with redeem as `license`, and the deprecated
     * hasLicenceKey() still answers.
     */
    public function testTheDeprecatedNameLicenceKeyStillGivesTheLicenseKey(): void
    {
        $client = null;
        $this->assertSame(
            ['The licenceKey parameter of DidClient::__construct() is '
                . 'obsolete. Use licenseKey.'],
            self::deprecations(function () use (&$client): void {
                $client = $this->clientNamed(['licenceKey' => self::LICENCE]);
            })
        );
        $this->assertTrue($client->hasLicenseKey());
        $this->assertSame(
            ['DidClient::hasLicenceKey() is obsolete. Use hasLicenseKey().'],
            self::deprecations(function () use ($client): void {
                $this->assertTrue($client->hasLicenceKey());
            })
        );
        $this->queueJson(200, ['context' => 'unreadable']);
        $client->redeem($this->someId(), 'SEALED', 'TRANSACTION');
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame(self::LICENCE, $form['license'] ?? null);
    }

    public function testHasLicenceKeyAnswersAsHasLicenseKey(): void
    {
        $this->assertTrue($this->client()->hasLicenseKey());
        $this->assertFalse($this->client(null)->hasLicenseKey());
        $this->assertFalse($this->client('')->hasLicenseKey());
        $this->assertCount(2, self::deprecations(function (): void {
            $this->assertTrue($this->client()->hasLicenceKey());
            $this->assertFalse($this->client(null)->hasLicenceKey());
        }));
    }

    /**
     * Neither the resource key nor the License Key appears in the message
     * when the cloud cannot be reached, or in a message or body that
     * carries the cloud's answer.
     */
    public function testTheKeysAreHiddenInMessages(): void
    {
        $unreachable = new DidClient(
            self::RESOURCE,
            self::LICENCE,
            self::ENDPOINT,
            static function (string $method, string $url): array {
                throw new RuntimeException(
                    "No response from {$url}. Failed to open {$url}."
                );
            }
        );
        try {
            $unreachable->publicKeys();
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString(
                self::RESOURCE,
                $exception->getMessage()
            );
            $this->assertStringContainsString(
                'id/key/(hidden)',
                $exception->getMessage()
            );
        }

        $this->queue(400, json_encode([
            'errors' => ["'" . self::RESOURCE . "' could not be read."],
        ]));
        try {
            $this->client()->publicKeys();
            $this->fail('Expected a CloudException.');
        } catch (CloudException $exception) {
            $this->assertSame(400, $exception->getStatusCode());
            $this->assertStringNotContainsString(
                self::RESOURCE,
                $exception->getMessage()
            );
            $this->assertStringNotContainsString(
                self::RESOURCE,
                $exception->getBody()
            );
        }
    }

    public function testALicenseKeyGivenUnderBothNamesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->clientNamed([
            'licenseKey' => self::LICENCE,
            'licenceKey' => self::LICENCE,
        ]);
    }

    public function testRedeemOmitsLicenceWhenNoneGiven(): void
    {
        $this->queueJson(200, ['context' => 'unreadable']);
        $this->client(null)->redeem($this->someId(), 'SEALED', '');
        parse_str($this->lastRequest()['body'], $form);
        $this->assertArrayNotHasKey('license', $form);
        $this->assertSame(
            ['resource', '51did', 'sealedResult', 'result', 'transaction',
                'challenge'],
            array_keys($form)
        );
    }

    public function testRedeemedWithFactors(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'mismatch',
            'factors' => self::NINE_FACTORS,
            'verifiedAt' => '2026-08-07T09:15:32Z',
            'secondsSinceVerified' => 2,
        ]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(ContextOutcome::Mismatch, $result->context);
        $this->assertSame(SignatureOutcome::Verified, $result->signature);
        $this->assertSame(FactorOutcome::Verified, $result->factors['transport']);
        $this->assertSame(FactorOutcome::Mismatch, $result->factors['device']);
        $this->assertCount(9, $result->factors);
        $this->assertSame(
            '2026-08-07T09:15:32Z',
            $result->verifiedAt->format('Y-m-d\TH:i:s\Z')
        );
        $this->assertSame(2, $result->secondsSinceVerified);
        $this->assertSame(200, $result->statusCode);
        $this->assertSame('mismatch', $result->rawContext);
        $this->assertSame(
            self::NINE_FACTORS,
            $result->toArray()['factors']
        );
    }

    /**
     * Cloud release 4.4.38 split the browser factor into four. Each of the
     * four is read under its own name with its own outcome, so a version
     * mismatch beside a verified name (an upgrade) is told apart from a
     * mismatched name (a different operating system or browser), and a
     * misconfigured factor stays misconfigured rather than reading as a
     * mismatch.
     */
    public function testRedeemReadsTheFourBrowserFactors(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'mismatch',
            'factors' => self::NINE_FACTORS,
            'verifiedAt' => '2026-08-07T09:15:32Z',
            'secondsSinceVerified' => 2,
        ]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(
            [
                'transport', 'device', 'browserip', 'connectionip', 'asn',
                'platformname', 'platformversion', 'browsername',
                'browserversion',
            ],
            array_keys($result->factors)
        );
        $this->assertSame(
            FactorOutcome::Verified,
            $result->factors['platformname']
        );
        $this->assertSame(
            FactorOutcome::Mismatch,
            $result->factors['platformversion']
        );
        $this->assertSame(
            FactorOutcome::Mismatch,
            $result->factors['browsername']
        );
        $this->assertSame(
            FactorOutcome::Misconfigured,
            $result->factors['browserversion']
        );
        $this->assertArrayNotHasKey('browser', $result->factors);
    }

    /**
     * A factor the creating service recorded no value for reads as
     * {@see FactorOutcome::NotRecorded}, which is its own outcome and
     * neither a mismatch nor misconfigured, so the three sit side by side
     * in one answer without being confused for each other.
     */
    public function testRedeemReadsANotRecordedFactorAsItsOwnOutcome(): void
    {
        $factors = [
            'transport' => 'notrecorded', 'device' => 'verified',
            'browserip' => 'mismatch', 'connectionip' => 'verified',
            'asn' => 'misconfigured',
            'platformname' => 'verified',
            'platformversion' => 'notrecorded',
            'browsername' => 'verified', 'browserversion' => 'verified',
        ];
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'mismatch',
            'factors' => $factors,
        ]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(
            FactorOutcome::NotRecorded,
            $result->factors['transport']
        );
        $this->assertSame(
            FactorOutcome::NotRecorded,
            $result->factors['platformversion']
        );
        $this->assertSame(
            FactorOutcome::Mismatch,
            $result->factors['browserip']
        );
        $this->assertSame(
            FactorOutcome::Misconfigured,
            $result->factors['asn']
        );
        $this->assertSame(
            FactorOutcome::Verified,
            $result->factors['device']
        );
        $this->assertNotSame(
            FactorOutcome::Mismatch,
            $result->factors['transport'],
            'a factor with no recorded value is not a mismatch'
        );
        $this->assertNotSame(
            FactorOutcome::Misconfigured,
            $result->factors['transport'],
            'a factor with no recorded value is not misconfigured'
        );
        $this->assertSame($factors, $result->toArray()['factors']);
    }

    /**
     * A factor value the package does not know still reads as a mismatch,
     * so adding notrecorded has not turned an unexpected word into a pass
     * or into an outcome that says nothing was checked.
     */
    public function testRedeemReadsAnUnknownFactorValueAsAMismatch(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'mismatch',
            'factors' => ['transport' => 'somethingnewer'],
        ]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(
            FactorOutcome::Mismatch,
            $result->factors['transport']
        );
    }

    /**
     * A factor word is compared without regard to case, so a word in
     * another case reads as its own outcome rather than as a mismatch,
     * whilst a word the package does not know is still a mismatch in any
     * case. See
     * https://github.com/51Degrees/specifications/blob/main/did-specification/package-surface.md#what-the-verification-outcomes-are
     */
    public function testRedeemReadsAFactorWordInAnyCase(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'mismatch',
            'factors' => [
                'transport' => 'Verified',
                'device' => 'NotRecorded',
                'browserip' => 'MISCONFIGURED',
                'connectionip' => 'Mismatch',
                'asn' => 'SomethingNewer',
            ],
        ]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(
            [
                'transport' => FactorOutcome::Verified,
                'device' => FactorOutcome::NotRecorded,
                'browserip' => FactorOutcome::Misconfigured,
                'connectionip' => FactorOutcome::Mismatch,
                'asn' => FactorOutcome::Mismatch,
            ],
            $result->factors
        );
        foreach (FactorOutcome::cases() as $outcome) {
            $words = [strtoupper($outcome->value), ucfirst($outcome->value)];
            foreach ($words as $word) {
                $this->assertSame(
                    $outcome,
                    FactorOutcome::fromCloud($word),
                    $word
                );
            }
        }
    }

    /** Every outcome carries the cloud's own word for itself. */
    public function testTheFactorOutcomesAreTheWordsTheCloudWrites(): void
    {
        $this->assertSame(
            ['verified', 'mismatch', 'misconfigured', 'notrecorded'],
            array_map(
                static fn (FactorOutcome $o): string => $o->value,
                FactorOutcome::cases()
            )
        );
    }

    /**
     * A body carrying only the single browser factor that releases before
     * 4.4.38 sent does not populate any of the four that replaced it, so
     * an old answer is never read as a verdict on the new factors.
     */
    public function testRedeemWithOnlyTheOldBrowserFactorPopulatesNoneOfTheFour(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'mismatch',
            'factors' => ['transport' => 'verified', 'device' => 'verified',
                'browserip' => 'verified', 'connectionip' => 'verified',
                'asn' => 'verified', 'browser' => 'mismatch'],
            'verifiedAt' => '2026-08-07T09:15:32Z',
            'secondsSinceVerified' => 2,
        ]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertCount(6, $result->factors);
        foreach (self::BROWSER_FACTORS as $name) {
            $this->assertArrayNotHasKey($name, $result->factors, $name);
        }
    }

    public function testRedeemedWithoutFactors(): void
    {
        $body = ['signature' => 'invalid', 'context' => 'verified',
            'verifiedAt' => '2026-08-07T09:15:32Z', 'secondsSinceVerified' => 0];
        $this->queueJson(200, $body);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(ContextOutcome::Verified, $result->context);
        $this->assertSame(SignatureOutcome::Invalid, $result->signature);
        $this->assertNull($result->factors);
        $this->assertSame(0, $result->secondsSinceVerified);
        $this->assertSame($body, $result->toArray());
        $this->assertSame(json_encode($body), $result->raw);
    }

    public function testRedeemExpired(): void
    {
        $this->queueJson(200, ['context' => 'expired',
            'verifiedAt' => '2026-08-07T09:15:32Z', 'secondsSinceVerified' => 14]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(ContextOutcome::Expired, $result->context);
        $this->assertSame(SignatureOutcome::Unknown, $result->signature);
        $this->assertSame(14, $result->secondsSinceVerified);
        $this->assertNotNull($result->verifiedAt);
        $this->assertArrayNotHasKey('signature', $result->toArray());
    }

    public function testRedeemReplayed(): void
    {
        $this->queueJson(200, ['context' => 'replayed']);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(ContextOutcome::Replayed, $result->context);
        $this->assertNull($result->verifiedAt);
        $this->assertNull($result->secondsSinceVerified);
        $this->assertSame(['context' => 'replayed'], $result->toArray());
    }

    public function testRedeemUnreadable(): void
    {
        $this->queueJson(200, ['context' => 'unreadable']);
        $result = $this->client()->redeem($this->someId(), 'not-base64url!!', 'C');
        $this->assertSame(ContextOutcome::Unreadable, $result->context);
        $this->assertSame(200, $result->statusCode);
    }

    public function testRedeemUnconfirmedIs503(): void
    {
        $this->queueJson(503, ['context' => 'unconfirmed']);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(ContextOutcome::Unconfirmed, $result->context);
        $this->assertSame(503, $result->statusCode);
    }

    public function testRedeemUnknownContextFailsClosedAndKeepsTheRaw(): void
    {
        $this->queueJson(200, ['context' => 'somethingnew']);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(ContextOutcome::Unreadable, $result->context);
        $this->assertSame('somethingnew', $result->rawContext);
    }

    public function testRedeemNonJsonBodyFailsClosed(): void
    {
        $this->queue(200, '<html>proxy</html>');
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(ContextOutcome::Unreadable, $result->context);
        $this->assertSame('', $result->rawContext);
        $this->assertSame('<html>proxy</html>', $result->raw);
    }

    public function testRedeem400ThrowsWithTheCloudErrors(): void
    {
        $this->queueJson(400, ['errors' => [self::NOT_A_51DID]]);
        try {
            $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                self::NOT_A_51DID,
                $exception->getMessage()
            );
        }
    }

    public function testRedeemRefusesAnAbsurdlyLongValueBeforeTransport(): void
    {
        try {
            $this->client()->redeem(str_repeat('A', 8192), 'SEALED', 'C');
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'far longer',
                $exception->getMessage()
            );
        }
        // Neither a key fetch nor the redeem call reached the transport.
        $this->assertCount(0, $this->requests);
    }

    public function testRedeem404ThrowsNotSupported(): void
    {
        $this->queue(404, '');
        try {
            $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->fail('Expected a NotSupportedException.');
        } catch (NotSupportedException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
            $this->assertInstanceOf(CloudException::class, $exception);
        }
    }

    public function testRedeem404NamesTheEndpointWithoutKeys(): void
    {
        $this->queue(404, '');
        try {
            $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->fail('Expected a NotSupportedException.');
        } catch (NotSupportedException $exception) {
            $message = $exception->getMessage();
            $this->assertStringContainsString(
                self::ENDPOINT . 'id/redeem',
                $message
            );
            $this->assertStringContainsString(
                'does not offer the creator context',
                $message
            );
            $this->assertStringNotContainsString(self::RESOURCE, $message);
            $this->assertStringNotContainsString(self::LICENCE, $message);
        }
    }

    public function testRedeemOtherStatusThrowsCloudException(): void
    {
        $this->queue(500, 'server error');
        try {
            $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->fail('Expected a CloudException.');
        } catch (CloudException $exception) {
            $this->assertNotInstanceOf(
                NotSupportedException::class,
                $exception
            );
            $this->assertSame(500, $exception->getStatusCode());
            $this->assertSame('server error', $exception->getBody());
        }
    }

    /**
     * Each call the client makes, with the endpoint its errors name.
     *
     * @return array<string, array{string, callable(DidClient): mixed}>
     */
    private function everyCall(): array
    {
        $id = $this->someId();
        return [
            'key list' => [
                self::ENDPOINT . 'id/key',
                static fn (DidClient $client) => $client->publicKeys(),
            ],
            'verify' => [
                self::ENDPOINT . 'id/verify',
                static fn (DidClient $client) => $client->verify($id),
            ],
            'detailed verify' => [
                self::ENDPOINT . 'id/verify',
                static fn (DidClient $client) => $client->verifyDetailed($id),
            ],
            'redeem' => [
                self::ENDPOINT . 'id/redeem',
                static fn (DidClient $client) => $client->redeem(
                    $id,
                    'SEALEDRESULTVALUE',
                    'TRANSACTIONVALUE'
                ),
            ],
        ];
    }

    public function testARedirectIsAFailureNamingTheEndpointAndStatus(): void
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            foreach ($this->everyCall() as $name => [$endpoint, $call]) {
                $this->requests = [];
                // A body that repeats what was sent, as a redirect page can.
                $this->queue(
                    $status,
                    'Moved: ' . self::ENDPOINT . 'id/verify/' . self::RESOURCE
                    . ' ' . self::LICENCE
                    . ' SEALEDRESULTVALUE TRANSACTIONVALUE'
                );
                try {
                    $call($this->client());
                    $this->fail("Expected a CloudException for {$name}.");
                } catch (CloudException $exception) {
                    $message = $exception->getMessage();
                    $this->assertSame($status, $exception->getStatusCode());
                    $this->assertStringContainsString(
                        "The endpoint {$endpoint} answered {$status}, "
                        . 'a redirect',
                        $message,
                        $name
                    );
                    foreach ([
                        self::RESOURCE,
                        self::LICENCE,
                        'SEALEDRESULTVALUE',
                        'TRANSACTIONVALUE',
                    ] as $secret) {
                        $this->assertStringNotContainsString(
                            $secret,
                            $message,
                            $name
                        );
                    }
                    $this->assertSame('', $exception->getBody(), $name);
                }
                $this->assertCount(1, $this->requests, $name);
            }
        }
    }

    /** The License Key is hidden in each result, key, and error. */
    public function testTheLicenseKeyIsHiddenInEachResultKeyAndError(): void
    {
        $license = 'SECRET+KEY/1';
        foreach (['SECRET\\u002BKEY\\/1', '\\u0053ecret%2BKEY%2f1', 'SECRET\\\\u002bKEY\\\\/1'] as $written) {
            foreach ([200, 400, 401, 404, 500, 503] as $status) {
                foreach ([
                    '{"valid": false, "error": "No KEY", "KEY": "KEY"}',
                    '{"status": "Redeemed", "context": {"creatorNullReason": "No KEY"}, "KEY": "KEY"}',
                    '{"errors": ["No KEY"]}',
                    '[{"startsAt": "KEY", "publicKey": "KEY"}]',
                    'No KEY',
                ] as $answer) {
                    foreach ($this->everyCall() as $name => [, $call]) {
                        $this->queue($status, str_replace('KEY', $written, $answer));
                        $client = $this->client($license);
                        try {
                            $held = [$call($client), $client];
                        } catch (\Throwable $exception) {
                            $held = [
                                (string) $exception,
                                $exception instanceof CloudException ? $exception->getBody() : '',
                                self::textInTrace($exception),
                            ];
                        }
                        $this->assertStringNotContainsStringIgnoringCase('ecret', print_r($held, true), $name);
                    }
                }
            }
        }
    }

    /**
     * The text in the arguments of a failure's stack trace, at any depth of
     * an array. An object is left out, as it can hold the whole test run.
     */
    private static function textInTrace(\Throwable $failure): string
    {
        $text = [];
        $arguments = array_column($failure->getTrace(), 'args');
        array_walk_recursive($arguments, static function ($argument, $name) use (&$text): void {
            $text[] = $name;
            $text[] = is_scalar($argument) ? (string) $argument : '';
        });

        return implode("\n", $text);
    }

    public function testTransportFailurePropagatesAsRuntimeException(): void
    {
        $client = new DidClient(
            self::RESOURCE,
            null,
            self::ENDPOINT,
            function (): array {
                throw new RuntimeException('No response from the cloud.');
            }
        );
        $this->expectException(RuntimeException::class);
        $client->redeem($this->someId(), 'SEALED', 'C');
    }

    // ----- Sealed result, transaction, status and Human Confidence -----

    /** The message the cloud adds for the obsolete `result` input. */
    private const OBSOLETE_RESULT = 'result is obsolete. Use sealedResult.';

    /** The message the cloud adds for the obsolete `challenge` input. */
    private const OBSOLETE_CHALLENGE =
        'challenge is obsolete. Use transaction.';

    /**
     * The reason the cloud gives in place of the Value to a call without a
     * License Key valid for Human Confidence.
     */
    private const NULL_REASON = 'humanConfidence is a paid feature. You '
        . 'need a License Key valid for Human Confidence, presented on '
        . 'this call, to retrieve it. Visit https://51degrees.com/pricing '
        . 'for details';

    /**
     * The specification's message where an answer that verified or redeemed
     * a 51Did holds neither `humanConfidence` nor
     * `humanConfidenceNullReason`.
     */
    private const NOT_RETURNED =
        'No value: the remote server returned no Human Confidence Value. Check that the cloud endpoint supports Human Confidence.';

    /**
     * Recorded redeem answers, each as the cloud wrote it before `status`
     * was added and as it writes it now, with the HTTP status. The new
     * answers add `status`, `humanConfidence` or
     * `humanConfidenceNullReason` on success, and `obsolete` where the call
     * used an obsolete name, and change nothing else.
     *
     * @return array<string, array{int, string, string}>
     */
    private static function redeemAnswers(): array
    {
        return [
            'success with a Value' => [
                200,
                '{"signature":"verified","context":"verified",'
                    . '"verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":2}',
                '{"signature":"verified","context":"verified",'
                    . '"humanConfidence":"High","status":"success",'
                    . '"verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":2}',
            ],
            'success with factors and a null reason' => [
                200,
                '{"signature":"verified","context":"mismatch",'
                    . '"factors":' . json_encode(self::NINE_FACTORS) . ','
                    . '"verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":2}',
                '{"signature":"verified","context":"mismatch",'
                    . '"factors":' . json_encode(self::NINE_FACTORS) . ','
                    . '"humanConfidenceNullReason":'
                    . json_encode(self::NULL_REASON, JSON_UNESCAPED_SLASHES)
                    . ',"status":"success",'
                    . '"verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":2}',
            ],
            'success with Absent and obsolete names' => [
                200,
                '{"signature":"invalid","context":"verified",'
                    . '"verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":0}',
                '{"signature":"invalid","context":"verified",'
                    . '"humanConfidence":"Absent","status":"success",'
                    . '"verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":0,'
                    . '"obsolete":["' . self::OBSOLETE_RESULT . '","'
                    . self::OBSOLETE_CHALLENGE . '"]}',
            ],
            'expired' => [
                200,
                '{"context":"expired","verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":14}',
                '{"context":"expired","status":"expired",'
                    . '"verifiedAt":"2026-08-07T09:15:32Z",'
                    . '"secondsSinceVerified":14}',
            ],
            'replayed' => [
                200,
                '{"context":"replayed"}',
                '{"context":"replayed","status":"replayed"}',
            ],
            'unreadable with an obsolete name' => [
                200,
                '{"context":"unreadable"}',
                '{"context":"unreadable","status":"unreadable",'
                    . '"obsolete":["' . self::OBSOLETE_RESULT . '"]}',
            ],
            'unconfirmed' => [
                503,
                '{"context":"unconfirmed"}',
                '{"context":"unconfirmed","status":"unconfirmed"}',
            ],
        ];
    }

    /**
     * Runs the call and answers the `E_USER_DEPRECATED` messages it raised,
     * so a test can show which obsolete names were reported.
     *
     * @return string[]
     */
    private static function deprecations(callable $call): array
    {
        $messages = [];
        set_error_handler(
            static function (int $level, string $message) use (&$messages): bool {
                if ($level !== E_USER_DEPRECATED) {
                    return false;
                }
                $messages[] = $message;
                return true;
            }
        );
        try {
            $call();
        } finally {
            restore_error_handler();
        }
        return $messages;
    }

    /**
     * Every member a redeem answer had before `status` was added, so two
     * answers can be compared on exactly what today's callers read.
     *
     * @return array<string, mixed>
     */
    private static function todaysMembers(RedeemResult $result): array
    {
        return [
            'context' => $result->context,
            'rawContext' => $result->rawContext,
            'signature' => $result->signature,
            'factors' => $result->factors,
            'verifiedAt' => $result->verifiedAt?->format(DATE_ATOM),
            'secondsSinceVerified' => $result->secondsSinceVerified,
            'statusCode' => $result->statusCode,
            'toArray' => $result->toArray(),
        ];
    }

    public function testEveryNewRedeemAnswerReadsAsTodaysDid(): void
    {
        foreach (self::redeemAnswers() as $name => [$code, $today, $now]) {
            $this->queue($code, $today);
            $before = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
            $this->queue($code, $now);
            $after = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
            $this->assertSame(
                self::todaysMembers($before),
                self::todaysMembers($after),
                $name
            );
            // A service that sends no status gives the same status, read
            // from context and the HTTP status.
            $this->assertSame($after->status, $before->status, $name);
            $this->assertNull($before->humanConfidence, $name);
            // A service from before the Value sends neither field, and
            // the client says so where the sealed result redeemed.
            $this->assertSame(
                $before->status === RedeemStatus::Success
                    ? self::NOT_RETURNED
                    : null,
                $before->humanConfidenceNullReason,
                $name
            );
            $this->assertSame($now, $after->raw, $name);
        }
    }

    public function testRedeemReadsStatusIntoItsOwnEnumeration(): void
    {
        $expected = [
            'success with a Value' => RedeemStatus::Success,
            'success with factors and a null reason' => RedeemStatus::Success,
            'success with Absent and obsolete names' => RedeemStatus::Success,
            'expired' => RedeemStatus::Expired,
            'replayed' => RedeemStatus::Replayed,
            'unreadable with an obsolete name' => RedeemStatus::Unreadable,
            'unconfirmed' => RedeemStatus::Unconfirmed,
        ];
        foreach (self::redeemAnswers() as $name => [$code, , $now]) {
            $this->queue($code, $now);
            $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->assertSame($expected[$name], $result->status, $name);
        }
    }

    public function testRedeemReadsTheStatusFromContextWhenNoneIsSent(): void
    {
        $expected = [
            'verified' => RedeemStatus::Success,
            'mismatch' => RedeemStatus::Success,
            'nocontext' => RedeemStatus::Success,
            // Not one of the five verdicts, so it can't read as a pass.
            'notcheckable' => RedeemStatus::Unreadable,
            'misconfigured' => RedeemStatus::Success,
            'invaliddate' => RedeemStatus::Success,
            'expired' => RedeemStatus::Expired,
            'replayed' => RedeemStatus::Replayed,
            'unreadable' => RedeemStatus::Unreadable,
            'unconfirmed' => RedeemStatus::Unconfirmed,
            // "success" is a status word, never a context word.
            'success' => RedeemStatus::Unreadable,
            'somethingnew' => RedeemStatus::Unreadable,
        ];
        foreach ($expected as $context => $status) {
            $this->queueJson(200, ['context' => $context]);
            $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->assertSame($status, $result->status, $context);
        }
    }

    public function testWithoutAStatusOnlyTheFiveVerdictsReadAsSuccess(): void
    {
        // https://github.com/51Degrees/specifications/blob/main/did-specification/package-surface.md#the-redemption-outcome
        $verdicts = ['verified', 'mismatch', 'nocontext', 'misconfigured', 'invaliddate'];
        $reasons = ['expired', 'replayed', 'unreadable', 'unconfirmed'];
        foreach (ContextOutcome::cases() as $outcome) {
            $word = $outcome->value;
            $expected = in_array($word, $verdicts, true)
                ? RedeemStatus::Success
                : (in_array($word, $reasons, true)
                    ? RedeemStatus::from($word)
                    : RedeemStatus::Unreadable);
            $this->assertSame(
                $expected,
                RedeemStatus::fromAnswer(null, $word),
                $word
            );
        }
        $this->assertSame(
            RedeemStatus::Unreadable,
            RedeemStatus::fromAnswer(null, 'notcheckable')
        );
    }

    public function testA200WithNeitherStatusNorContextReadsNoOutcome(): void
    {
        // https://github.com/51Degrees/specifications/blob/main/did-specification/package-surface.md#a-sealed-creator-context-result
        $bodies = [
            'signature only' => '{"signature":"verified"}',
            'invalid signature only' => '{"signature":"invalid"}',
            'signature with every other member' => json_encode([
                'signature' => 'verified',
                'factors' => ['transport' => 'verified'],
                'verifiedAt' => '2026-08-07T09:15:32Z',
                'secondsSinceVerified' => 3,
                'humanConfidence' => 'High',
            ]),
            'status and context not strings' => '{"signature":"verified","status":null,"context":1}',
            'empty object' => '{}',
            'array holding an object' => '[{"signature":"verified","context":"verified","status":"success"}]',
            'array of words' => '["signature","verified"]',
            'empty array' => '[]',
            'string' => '"verified"',
            'number' => '42',
            'true' => 'true',
            'null' => 'null',
            'empty' => '',
            'not JSON' => '<html>proxy</html>',
        ];
        foreach ($bodies as $name => $body) {
            $this->queue(200, $body);
            $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->assertSame(RedeemStatus::Unreadable, $result->status, $name);
            $this->assertSame(ContextOutcome::Unreadable, $result->context, $name);
            $this->assertSame(SignatureOutcome::Unknown, $result->signature, $name);
            $this->assertNull($result->humanConfidence, $name);
            $this->assertArrayNotHasKey('signature', $result->toArray(), $name);
            $this->assertSame($body, $result->raw, $name);
        }
    }

    public function testA200WithStatusOrContextReadsTheSignature(): void
    {
        $bodies = [
            'context only' => ['signature' => 'verified', 'context' => 'verified'],
            'status only' => ['signature' => 'verified', 'status' => 'success'],
            'both' => [
                'signature' => 'verified',
                'context' => 'verified',
                'status' => 'success',
            ],
        ];
        foreach ($bodies as $name => $json) {
            $this->queueJson(200, $json);
            $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->assertSame(SignatureOutcome::Verified, $result->signature, $name);
        }
    }

    public function testRedeemWithNoContextAndNoStatusIsUnreadable(): void
    {
        $this->queueJson(200, ['signature' => 'verified']);
        $empty = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(RedeemStatus::Unreadable, $empty->status);

        $this->queue(200, '<html>proxy</html>');
        $html = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(RedeemStatus::Unreadable, $html->status);
    }

    public function testRedeem503IsUnconfirmedWhateverTheBodySays(): void
    {
        $bodies = [
            'empty object' => '{}',
            'not JSON' => '<html>busy</html>',
            'empty' => '',
            'success status' => json_encode([
                'signature' => 'verified',
                'context' => 'verified',
                'status' => 'success',
            ]),
            'verdict only' => json_encode(['context' => 'verified']),
            'other failure' => json_encode([
                'context' => 'replayed',
                'status' => 'replayed',
            ]),
            'success with every field' => json_encode([
                'signature' => 'verified',
                'context' => 'mismatch',
                'status' => 'success',
                'factors' => ['transport' => 'verified', 'asn' => 'mismatch'],
                'verifiedAt' => '2026-08-07T09:15:32Z',
                'secondsSinceVerified' => 3,
                'humanConfidence' => 'High',
                'humanConfidenceNullReason' => self::NULL_REASON,
            ]),
        ];
        foreach ($bodies as $name => $body) {
            $this->queue(503, $body);
            $result = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
            $this->assertSame(RedeemStatus::Unconfirmed, $result->status, $name);
            $this->assertSame(
                ContextOutcome::Unconfirmed,
                $result->context,
                $name
            );
            $this->assertSame('unconfirmed', $result->rawContext, $name);
            $this->assertSame(503, $result->statusCode, $name);
            $this->assertSame($body, $result->raw, $name);
            // Nothing else is read from the body of a 503.
            $this->assertSame(
                SignatureOutcome::Unknown,
                $result->signature,
                $name
            );
            $this->assertNull($result->factors, $name);
            $this->assertNull($result->verifiedAt, $name);
            $this->assertNull($result->secondsSinceVerified, $name);
            $this->assertNull($result->humanConfidence, $name);
            $this->assertNull($result->rawHumanConfidence, $name);
            $this->assertNull($result->humanConfidenceNullReason, $name);
            $this->assertSame(
                ['context' => 'unconfirmed'],
                $result->toArray(),
                $name
            );
        }
    }

    public function testARedeemResultBuiltWithoutAStatusReadsOne(): void
    {
        $replayed = new RedeemResult(
            ContextOutcome::Replayed,
            'replayed',
            SignatureOutcome::Unknown,
            null,
            null,
            null,
            200,
            '{"context":"replayed"}'
        );
        $this->assertSame(RedeemStatus::Replayed, $replayed->status);
        // The constructor takes its values as given, so the status comes
        // from the context passed. Only fromResponse reads the HTTP status.
        $busy = new RedeemResult(
            ContextOutcome::Unconfirmed,
            'unconfirmed',
            SignatureOutcome::Unknown,
            null,
            null,
            null,
            503,
            '{}'
        );
        $this->assertSame(RedeemStatus::Unconfirmed, $busy->status);
    }

    public function testRedeemReadsAnUnknownStatusAsUnreadable(): void
    {
        $this->queueJson(200, ['context' => 'verified', 'status' => 'new']);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(RedeemStatus::Unreadable, $result->status);
    }

    public function testTheStatusesAreTheWordsTheCloudWrites(): void
    {
        $this->assertSame(
            ['success', 'expired', 'replayed', 'unconfirmed', 'unreadable'],
            array_map(
                static fn (RedeemStatus $status): string => $status->value,
                RedeemStatus::cases()
            )
        );
    }

    public function testRedeemReadsTheHumanConfidenceValue(): void
    {
        $answers = self::redeemAnswers();
        $this->queue(200, $answers['success with a Value'][2]);
        $high = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
        $this->assertSame(HumanConfidence::High, $high->humanConfidence);
        $this->assertNull($high->humanConfidenceNullReason);

        $this->queue(200, $answers['success with Absent and obsolete names'][2]);
        $absent = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
        $this->assertSame(HumanConfidence::Absent, $absent->humanConfidence);

        $this->queue(200, $answers['success with factors and a null reason'][2]);
        $withheld = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
        $this->assertNull($withheld->humanConfidence);
        $this->assertSame(
            self::NULL_REASON,
            $withheld->humanConfidenceNullReason
        );

        $this->queue(200, $answers['expired'][2]);
        $expired = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
        $this->assertNull($expired->humanConfidence);
        $this->assertNull($expired->humanConfidenceNullReason);
    }

    public function testEachHumanConfidenceValueIsRead(): void
    {
        foreach (['High', 'Medium', 'Low', 'Absent'] as $word) {
            $this->queueJson(200, [
                'signature' => 'verified',
                'context' => 'verified',
                'humanConfidence' => $word,
                'status' => 'success',
            ]);
            $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
            $this->assertSame(
                HumanConfidence::from($word),
                $result->humanConfidence
            );
        }
    }

    public function testAHumanConfidenceWordIsReadInAnyCaseAndAnUnknownOneIsAbsent(): void
    {
        $this->assertSame(HumanConfidence::Low, HumanConfidence::fromCloud('low'));
        $this->assertSame(HumanConfidence::High, HumanConfidence::fromCloud('HIGH'));
        $this->assertSame(
            HumanConfidence::Absent,
            HumanConfidence::fromCloud('Unknown')
        );
        $this->assertSame(HumanConfidence::Absent, HumanConfidence::fromCloud(''));
        $this->assertNull(HumanConfidence::fromCloud(null));
    }

    public function testRedeemReadsAnUnknownHumanConfidenceWordAsAbsent(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'verified',
            'humanConfidence' => 'VeryHigh',
            'status' => 'success',
        ]);
        $unknown = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(HumanConfidence::Absent, $unknown->humanConfidence);
        $this->assertSame('VeryHigh', $unknown->rawHumanConfidence);
        $this->assertNull($unknown->humanConfidenceNullReason);

        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'verified',
            'humanConfidence' => 3,
            'status' => 'success',
        ]);
        $notAString = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(HumanConfidence::Absent, $notAString->humanConfidence);
        $this->assertNull($notAString->rawHumanConfidence);
    }

    /**
     * The message where an answer holds neither `humanConfidence` nor
     * `humanConfidenceNullReason` is the specification's, character for
     * character.
     */
    public function testTheNotReturnedMessageIsTheSpecificationsWording(): void
    {
        $this->assertSame(self::NOT_RETURNED, HumanConfidence::NOT_RETURNED);
    }

    public function testRedeemReadsAMissingHumanConfidenceAsNotSent(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'verified',
            'humanConfidenceNullReason' => self::NULL_REASON,
            'status' => 'success',
        ]);
        $withheld = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
        $this->assertNull($withheld->humanConfidence);
        $this->assertNull($withheld->rawHumanConfidence);
        $this->assertSame(
            self::NULL_REASON,
            $withheld->humanConfidenceNullReason
        );

        $this->queue(
            200,
            '{"signature":"verified","context":"verified",'
                . '"humanConfidence":null,"status":"success"}'
        );
        $null = $this->client()->redeem($this->someId(), 'SEALED', 'a-transaction');
        $this->assertNull($null->humanConfidence);
        $this->assertNull($null->rawHumanConfidence);
        $this->assertSame(
            self::NOT_RETURNED,
            $null->humanConfidenceNullReason
        );
    }

    /**
     * The reason leaves out what the call sent and the License Key, and
     * everything else in the answer stays as it came.
     */
    public function testTheHumanConfidenceNullReasonLeavesOutWhatWasSent(): void
    {
        $sealed = 'made-up/sealed+result';
        $transaction = 'made-up-transaction';
        $body = static fn (string $reason): string => '{ "status":"success", "context":"verified",'
            . ' "other":"' . $transaction . ' made-up\/sealed+result", "humanConfidence":null,'
            . ' "humanConfidenceNullReason" : "' . $reason . '"}';
        $came = $body('No made-up\/sealed+result, ' . $transaction . ', or ' . self::LICENCE . '.');
        $shown = $body('No (hidden), (hidden), or (hidden).');
        $this->queue(200, $came);
        $result = $this->client()->redeem($this->someId(), $sealed, $transaction);
        $this->assertSame('No (hidden), (hidden), or (hidden).', $result->humanConfidenceNullReason);
        $this->assertSame($shown, $result->raw);

        $this->queue(503, $came);
        $this->assertSame($shown, $this->client()->redeem($this->someId(), $sealed, $transaction)->raw);
    }

    public function testRedeemKeepsTheHumanConfidenceWordAsSent(): void
    {
        $this->queueJson(200, [
            'signature' => 'verified',
            'context' => 'verified',
            'humanConfidence' => 'medium',
            'status' => 'success',
        ]);
        $result = $this->client()->redeem($this->someId(), 'SEALED', 'C');
        $this->assertSame(HumanConfidence::Medium, $result->humanConfidence);
        $this->assertSame('medium', $result->rawHumanConfidence);
    }

    public function testRedeemToArrayLeavesOutStatusAndHumanConfidence(): void
    {
        $answers = self::redeemAnswers();
        $this->queue(200, $answers['success with a Value'][2]);
        $array = $this->client()->redeem($this->someId(), 'SEALED', 'C')
            ->toArray();
        $this->assertArrayNotHasKey('status', $array);
        $this->assertArrayNotHasKey('humanConfidence', $array);
        $this->assertArrayNotHasKey('obsolete', $array);
    }

    public function testRedeemByPositionRaisesNoDeprecation(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        $messages = self::deprecations(
            fn () => $this->client()->redeem($this->someId(), 'SEALED', 'T')
        );
        $this->assertSame([], $messages);
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame('SEALED', $form['sealedResult']);
        $this->assertSame('T', $form['transaction']);
    }

    public function testRedeemByTheCurrentNames(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        $messages = self::deprecations(
            fn () => $this->client()->redeem(
                fodId: $this->someId(),
                sealedResult: 'SEALED',
                transaction: 'T'
            )
        );
        $this->assertSame([], $messages);
        parse_str($this->lastRequest()['body'], $form);
        // Both names go with the same values, so a service that reads
        // only the older names still redeems.
        $this->assertSame('SEALED', $form['sealedResult']);
        $this->assertSame('SEALED', $form['result']);
        $this->assertSame('T', $form['transaction']);
        $this->assertSame('T', $form['challenge']);
    }

    public function testRedeemNeedsNoTransaction(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        $this->client()->redeem($this->someId(), 'SEALED');
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame('', $form['transaction']);
        $this->assertSame('', $form['challenge']);
    }

    public function testRedeemByTheObsoleteNamesStillWorksAndIsDeprecated(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        $result = null;
        $messages = self::deprecations(
            function () use (&$result): void {
                $result = $this->client()->redeem(
                    fodId: $this->someId(),
                    result: 'SEALED',
                    challenge: 'T'
                );
            }
        );
        $this->assertSame([
            'The result parameter of DidClient::redeem() is obsolete. '
                . 'Use sealedResult.',
            'The challenge parameter of DidClient::redeem() is obsolete. '
                . 'Use transaction.',
        ], $messages);
        $this->assertSame(RedeemStatus::Replayed, $result->status);
        parse_str($this->lastRequest()['body'], $form);
        // Whichever names the caller used, the cloud gets both.
        // Both names go with the same values, so a service that reads
        // only the older names still redeems.
        $this->assertSame('SEALED', $form['sealedResult']);
        $this->assertSame('SEALED', $form['result']);
        $this->assertSame('T', $form['transaction']);
        $this->assertSame('T', $form['challenge']);
    }

    public function testRedeemPrefersTheCurrentNamesWhenBothArePassed(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        $messages = self::deprecations(
            fn () => $this->client()->redeem(
                fodId: $this->someId(),
                sealedResult: 'CURRENT',
                transaction: 'NEW',
                result: 'OLD',
                challenge: 'OLDER'
            )
        );
        $this->assertCount(2, $messages);
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame('CURRENT', $form['sealedResult']);
        $this->assertSame('CURRENT', $form['result']);
        $this->assertSame('NEW', $form['transaction']);
        $this->assertSame('NEW', $form['challenge']);
    }

    public function testAnEmptySealedResultGivesWayToTheObsoleteOne(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        $messages = self::deprecations(
            fn () => $this->client()->redeem(
                fodId: $this->someId(),
                sealedResult: '',
                transaction: 'T',
                result: 'OLD'
            )
        );
        $this->assertCount(1, $messages);
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame('OLD', $form['sealedResult']);
        $this->assertSame('OLD', $form['result']);
    }

    public function testAGivenTransactionIsSentExactlyAsGiven(): void
    {
        // https://github.com/51Degrees/specifications/blob/main/did-specification/package-surface.md#a-sealed-creator-context-result
        $cases = [
            'empty beside an obsolete challenge' => ['', 'other', ''],
            'value beside an obsolete challenge' => ['T', 'other', 'T'],
            'white space beside an obsolete challenge' => [' ', 'other', ' '],
            'not given, obsolete challenge' => [null, 'other', 'other'],
            'not given, empty obsolete challenge' => [null, '', ''],
            'empty, no challenge' => ['', null, ''],
            'not given, no challenge' => [null, null, ''],
        ];
        foreach ($cases as $name => [$transaction, $challenge, $sent]) {
            $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
            $arguments = ['fodId' => $this->someId(), 'sealedResult' => 'SEALED'];
            if ($transaction !== null) {
                $arguments['transaction'] = $transaction;
            }
            if ($challenge !== null) {
                $arguments['challenge'] = $challenge;
            }
            self::deprecations(
                fn () => $this->client()->redeem(...$arguments)
            );
            parse_str($this->lastRequest()['body'], $form);
            $this->assertSame($sent, $form['transaction'], $name);
            $this->assertSame($sent, $form['challenge'], $name);
        }
    }

    public function testAnExplicitNullTransactionCountsAsNotGiven(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        $this->client()->redeem($this->someId(), 'SEALED', null);
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame('', $form['transaction']);
        $this->assertSame('', $form['challenge']);
    }

    public function testAnEmptyObsoleteNameLeavesTheCurrentOne(): void
    {
        $this->queueJson(200, ['context' => 'replayed', 'status' => 'replayed']);
        self::deprecations(
            fn () => $this->client()->redeem(
                fodId: $this->someId(),
                sealedResult: 'CURRENT',
                transaction: 'NEW',
                result: '',
                challenge: ''
            )
        );
        parse_str($this->lastRequest()['body'], $form);
        $this->assertSame('CURRENT', $form['sealedResult']);
        $this->assertSame('NEW', $form['transaction']);
    }

    public function testRedeemWithoutASealedResultIsRefusedBeforeAnyRequest(): void
    {
        try {
            $this->client()->redeem($this->someId());
            $this->fail('The redeem was accepted.');
        } catch (ArgumentCountError $error) {
            $this->assertStringContainsString(
                'sealedResult',
                $error->getMessage()
            );
        }
        $this->assertCount(0, $this->requests);
    }

    public function testTheObsoleteContextOutcomesKeepTheirValues(): void
    {
        $this->assertSame('expired', ContextOutcome::Expired->value);
        $this->assertSame('replayed', ContextOutcome::Replayed->value);
        $this->assertSame('unreadable', ContextOutcome::Unreadable->value);
        $this->assertSame('unconfirmed', ContextOutcome::Unconfirmed->value);
    }

    public function testVerifyReadsANewAnswerAsBefore(): void
    {
        $this->queueJson(200, [
            'valid' => true,
            'humanConfidenceNullReason' => self::NULL_REASON,
        ]);
        $this->assertTrue($this->client()->verify($this->someId()));
        $this->queueJson(200, ['valid' => true, 'humanConfidence' => 'Low']);
        $this->assertTrue($this->client()->verify($this->someId()));
        $this->queueJson(400, ['valid' => false]);
        $this->assertFalse($this->client()->verify($this->someId()));
    }

    public function testVerifySendsNoLicenceKey(): void
    {
        $this->queueJson(200, ['valid' => true]);
        $this->client()->verify($this->someId());
        foreach ($this->lastRequest()['headers'] as $header) {
            $this->assertStringNotContainsString(self::LICENCE, $header);
        }
    }

    public function testVerifyDetailedReadsTheHumanConfidenceValue(): void
    {
        $body = json_encode(['valid' => true, 'humanConfidence' => 'Medium']);
        $this->queue(200, $body);
        $fodId = $this->signedAt(self::at(self::T0), $this->keyA);
        $answer = $this->client()->verifyDetailed($fodId);
        $this->assertInstanceOf(VerifyResponse::class, $answer);
        $this->assertTrue($answer->valid);
        $this->assertSame(HumanConfidence::Medium, $answer->humanConfidence);
        $this->assertNull($answer->humanConfidenceNullReason);
        $this->assertSame(200, $answer->statusCode);
        $this->assertSame($body, $answer->raw);
        $request = $this->lastRequest();
        // The licence key travels in a header and never in the URL.
        $this->assertContains(
            'X-51D-License-Key: ' . self::LICENCE,
            $request['headers']
        );
        $this->assertStringNotContainsString(self::LICENCE, $request['url']);
        $this->assertSame(
            self::ENDPOINT . 'id/verify/' . self::RESOURCE
                . '?51did=' . $fodId->asBase64Url()
                . '&owid=' . $fodId->asBase64Url(),
            $request['url']
        );
    }

    public function testVerifyDetailedReadsTheNullReason(): void
    {
        $this->queueJson(200, [
            'valid' => true,
            'humanConfidenceNullReason' => self::NULL_REASON,
        ]);
        $answer = $this->client(null)->verifyDetailed($this->someId());
        $this->assertTrue($answer->valid);
        $this->assertNull($answer->humanConfidence);
        $this->assertSame(self::NULL_REASON, $answer->humanConfidenceNullReason);
        foreach ($this->lastRequest()['headers'] as $header) {
            $this->assertStringStartsNotWith('X-51D-License-Key', $header);
        }
    }

    public function testVerifyDetailedReadsAnUnknownHumanConfidenceWordAsAbsent(): void
    {
        $this->queueJson(200, ['valid' => true, 'humanConfidence' => 'Maybe']);
        $answer = $this->client()->verifyDetailed($this->someId());
        $this->assertTrue($answer->valid);
        $this->assertSame(HumanConfidence::Absent, $answer->humanConfidence);
        $this->assertSame('Maybe', $answer->rawHumanConfidence);
        $this->assertNull($answer->humanConfidenceNullReason);
    }

    public function testVerifyDetailedReadsAMissingHumanConfidenceAsNotSent(): void
    {
        $this->queueJson(200, [
            'valid' => true,
            'humanConfidenceNullReason' => self::NULL_REASON,
        ]);
        $withheld = $this->client()->verifyDetailed($this->someId());
        $this->assertNull($withheld->humanConfidence);
        $this->assertNull($withheld->rawHumanConfidence);
        $this->assertSame(
            self::NULL_REASON,
            $withheld->humanConfidenceNullReason
        );

        $this->queueJson(200, ['valid' => true]);
        $none = $this->client()->verifyDetailed($this->someId());
        $this->assertNull($none->humanConfidence);
        $this->assertNull($none->rawHumanConfidence);
        // A service from before the Value sends neither field, and the
        // client says so.
        $this->assertSame(
            self::NOT_RETURNED,
            $none->humanConfidenceNullReason
        );

        $this->queueJson(200, ['valid' => false]);
        $invalid = $this->client()->verifyDetailed($this->someId());
        $this->assertNull($invalid->humanConfidenceNullReason);

        $this->queueJson(200, ['valid' => true, 'humanConfidence' => 'High']);
        $high = $this->client()->verifyDetailed($this->someId());
        $this->assertSame(HumanConfidence::High, $high->humanConfidence);
        $this->assertSame('High', $high->rawHumanConfidence);
    }

    public function testVerifyDetailedReadsAnInvalidSignature(): void
    {
        $this->queueJson(400, ['valid' => false]);
        $answer = $this->client()->verifyDetailed($this->someId());
        $this->assertFalse($answer->valid);
        $this->assertNull($answer->humanConfidence);
        $this->assertSame(400, $answer->statusCode);
    }

    public function testOnlyA200VerifyCanBeValid(): void
    {
        $body = [
            'valid' => true,
            'humanConfidence' => 'High',
            'humanConfidenceNullReason' => self::NULL_REASON,
        ];
        // A 400 is invalid whatever its body says.
        $this->queueJson(400, $body);
        $this->assertFalse($this->client()->verify($this->someId()));
        $this->queueJson(400, $body);
        $answer = $this->client()->verifyDetailed($this->someId());
        $this->assertFalse($answer->valid);
        $this->assertNull($answer->humanConfidence);
        $this->assertNull($answer->rawHumanConfidence);
        $this->assertNull($answer->humanConfidenceNullReason);
        $this->assertSame(400, $answer->statusCode);
        // Any other status is an error whatever its body says.
        foreach ([201, 403, 500, 503] as $status) {
            foreach (['verify', 'verifyDetailed'] as $method) {
                $this->queueJson($status, $body);
                try {
                    $this->client()->{$method}($this->someId());
                    $this->fail("{$method} accepted a {$status}.");
                } catch (CloudException $exception) {
                    $this->assertStringContainsString(
                        (string) $status,
                        $exception->getMessage(),
                        "{$method} {$status}"
                    );
                }
            }
        }
    }

    public function testVerifyDetailedErrorsThrowAsVerifyDoes(): void
    {
        $this->queueJson(400, ['errors' => [self::NOT_A_51DID]]);
        try {
            $this->client()->verifyDetailed($this->someId());
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                self::NOT_A_51DID,
                $exception->getMessage()
            );
        }
        $this->queue(500, 'server error');
        $this->expectException(CloudException::class);
        $this->client()->verifyDetailed($this->someId());
    }

    // ----- Detailed offline verification -----

    // The five outcomes of verifySignatureDetailed, which say which of
    // the things verifySignature collapses into false actually happened.
    // The .NET, Java and Python packages report the same five.

    public function testDetailedVerifiedWithTheKeyInForce(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $this->assertSame(
            SignatureCheck::Verified,
            $this->client()->verifySignatureDetailed(
                $this->signedAt($inside, $this->keyB)
            )
        );
    }

    public function testDetailedInvalidWithTheWrongKey(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $this->assertSame(
            SignatureCheck::Invalid,
            $this->client()->verifySignatureDetailed(
                $this->signedAt($inside, $this->keyC)
            )
        );
    }

    public function testDetailedUnsupportedVersionForVersion2(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $fodId = $this->signedAt(
            $inside, $this->keyB, null, Version::Version2
        );
        $this->assertSame(
            SignatureCheck::UnsupportedVersion,
            $this->client()->verifySignatureDetailed($fodId)
        );
        // Refused before any key is fetched, as verifySignature is.
        $this->assertCount(0, $this->requests);
    }

    public function testDetailedInvalidLengthForShortPayload(): void
    {
        $this->queueJson(200, $this->schedule());
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        // A Reserved type header-only payload parses as a FodId but is
        // shorter than the base for a 32 byte match key.
        $payload = chr(0b1100_0001)
            . str_repeat("\x00", FodIdLayout::HEADER_LENGTH - 1);
        $fodId = $this->signedAt($inside, $this->keyB, $payload);
        $this->assertSame(
            SignatureCheck::InvalidLength,
            $this->client()->verifySignatureDetailed($fodId)
        );
        $this->assertCount(0, $this->requests);
    }

    public function testDetailedNoKeyForDateBeforeTheSchedule(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $before = self::shift(
            self::at(self::T0), -(self::tolerance() + 3600)
        );
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $client->verifySignatureDetailed(
                $this->signedAt($before, $this->keyA)
            )
        );
        $this->assertCount(1, $this->requests);
    }

    // A date nothing covers must never be reported as forged, because
    // the signature was not examined at all. This is the distinction
    // verifySignature cannot express, and the reason this method exists.
    public function testNoKeyForDateIsNotReportedAsInvalid(): void
    {
        $this->queueJson(200, $this->schedule());
        $client = $this->client();
        $client->publicKeys();
        $before = self::shift(
            self::at(self::T0), -(self::tolerance() + 3600)
        );
        $outcome = $client->verifySignatureDetailed(
            $this->signedAt($before, $this->keyA)
        );
        $this->assertNotSame(SignatureCheck::Invalid, $outcome);
        $this->assertSame(SignatureCheck::NoKeyForDate, $outcome);
        $this->assertCount(1, $this->requests);
    }

    // An endpoint that publishes no keys at all is the other way to have
    // no key for the date, and it is not a forgery either.
    public function testDetailedNoKeyForDateWhenNothingIsPublished(): void
    {
        $this->queueJson(200, []);
        $this->queueJson(200, []);
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        $this->assertSame(
            SignatureCheck::NoKeyForDate,
            $this->client()->verifySignatureDetailed(
                $this->signedAt($inside, $this->keyB)
            )
        );
    }

    // verifySignature is true for exactly the Verified outcome and false
    // for every other, so the two can never disagree.
    public function testVerifySignatureAgreesWithTheDetailedOutcome(): void
    {
        $inside = self::shift(self::at(self::T0), self::WEEK + 3600);
        foreach ([$this->keyB, $this->keyC] as $key) {
            // An answer for the first fetch, and one for the check a
            // failure makes once more on the second call.
            $this->responses = [];
            $this->queueJson(200, $this->schedule());
            $this->queueJson(200, $this->schedule());
            $client = $this->client();
            $fodId = $this->signedAt($inside, $key);
            $outcome = $client->verifySignatureDetailed($fodId);
            $this->assertSame(
                $outcome === SignatureCheck::Verified,
                $client->verifySignature($fodId)
            );
        }
    }

    // Every case is distinct, so a caller can tell them apart, and the
    // backing string is the cross language name of the outcome.
    public function testTheFiveOutcomesAreDistinct(): void
    {
        $cases = SignatureCheck::cases();
        $this->assertCount(5, $cases);
        $values = array_map(
            static fn (SignatureCheck $c): string => $c->value,
            $cases
        );
        $this->assertSame($values, array_unique($values));
        foreach ($cases as $case) {
            $this->assertSame($case->name, $case->value);
        }
    }

    /** What the client writes in place of a hidden value. */
    private const HIDDEN = '(hidden)';

    /** The last 4 characters of the licence. */
    private const LICENCE_END = 'NURL';

    public function testErrorMessagesHoldNoPartOfTheLicenceKey(): void
    {
        $this->queueJson(400, [
            'errors' => ['The license ' . self::LICENCE . ' is not valid.']
        ]);

        try {
            $this->client()->redeem($this->someId(), 'SEALED', '');
            $this->fail('The redeem was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString(
                self::LICENCE_END,
                $exception->getMessage()
            );
            $this->assertStringContainsString(
                self::HIDDEN,
                $exception->getMessage()
            );
        }
    }

    public function testServerErrorMessagesHoldNoPartOfTheLicenceKey(): void
    {
        $this->queue(500, 'Failed for ' . self::LICENCE);

        try {
            $this->client()->redeem($this->someId(), 'SEALED', '');
            $this->fail('The redeem was accepted.');
        } catch (CloudException $exception) {
            $this->assertStringNotContainsString(
                self::LICENCE_END,
                $exception->getMessage()
            );
            $this->assertStringContainsString(
                self::HIDDEN,
                $exception->getMessage()
            );
        }
    }

    /**
     * The key as written, in lower case, and escaped for a URL and by JSON,
     * and each key of two joined in the setting.
     */
    public function testErrorMessagesHaveNoFormOfTheLicenseKey(): void
    {
        $client = $this->client('SECRET+KEY1,OTHER+KEY2');
        foreach ([400, 500] as $status) {
            foreach (['SECRET+KEY1', 'other+key2', 'SECRET%2BKEY1', 'other%2bkey2', 'SECRET\u002BKEY1'] as $form) {
                foreach (['{"errors":["Refused ' . $form . '."]}', 'Refused ' . $form . '.'] as $body) {
                    foreach ([
                        fn () => $client->redeem($this->someId(), 'SEALED', ''),
                        fn () => $client->verifyDetailed($this->someId()),
                    ] as $call) {
                        $this->queue($status, $body);
                        try {
                            $call();
                            $this->fail("A {$status} gave a result.");
                        } catch (InvalidArgumentException | CloudException $e) {
                            $text = $e->getMessage() . ($e instanceof CloudException ? $e->getBody() : '');
                            $this->assertStringContainsString('Refused (hidden).', $text);
                            $this->assertDoesNotMatchRegularExpression('/key[12]/i', $text);
                        }
                    }
                }
            }
        }
    }

    public function testTransportFailureMessagesHoldNoPartOfTheLicenceKey(): void
    {
        $transport = function (): array {
            throw new RuntimeException(
                'Could not send the license ' . self::LICENCE . '.'
            );
        };
        $client = new DidClient(
            self::RESOURCE,
            self::LICENCE,
            self::ENDPOINT,
            $transport,
            fn (): int => $this->now
        );

        try {
            $client->redeem($this->someId(), 'SEALED', '');
            $this->fail('The redeem was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString(
                self::LICENCE_END,
                $exception->getMessage()
            );
            $this->assertStringContainsString(
                self::HIDDEN,
                $exception->getMessage()
            );
            $this->assertNull($exception->getPrevious());
        }
    }

    // ----- No part of a secret in an error -----

    /**
     * A licence key, sealed result and transaction long enough that any 4
     * characters of one are found nowhere in the client's own message text
     * or in each other. The sealed result and transaction hold `+`, `/` and
     * `=`, which URL encoding and JSON write differently.
     */
    private const SECRET_LICENCE = 'QZ7XK2JW9VQ4PX8ZJK3WMQ6T';
    private const SECRET_SEALED = 'sx9q+z4jk/7wvq2xz8kj=w5qv3zx';
    private const SECRET_TRANSACTION = 'tq8vz3+xj6/kw9qz2vxj7k=Y';

    /** The statuses the stand-in cloud answers with. */
    private const ERROR_STATUSES = [400, 401, 404, 500];

    /**
     * Bodies a stand-in cloud answers with that repeat each value given, in
     * the `errors` list and in the body: whole, URL encoded both ways and,
     * in the JSON body, JSON escaped. The text body puts the values across
     * the point where a long body is cut short in a message.
     *
     * @param string[] $values
     * @return array<string, string>
     */
    private static function echoingBodies(array $values): array
    {
        $errors = [];
        $detail = [];
        foreach ($values as $value) {
            $errors[] = "Invalid license key(s) supplied: '{$value}'";
            $errors[] = 'Encoded ' . rawurlencode($value) . ' and '
                . urlencode($value);
            $detail[] = $value;
        }
        $text = str_repeat('.', 190);
        foreach ($values as $value) {
            $text .= ' ' . $value . ' ' . rawurlencode($value) . ' '
                . urlencode($value);
        }
        return [
            'json' => json_encode([
                'errors' => $errors,
                'detail' => implode(' ', $detail),
            ]),
            'text' => $text,
        ];
    }

    /**
     * Asserts that no run of 4 characters from any of the values is in the
     * text.
     *
     * @param string[] $values
     */
    private function assertNoPartOf(
        array $values,
        string $text,
        string $case
    ): void {
        foreach ($values as $value) {
            for ($at = 0; $at + 4 <= strlen($value); $at++) {
                $part = substr($value, $at, 4);
                $this->assertStringNotContainsString(
                    $part,
                    $text,
                    "{$case} holds '{$part}'."
                );
            }
        }
    }

    /**
     * Runs the call against a stand-in cloud answering each error status
     * with each echoing body, and asserts that the exception's message, the
     * message of any exception it wraps, the body it carries, and every PHP
     * error the client raises hold no part of the values.
     *
     * @param string[] $values
     */
    private function assertNoPartInAnyError(
        string $name,
        callable $call,
        array $values
    ): void {
        foreach (self::ERROR_STATUSES as $status) {
            foreach (self::echoingBodies($values) as $kind => $body) {
                $case = "{$name} {$status} {$kind}";
                $this->responses = [];
                for ($i = 0; $i < 4; $i++) {
                    $this->queue($status, $body);
                }
                $raised = [];
                set_error_handler(
                    static function (int $level, string $message) use (&$raised): bool {
                        $raised[] = $message;
                        return true;
                    }
                );
                $thrown = null;
                try {
                    $call($this->client(self::SECRET_LICENCE));
                } catch (Throwable $exception) {
                    $thrown = $exception;
                } finally {
                    restore_error_handler();
                }
                $this->assertNotNull($thrown, "{$case} threw nothing.");
                $texts = $raised;
                for ($e = $thrown; $e !== null; $e = $e->getPrevious()) {
                    $texts[] = $e->getMessage();
                    if ($e instanceof CloudException) {
                        $texts[] = $e->getBody();
                    }
                }
                $this->assertNoPartOf($values, implode("\n", $texts), $case);
            }
        }
    }

    public function testNoErrorFromRedeemHoldsAnyPartOfTheLicenceKeySealedResultOrTransaction(): void
    {
        $values = [
            self::SECRET_LICENCE,
            self::SECRET_SEALED,
            self::SECRET_TRANSACTION,
        ];
        $this->assertNoPartInAnyError(
            'redeem',
            fn (DidClient $client) => $client->redeem(
                $this->someId(),
                self::SECRET_SEALED,
                self::SECRET_TRANSACTION
            ),
            $values
        );
        $this->assertNoPartInAnyError(
            'redeem by the obsolete names',
            fn (DidClient $client) => $client->redeem(
                $this->someId(),
                result: self::SECRET_SEALED,
                challenge: self::SECRET_TRANSACTION
            ),
            $values
        );
    }

    public function testNoErrorFromVerifyOrTheKeyListHoldsAnyPartOfTheLicenceKey(): void
    {
        $values = [self::SECRET_LICENCE];
        $this->assertNoPartInAnyError(
            'verify',
            fn (DidClient $client) => $client->verify($this->someId()),
            $values
        );
        $this->assertNoPartInAnyError(
            'verifyDetailed',
            fn (DidClient $client) => $client->verifyDetailed($this->someId()),
            $values
        );
        $this->assertNoPartInAnyError(
            'publicKeys',
            fn (DidClient $client) => $client->publicKeys(),
            $values
        );
    }

    public function testATransportFailureHoldsNoPartOfTheSealedResultOrTransaction(): void
    {
        $values = [
            self::SECRET_LICENCE,
            self::SECRET_SEALED,
            self::SECRET_TRANSACTION,
        ];
        $client = new DidClient(
            self::RESOURCE,
            self::SECRET_LICENCE,
            self::ENDPOINT,
            static function (
                string $method,
                string $url,
                array $headers,
                string $body
            ): array {
                parse_str($body, $form);
                throw new RuntimeException(
                    'Could not send license=' . $form['license']
                    . ' sealedResult=' . rawurlencode($form['sealedResult'])
                    . ' transaction=' . json_encode($form['transaction'])
                );
            },
            fn (): int => $this->now
        );
        try {
            $client->redeem(
                $this->someId(),
                self::SECRET_SEALED,
                self::SECRET_TRANSACTION
            );
            $this->fail('The redeem was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertNoPartOf(
                $values,
                $exception->getMessage(),
                'transport failure'
            );
            $this->assertStringContainsString(
                self::HIDDEN,
                $exception->getMessage()
            );
        }
    }
}
