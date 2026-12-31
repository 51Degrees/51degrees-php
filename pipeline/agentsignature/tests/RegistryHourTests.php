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
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\tests\classes\ElapsedTime;
use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/classes/ElapsedTime.php';

/**
 * Reading each registry of agent cards again after an hour. The time stands
 * still but where a test moves it or a request is waited on.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-card-registries.md
 */
class RegistryHourTests extends TestCase
{
    private const ONE = 'https://one.example/list';
    private const TWO = 'https://two.example/list';
    private const A = 'https://a.example/card';
    private const B = 'https://b.example/card';
    private const OTHER_KEYS = 'https://other.example/keys';

    private FakeHttpClient $client;
    private AgentSignatureElement $element;
    private Pipeline $pipeline;

    protected function setUp(): void
    {
        ElapsedTime::stop();
        $this->client = Harness::answering();
    }

    protected function tearDown(): void
    {
        ElapsedTime::start();
    }

    public function testARegistryIsReadAgainByTheFirstSignatureAfterAnHour(): void
    {
        $this->lists(self::ONE, self::B, self::A);
        $this->card(self::A, 'a');
        $this->card(self::B, 'b', self::OTHER_KEYS);
        $this->read(self::ONE);
        $once = [self::ONE, self::B, self::A];

        $this->assertSame('a', $this->cardName());
        self::minutes(59);
        $this->assertSame('a', $this->cardName());
        $this->assertSame($once, $this->started());
        self::minutes(121);
        $this->assertSame($once, $this->started());
        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame('a', $this->cardName());
        }
        $this->assertSame(array_merge($once, $once), $this->started());
    }

    public function testARegistryThatCannotBeFetchedIsTriedAgainAfterAnHour(): void
    {
        $this->read(self::ONE);
        $this->client->needsMsOf = [self::ONE => 200];

        $this->assertNull($this->cardName());
        ElapsedTime::advance(60 * 60 - 0.2);
        // The hour is from the end of the fetch, which took 0.2 s.
        $this->assertNull($this->cardName());
        $this->assertSame([self::ONE], $this->started());
        ElapsedTime::advance(0.2);
        $this->assertNull($this->cardName());
        $this->assertSame([self::ONE, self::ONE], $this->started());
    }

    public function testEachRegistryHasAnHourOfItsOwn(): void
    {
        $this->lists(self::ONE, self::B);
        $this->card(self::B, 'b', self::OTHER_KEYS);
        $this->read(self::ONE, self::TWO);
        $this->client->heldUrls = [self::TWO];

        $this->assertNull($this->cardName());
        self::minutes(30);
        // The second is fetched by this request, half an hour later.
        $this->client->heldUrls = [];
        $this->assertNull($this->cardName());
        self::minutes(30);
        $this->assertNull($this->cardName());

        $this->assertCount(2, array_keys($this->started(), self::ONE, true));
        $this->assertCount(1, array_keys($this->started(), self::TWO, true));
    }

    public function testARegistryThatIsGivenTwiceIsReadOnce(): void
    {
        $this->read(self::ONE, self::TWO, self::ONE);

        $this->assertNull($this->cardName());
        $this->assertSame([self::ONE, self::TWO], $this->started());
    }

    /**
     * @dataProvider signatures
     *
     * @param array<string, string> $options
     */
    #[DataProvider('signatures')]
    public function testASignatureThatACardCouldMatchStartsARead(array $options, bool $starts, string $reason): void
    {
        $this->lists(self::ONE, self::A);
        $this->card(self::A, 'a');
        $this->read(self::ONE);
        $this->assertSame('a', $this->cardName());
        self::minutes(60);

        $this->assertSame($reason, Harness::reason(Harness::process($this->pipeline, Harness::signed($options))));
        // A request that looks for no card carries no read on.
        $this->assertSame([self::ONE, self::A], $this->started());
        $reads = (function (): bool {
            return $this->registries[0]->isReading();
        })->call($this->element);
        $this->assertSame($starts, $reads);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, string}>
     */
    public static function signatures(): array
    {
        return [
            'a directory' => [['coverAuthority' => false], true, 'UnboundSignature'],
            'a jwks_uri' => [['coverAuthority' => false, 'signatureAgent' => self::OTHER_KEYS, 'agentParameters' => ';type=jwks_uri'], true, 'UnboundSignature'],
            'a cimd card' => [['coverAuthority' => false, 'signatureAgent' => self::A, 'agentParameters' => ';type=cimd'], false, 'UnboundSignature'],
            'an inline directory' => [['signatureAgent' => 'data:application/http-message-signatures-directory+json;base64,e30='], false, 'InlineDirectory'],
            'one that has expired' => [['expires' => (string) (RequestSigner::CREATED + 1)], false, 'Expired'],
        ];
    }

    public function testTheCardOfTheReadBeforeIsUsedUntilTheNewOneIsRead(): void
    {
        $this->lists(self::ONE, self::B, self::A);
        $this->card(self::A, 'old');
        $this->client->needsMsOf = [self::B => 200];
        $this->read(self::ONE);
        $this->assertSame('old', $this->cardName());
        // The card was fetched 0.2 s after the registry.
        ElapsedTime::advance(60 * 60 - 0.2);
        $this->card(self::A, 'new');
        $this->client->needsMsOf = [];
        $this->client->needsWaitsOf = [self::ONE => 1000000];

        // This request waits on the new read, and that has no card yet.
        $this->setWaitBudget(0);
        $this->assertSame('old', $this->cardName());
        ElapsedTime::advance(0.2);
        $this->assertNull($this->cardName());
        $this->client->needsWaitsOf = [];
        $this->setWaitBudget(350);
        $this->assertSame('new', $this->cardName());
    }

    /**
     * @dataProvider changes
     */
    #[DataProvider('changes')]
    public function testACardThatIsGoneIsUsedUntilTheReadEnds(callable $change): void
    {
        $this->lists(self::ONE, self::B, self::A);
        $this->card(self::A, 'a');
        $this->client->needsMsOf = [self::B => 340];
        $this->read(self::ONE);
        $this->assertSame('a', $this->cardName());
        ElapsedTime::advance(60 * 60 - 0.34);
        $change($this);

        $this->assertNull($this->cardName());
        $started = $this->started();
        self::minutes(59);
        $this->assertNull($this->cardName());
        $this->assertSame($started, $this->started());
    }

    /**
     * @return array<string, array{callable}>
     */
    public static function changes(): array
    {
        return [
            'no longer listed' => [static fn (self $test) => $test->lists(self::ONE, 'https://c.example/card')],
            'not to be fetched' => [static fn (self $test) => $test->client->addStatus(self::A, 404)],
            'of a registry that cannot be fetched' => [static fn (self $test) => $test->client->addStatus(self::ONE, 404)],
        ];
    }

    public function testACardIsNotUsedAfterItsHourThoughItsReadGoesOn(): void
    {
        $this->lists(self::ONE, self::A, self::B);
        $this->card(self::A, 'a');
        $this->read(self::ONE);
        $this->assertSame('a', $this->cardName());
        self::minutes(59);
        $this->assertSame('a', $this->cardName());
        $this->assertNotContains(self::B, $this->started());

        self::minutes(1);
        // The read goes on to its end, and only then can another start.
        $this->assertNull($this->cardName());
        $this->assertSame([self::ONE, self::A, self::B], $this->started());
        $this->assertSame('a', $this->cardName());
        $this->assertSame([self::ONE, self::A, self::B, self::ONE, self::A], $this->started());
    }

    public function testTheFirstRegistryThatHasACardIsUsed(): void
    {
        $this->lists(self::ONE, self::A);
        $this->lists(self::TWO, self::B);
        $this->card(self::A, 'one');
        $this->card(self::B, 'two');
        $this->client->addStatus(self::A, 500);
        $this->read(self::ONE, self::TWO);
        $this->assertSame('two', $this->cardName());

        self::minutes(60);
        $this->card(self::A, 'one');
        $this->assertSame('one', $this->cardName());
    }

    public function testTheNextRegistryIsUsedWhereTheFirstHasNoCardInTime(): void
    {
        $this->lists(self::ONE, self::B, self::A);
        $this->lists(self::TWO, self::A);
        $this->card(self::A, 'a');
        $this->read(self::ONE, self::TWO);
        // The first card of the first registry never answers.
        $this->client->heldUrls = [self::B];
        $names = [];
        for ($i = 0; $i < 20; ++$i) {
            $names[] = $this->cardName();
        }

        $this->assertNull($names[0]);
        $this->assertSame('a', $names[19]);
        $this->assertNotContains(self::TWO, $this->started());
    }

    /**
     * A client of a site's own can give a response that can't be read.
     */
    public function testAResponseThatCannotBeReadHasAWarningAndIsTriedAgainAfterAnHour(): void
    {
        $response = new HttpResponse(200, [], '', self::ONE);
        unset($response->error);
        $this->client->add(self::ONE, $response);
        $this->client->add(self::A, $response);
        $this->lists(self::TWO, self::A, self::B);
        $this->card(self::B, 'b');
        $this->read(self::ONE, self::TWO);
        $logger = new class('debug') extends Logger {
            /** @var array<string> */
            public array $warnings = [];

            public function logInternal(array $log): void
            {
                if ($log['level'] === 'warning') {
                    $this->warnings[] = $log['message'];
                }
            }
        };
        $this->pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element], $logger);

        for ($i = 0; $i < 2; ++$i) {
            $this->assertSame('b', $this->cardName());
            // The third is the count of the cards that were not read.
            $this->assertCount(3, $logger->warnings);
            $this->assertStringContainsString("registry at '" . self::ONE . "' could not be read because", $logger->warnings[0]);
            $this->assertStringContainsString("card at '" . self::A . "' could not be read because", $logger->warnings[1]);
        }
        self::minutes(60);
        $this->assertSame('b', $this->cardName());
        $this->assertCount(2, array_filter($logger->warnings, static fn (string $m): bool => strpos($m, "registry at '" . self::ONE) !== false));
    }

    /**
     * Sets up the element over these registries.
     */
    private function read(string ...$registries): void
    {
        $this->element = Harness::element($this->client, [
            'Registry' => $registries, 'Clock' => static fn (): float => Harness::NOW,
            'CacheLifetime' => 7 * 24 * 60 * 60 * 1000,
        ]);
        $this->pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element]);
    }

    /**
     * The name of the card a verified request is given, or null.
     */
    private function cardName(): ?string
    {
        $data = Harness::process($this->pipeline, Harness::signed())->get('agent-signature');
        $this->assertSame('Verified', $data->get('AgentSignature')->value);
        $name = $data->get('AgentSignatureName');

        return $name->hasValue ? $name->value : null;
    }

    private function setWaitBudget(int $milliseconds): void
    {
        (function () use ($milliseconds): void {
            $this->waitBudgetMs = $milliseconds;
        })->call($this->element);
    }

    private function lists(string $registry, string ...$cards): void
    {
        $this->client->add($registry, new HttpResponse(200, ['content-type' => ['text/plain']], implode("\n", array_merge($cards, $cards)), $registry));
    }

    private function card(string $url, string $name, string $keys = RequestSigner::DIRECTORY_URL): void
    {
        $this->client->addDirectory($url, (string) json_encode(['client_id' => $url, 'client_name' => $name, 'jwks_uri' => $keys]), 'application/json');
    }

    /**
     * What was fetched but the keys.
     *
     * @return array<string>
     */
    private function started(): array
    {
        return array_values(array_diff($this->client->started, [RequestSigner::DIRECTORY_URL]));
    }

    private static function minutes(int $minutes): void
    {
        ElapsedTime::advance($minutes * 60);
    }
}
