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
use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpResponse;
use fiftyone\pipeline\agentsignature\Http\HttpTransfer;
use fiftyone\pipeline\agentsignature\Keys\AddressCheck;
use fiftyone\pipeline\agentsignature\Keys\AgentCard;
use fiftyone\pipeline\agentsignature\Keys\CardRegistry;
use fiftyone\pipeline\agentsignature\Keys\DirectoryFetcher;
use fiftyone\pipeline\agentsignature\Keys\JsonWebKey;
use fiftyone\pipeline\agentsignature\Messages;
use fiftyone\pipeline\agentsignature\Parsing\SignatureAgentEntry;
use fiftyone\pipeline\agentsignature\tests\classes\ArrayCache;
use fiftyone\pipeline\agentsignature\tests\classes\ElapsedTime;
use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\Logger;
use fiftyone\pipeline\core\Pipeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/classes/ElapsedTime.php';

/**
 * Fetching, checking and caching key directories.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
class DirectoryTests extends TestCase
{
    private const REGISTRY = 'https://registry.example/list';
    private const LISTED = 'https://listed.example/card';

    private float $now = Harness::NOW;

    protected function tearDown(): void
    {
        ElapsedTime::start();
    }

    public function testManyRequestsForOneAgentMakeOneFetch(): void
    {
        $client = Harness::answering();
        $element = $this->element($client);
        $pipeline = self::pipeline($element);

        for ($i = 0; $i < 20; ++$i) {
            $this->assertSame('Verified', Harness::status(Harness::process($pipeline, Harness::signed())));
        }

        $this->assertSame(1, $element->fetchCount());
        $this->assertCount(1, $client->started);
    }

    public function testAFetchLeftByATimeoutIsFoundByALaterRequest(): void
    {
        $client = Harness::answering();
        $client->held = true;
        $element = $this->element($client, ['WaitBudget' => 50]);
        $pipeline = self::pipeline($element);

        $first = Harness::process($pipeline, Harness::signed());
        $client->held = false;
        $second = Harness::process($pipeline, Harness::signed());

        $this->assertSame('Timeout', Harness::status($first));
        $this->assertSame('Verified', Harness::status($second));
        $this->assertSame(1, $element->fetchCount());
    }

    public function testTheTimeStartingAFetchTakesCountsAgainstTheWaitBudget(): void
    {
        ElapsedTime::stop();
        $client = Harness::answering();
        $client->held = true;
        $client->startMs = 800;
        $element = $this->element($client, ['WaitBudget' => 600, 'FetchTimeout' => 5000]);
        $pipeline = self::pipeline($element);

        $started = ElapsedTime::hrtime(true);
        $flowData = Harness::process($pipeline, Harness::signed());
        $milliseconds = (ElapsedTime::hrtime(true) - $started) / 1000000;

        // The start's 0.8 s counts against the 0.6 s budget, so the request
        // ends with the start, and not after the 1.4 s the two make.
        $this->assertSame(['Timeout', 'DirectoryPending'], [Harness::status($flowData), Harness::reason($flowData)]);
        $this->assertSame(800, $milliseconds);
    }

    public function testARegistryStillBeingReadChangesNoSignatureStatus(): void
    {
        ElapsedTime::stop();
        // The first of two signatures names an agent whose directory lacks
        // its key, and the second an agent whose directory verifies it. Each
        // directory takes 0.1 s, and the registry doesn't answer. Every
        // signature's directory is waited for before the card, so the
        // second signature verifies and the card gets the 0.05 s left of the
        // 0.25 s budget.
        $registry = 'https://registry.example/list';
        $client = (new FakeHttpClient())
            ->addDirectory('https://agent1.example/.well-known/http-message-signatures-directory', RequestSigner::directory())
            ->addDirectory('https://agent2.example/.well-known/http-message-signatures-directory', RequestSigner::directory());
        $client->heldUrls = [$registry];
        $client->needsMs = 100;
        $element = $this->element($client, ['WaitBudget' => 250, 'FetchTimeout' => 5000, 'Registry' => $registry]);
        $headers = [];
        foreach ([1, 2] as $i) {
            $signed = RequestSigner::sign([
                'label' => 'sig' . $i,
                'signatureAgent' => 'https://agent' . $i . '.example',
                'signatureAgentLabel' => 'agent' . $i,
                'keyId' => $i === 1 ? 'a-key-the-directory-lacks' : RequestSigner::ED25519_THUMBPRINT,
            ]);
            foreach (['Signature' => 'signature', 'Signature-Input' => 'input', 'Signature-Agent' => 'agent'] as $name => $part) {
                $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $signed[$part] : (string) $signed[$part];
            }
        }

        $started = ElapsedTime::hrtime(true);
        $flowData = Harness::process(self::pipeline($element), $headers);
        $milliseconds = (ElapsedTime::hrtime(true) - $started) / 1000000;

        $this->assertSame(['Verified', 'Verified'], [Harness::status($flowData), Harness::reason($flowData)]);
        $this->assertFalse($flowData->get('agent-signature')->get('AgentSignatureName')->hasValue);
        $this->assertSame(250, $milliseconds);
    }

    public function testARequestWaitsOneBudgetAcrossItsSignatures(): void
    {
        ElapsedTime::stop();
        // The first of three signatures names an agent whose directory is
        // read and whose card waits on a registry that doesn't answer. The
        // other two name agents whose directories don't answer. The request
        // waits for the one 0.5 s budget in all.
        $registry = 'https://registry.example/list';
        $client = (new FakeHttpClient())
            ->addDirectory('https://agent1.example/.well-known/http-message-signatures-directory', RequestSigner::directory())
            ->add($registry, new HttpResponse(200, ['content-type' => ['text/plain']], "https://agent1.example/card.json\n", $registry));
        $client->heldUrls = [
            $registry,
            'https://agent2.example/.well-known/http-message-signatures-directory',
            'https://agent3.example/.well-known/http-message-signatures-directory',
        ];
        $element = $this->element($client, ['WaitBudget' => 500, 'FetchTimeout' => 5000, 'Registry' => $registry]);
        $headers = [];
        foreach ([1, 2, 3] as $i) {
            $signed = RequestSigner::sign([
                'label' => 'sig' . $i,
                'signatureAgent' => 'https://agent' . $i . '.example',
                'signatureAgentLabel' => 'agent' . $i,
                'keyId' => $i === 1 ? 'a-key-the-directory-lacks' : RequestSigner::ED25519_THUMBPRINT,
            ]);
            foreach (['Signature' => 'signature', 'Signature-Input' => 'input', 'Signature-Agent' => 'agent'] as $name => $part) {
                $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $signed[$part] : (string) $signed[$part];
            }
        }

        $started = ElapsedTime::hrtime(true);
        $flowData = Harness::process(self::pipeline($element), $headers);
        $milliseconds = (ElapsedTime::hrtime(true) - $started) / 1000000;

        $this->assertSame(['Invalid', 'UnknownKey'], [Harness::status($flowData), Harness::reason($flowData)]);
        $this->assertSame(500, $milliseconds);
    }

    public function testAStartLongerThanTheTimeLimitIsMadeOnce(): void
    {
        $client = Harness::answering();
        $client->startMs = 300;
        $element = $this->element($client, ['WaitBudget' => 100, 'FetchTimeout' => 200]);
        $pipeline = self::pipeline($element);

        $flowData = Harness::process($pipeline, Harness::signed());

        // The response is ready once the start ends, which is after the
        // time limit, so the one fetch has failed.
        $this->assertSame('Unverified', Harness::status($flowData));
        $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
        $this->assertSame(1, $element->fetchCount());
        $this->assertCount(1, $client->started);
    }

    public function testAStartLongerThanTheTimeLimitWithNoResponseYetFailsOnce(): void
    {
        $client = Harness::answering();
        $client->startMs = 300;
        $client->held = true;
        $element = $this->element($client, ['WaitBudget' => 100, 'FetchTimeout' => 200]);
        $pipeline = self::pipeline($element);

        $first = Harness::process($pipeline, Harness::signed());
        $second = Harness::process($pipeline, Harness::signed());

        // Past its time limit with no response, the fetch fails at its first
        // wait, and the failure is remembered for the negative lifetime.
        $this->assertSame(['Unverified', 'DirectoryUnavailable'], [Harness::status($first), Harness::reason($first)]);
        $this->assertSame(['Unverified', 'DirectoryUnavailable'], [Harness::status($second), Harness::reason($second)]);
        $this->assertCount(1, $client->started);
    }

    public function testAStartThatFailsIsRememberedForTheNegativeLifetime(): void
    {
        $client = Harness::answering();
        $client->startMs = 300;
        $client->startFails = 'the name lookup took longer than the time limit';
        $element = $this->element($client, ['WaitBudget' => 100, 'FetchTimeout' => 200]);
        $pipeline = self::pipeline($element);

        $first = Harness::process($pipeline, Harness::signed());
        $second = Harness::process($pipeline, Harness::signed());

        $this->assertSame(['Unverified', 'DirectoryUnavailable'], [Harness::status($first), Harness::reason($first)]);
        $this->assertSame(['Unverified', 'DirectoryUnavailable'], [Harness::status($second), Harness::reason($second)]);
        $this->assertCount(1, $client->started);
    }

    public function testAFetchLeftPastItsTimeLimitIsStartedAgain(): void
    {
        ElapsedTime::stop();
        $client = Harness::answering();
        $client->held = true;
        $element = $this->element($client, ['WaitBudget' => 10, 'FetchTimeout' => 100]);
        $pipeline = self::pipeline($element);

        $first = Harness::process($pipeline, Harness::signed());
        $this->pass(0.15);
        $client->held = false;
        $second = Harness::process($pipeline, Harness::signed());

        $this->assertSame('Timeout', Harness::status($first));
        $this->assertSame('Verified', Harness::status($second));
        $this->assertSame(2, $element->fetchCount());
    }

    public function testAStaleDirectoryIsReplacedByARefreshThatFinishesInTheWaitBudget(): void
    {
        $client = Harness::answering();
        $element = $this->element($client, ['CacheLifetime' => 1000]);
        $pipeline = self::pipeline($element);

        $first = Harness::process($pipeline, Harness::signed());
        $client->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directoryWithoutTheKey());
        $client->needsMs = 50;
        $this->pass(1.5);
        $second = Harness::process($pipeline, Harness::signed());

        $this->assertSame('Verified', Harness::status($first));
        $this->assertSame(['Invalid', 'UnknownKey'], [Harness::status($second), Harness::reason($second)]);
        $this->assertSame(2, $element->fetchCount());
    }

    public function testNoMoreThanTheMostUnfinishedFetchesAreHeld(): void
    {
        ElapsedTime::stop();
        $client = new FakeHttpClient();
        $client->held = true;
        $element = $this->element($client, ['WaitBudget' => 1, 'FetchTimeout' => 1000]);
        $pipeline = self::pipeline($element);
        $limit = \fiftyone\pipeline\agentsignature\Constants::MAX_UNFINISHED_FETCHES;

        for ($i = 0; $i < $limit + 5; ++$i) {
            $flowData = Harness::process($pipeline, Harness::signed(['signatureAgent' => 'https://agent' . $i . '.example']));
            $this->assertSame('Timeout', Harness::status($flowData));
        }
        $this->assertCount($limit, $client->started);
        $this->assertSame($limit, $element->unfinishedFetchCount());

        // Once their time limit has passed, a new agent's fetch starts.
        $this->pass(1.1);
        Harness::process($pipeline, Harness::signed(['signatureAgent' => 'https://late.example']));

        $this->assertCount($limit + 1, $client->started);
        $this->assertSame(1, $element->unfinishedFetchCount());
    }

    public function testAnyRequestEndsADirectoryFetchPastItsTimeLimit(): void
    {
        $client = new FakeHttpClient();
        $client->held = true;
        $element = $this->element($client, ['WaitBudget' => 1, 'FetchTimeout' => 60000]);
        $pipeline = self::pipeline($element);
        Harness::process($pipeline, Harness::signed());
        $this->assertSame(1, $element->unfinishedFetchCount());

        $this->pass(61);
        Harness::process($pipeline, []);
        $this->assertSame(0, $client->open);

        // The next lookup starts the fetch again.
        Harness::process($pipeline, Harness::signed());
        $this->assertSame(2, $element->fetchCount());
    }

    public function testClosingThePipelineEndsARegistryRequest(): void
    {
        $client = Harness::answering();
        $client->heldUrls = [self::REGISTRY];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 100]);
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element]);
        Harness::process($pipeline, Harness::signed());
        $this->assertSame(1, $client->open);

        $pipeline->close();

        $this->assertSame(0, $client->open);
    }

    public function testARequestWithoutASignatureLeavesAReadOfTheRegistriesWithTimeLeft(): void
    {
        $client = Harness::answering();
        $client->heldUrls = [self::REGISTRY];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 100, 'FetchTimeout' => 60000]);
        $pipeline = self::pipeline($element);
        Harness::process($pipeline, Harness::signed());

        // The registry can answer from here, but only a request that wants a
        // card takes the answer.
        $client->heldUrls = [];
        Harness::process($pipeline, []);
        $this->assertSame(1, $client->open);

        Harness::process($pipeline, Harness::signed());
        $this->assertSame(0, $client->open);
    }

    public function testClosingThePipelineEndsTheFetchesNotFinished(): void
    {
        $client = Harness::answering();
        $client->heldUrls = [self::REGISTRY];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 100, 'FetchTimeout' => 60000]);
        $pipeline = self::pipeline($element);
        Harness::process($pipeline, Harness::signed());
        $client->held = true;
        $slow = Harness::signed(['signatureAgent' => 'https://agent1.example']);
        $this->assertSame('Timeout', Harness::status(Harness::process($pipeline, $slow)));
        $this->assertSame(2, $client->open);

        $pipeline->close();
        $this->assertSame(0, $client->open);
        $this->assertSame(0, $element->unfinishedFetchCount());

        // The directory fetched before still answers, and a request that
        // needs one of the others starts it again.
        $fetches = $element->fetchCount();
        $this->assertSame('Verified', Harness::status(Harness::process($pipeline, Harness::signed())));
        $this->assertSame($fetches, $element->fetchCount());
        $this->assertSame(1, $client->open);
        Harness::process($pipeline, $slow);
        $this->assertSame($fetches + 1, $element->fetchCount());
        $this->assertSame(2, $client->open);
    }

    public function testClosingThePipelineKeepsTheCardsReadFromARegistry(): void
    {
        $cardUrl = 'https://agent.example/card.json';
        $card = ['client_id' => $cardUrl, 'client_name' => 'Listed Agent', 'jwks_uri' => RequestSigner::DIRECTORY_URL];
        $client = Harness::answering()
            ->add(self::REGISTRY, new HttpResponse(200, ['content-type' => ['text/plain']], $cardUrl . "\n", self::REGISTRY))
            ->add($cardUrl, new HttpResponse(200, ['content-type' => ['application/json']], (string) json_encode($card), $cardUrl));
        $pipeline = self::pipeline($this->element($client, ['Registry' => self::REGISTRY]));
        Harness::process($pipeline, Harness::signed());
        $started = $client->started;

        $pipeline->close();

        $flowData = Harness::process($pipeline, Harness::signed());
        $this->assertSame('Listed Agent', $flowData->get('agent-signature')->get('AgentSignatureName')->value);
        $this->assertSame($started, $client->started);
    }

    public function testADirectoryPastTwoLifetimesDoesNotAnswerWhileNoFetchCanStart(): void
    {
        ElapsedTime::stop();
        $client = Harness::answering();
        $element = $this->element($client, ['CacheLifetime' => 1000, 'WaitBudget' => 1, 'FetchTimeout' => 5000]);
        $pipeline = self::pipeline($element);
        $limit = \fiftyone\pipeline\agentsignature\Constants::MAX_UNFINISHED_FETCHES;

        $first = Harness::process($pipeline, Harness::signed());
        $client->held = true;
        for ($i = 0; $i < $limit; ++$i) {
            Harness::process($pipeline, Harness::signed(['signatureAgent' => 'https://agent' . $i . '.example']));
        }
        $this->pass(1.5);
        $stale = Harness::process($pipeline, Harness::signed(['created' => (string) (int) $this->now]));
        $this->pass(1.0);
        $gone = Harness::process($pipeline, Harness::signed(['created' => (string) (int) $this->now]));

        $this->assertSame('Verified', Harness::status($first));
        $this->assertSame($limit, $element->unfinishedFetchCount());
        $this->assertSame('Verified', Harness::status($stale));
        $this->assertSame(['Timeout', 'DirectoryPending'], [Harness::status($gone), Harness::reason($gone)]);
    }

    public function testAFailurePastItsLifetimeGivesTimeoutWhileNoFetchCanStart(): void
    {
        $client = (new FakeHttpClient())->addStatus(RequestSigner::DIRECTORY_URL, 503);
        $element = $this->element($client, ['NegativeCacheLifetime' => 1000, 'WaitBudget' => 1, 'FetchTimeout' => 5000]);
        $pipeline = self::pipeline($element);
        $limit = \fiftyone\pipeline\agentsignature\Constants::MAX_UNFINISHED_FETCHES;

        $first = Harness::process($pipeline, Harness::signed());
        $client->held = true;
        for ($i = 0; $i < $limit; ++$i) {
            Harness::process($pipeline, Harness::signed(['signatureAgent' => 'https://agent' . $i . '.example']));
        }
        $this->pass(1.5);
        $stale = Harness::process($pipeline, Harness::signed(['created' => (string) (int) $this->now]));

        $this->assertSame('DirectoryUnavailable', Harness::reason($first));
        $this->assertSame($limit, $element->unfinishedFetchCount());
        $this->assertSame(['Timeout', 'DirectoryPending'], [Harness::status($stale), Harness::reason($stale)]);
    }

    public function testKeysHeldAnswerAfterAFailedRefreshWhileNoFetchCanStart(): void
    {
        $client = Harness::answering();
        $element = $this->element($client, [
            'CacheLifetime' => 10000,
            'NegativeCacheLifetime' => 1000,
            'WaitBudget' => 1,
            'FetchTimeout' => 5000,
        ]);
        $pipeline = self::pipeline($element);
        $limit = \fiftyone\pipeline\agentsignature\Constants::MAX_UNFINISHED_FETCHES;

        $first = Harness::process($pipeline, Harness::signed());
        $client->addStatus(RequestSigner::DIRECTORY_URL, 503);
        $this->pass(10.5);
        $refreshed = Harness::process($pipeline, Harness::signed(['created' => (string) (int) $this->now]));
        $client->held = true;
        for ($i = 0; $i < $limit; ++$i) {
            Harness::process($pipeline, Harness::signed(['signatureAgent' => 'https://agent' . $i . '.example']));
        }
        $this->pass(1.5);
        $held = Harness::process($pipeline, Harness::signed(['created' => (string) (int) $this->now]));

        $this->assertSame('Verified', Harness::status($first));
        $this->assertSame('Verified', Harness::status($refreshed));
        $this->assertSame($limit, $element->unfinishedFetchCount());
        $this->assertSame('Verified', Harness::status($held));
    }

    public function testAFailureIsRememberedForTheNegativeLifetime(): void
    {
        $client = (new FakeHttpClient())->addStatus(RequestSigner::DIRECTORY_URL, 503);
        $element = $this->element($client);
        $pipeline = self::pipeline($element);

        $first = Harness::process($pipeline, Harness::signed());
        $client->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directory());
        $this->pass(60);
        $within = Harness::process($pipeline, Harness::signed());
        $this->pass(300);
        $after = Harness::process($pipeline, Harness::signed());

        $this->assertSame('DirectoryUnavailable', Harness::reason($first));
        $this->assertSame('DirectoryUnavailable', Harness::reason($within));
        $this->assertSame('Verified', Harness::status($after));
        $this->assertSame(2, $element->fetchCount());
    }

    /**
     * A fetch from an address that is refused ends when it starts. A request
     * starts one fetch, with failures remembered or not.
     */
    public function testARequestStartsOneFetchWhereItsAddressIsRefused(): void
    {
        foreach ([0 => '2', 60000 => '1'] as $negative => $fetches) {
            foreach (['https://127.0.0.1' => '', 'https://127.0.0.1/card' => ';type=cimd'] as $agent => $type) {
                $element = $this->element(new FakeHttpClient(), ['NegativeCacheLifetime' => $negative]);
                $answer = $this->answers($element, $agent, $type);

                $this->assertSame('Unverified 1', $answer(), $negative . ' ' . $agent);
                $this->assertSame('Unverified ' . $fetches, $answer(), $negative . ' ' . $agent);
            }
        }
    }

    public function testKeysHeldAnswerWhileARefreshFailsForOneMoreLifetime(): void
    {
        $client = Harness::answering();
        $element = $this->element($client, ['CacheLifetime' => 1000, 'Clock' => fn () => $this->now]);
        $pipeline = self::pipeline($element);

        Harness::process($pipeline, Harness::signed());
        $client->addStatus(RequestSigner::DIRECTORY_URL, 500);
        $this->pass(1.5);
        $stale = Harness::process($pipeline, Harness::signed(['created' => (string) (int) $this->now]));
        $this->pass(1.0);
        $gone = Harness::process($pipeline, Harness::signed(['created' => (string) (int) $this->now]));

        $this->assertSame('Verified', Harness::status($stale));
        $this->assertSame('DirectoryUnavailable', Harness::reason($gone));
    }

    /**
     * How long an address is not tried again for is measured on a clock that
     * setting the system time does not move. That holds for a directory and a
     * card that cannot be read, a card whose keys are at an address the
     * element refuses, and a card that names no keys.
     */
    public function testSettingTheSystemTimeDoesNotChangeHowLongAFailureIsKept(): void
    {
        $refused = 'https://refused.example/card';
        $noKeys = 'https://keyless.example/card';
        $documents = [
            [RequestSigner::AGENT_ORIGIN, ''],
            ['https://absent.example/card', ';type=cimd'],
            [$refused, ';type=cimd'],
            [$noKeys, ';type=cimd'],
        ];
        foreach ($documents as [$agent, $type]) {
            foreach ([-60 * 60, 60 * 60] as $forward) {
                $client = (new FakeHttpClient())
                    ->addDirectory($refused, self::card($refused, ['jwks_uri' => 'https://127.0.0.1/keys']), 'application/json')
                    ->addDirectory($noKeys, self::card($noKeys, []), 'application/json');
                $answer = $this->answers($this->element($client), $agent, $type);

                $answers = [$answer()];
                $this->setSystemTime($forward);
                $answers[] = $answer();
                $this->pass(5 * 60 - 10);
                $answers[] = $answer();
                $this->pass(10);
                $answers[] = $answer();

                $this->assertSame(
                    ['Unverified 1', 'Unverified 1', 'Unverified 1', 'Unverified 2'],
                    $answers,
                    $agent . ' ' . $forward
                );
            }
        }
    }

    /**
     * How long keys are kept is measured on a clock that setting the system
     * time does not move, for a directory, a card that points to one, and a
     * card with keys of its own. They are used for their lifetime with no
     * other fetch, and while refreshes fail for one lifetime more.
     */
    public function testSettingTheSystemTimeDoesNotChangeHowLongKeysAreKept(): void
    {
        $day = 24 * 60 * 60;
        $card = 'https://agent.example/card';
        $own = 'https://own.example/card';
        $documents = [
            [RequestSigner::AGENT_ORIGIN, '', RequestSigner::DIRECTORY_URL],
            [$card, ';type=cimd', $card],
            [$own, ';type=cimd', $own],
        ];
        foreach ($documents as [$agent, $type, $url]) {
            foreach ([3 * $day, -60 * 60] as $forward) {
                $client = Harness::answering()
                    ->addDirectory($card, self::card($card, ['jwks_uri' => RequestSigner::DIRECTORY_URL]), 'application/json')
                    ->addDirectory($own, self::card($own, ['jwks' => json_decode(RequestSigner::directory())]), 'application/json');
                $answer = $this->answers($this->element($client), $agent, $type);

                $answers = [$answer()];
                $client->addStatus($url, 503);
                $this->setSystemTime($forward);
                $answers[] = $answer();
                $this->pass($day - 10);
                $answers[] = $answer();
                $this->pass($day);
                $answers[] = $answer();
                $this->pass(5 * 60);
                $answers[] = $answer();

                $this->assertSame(
                    ['Verified 1', 'Verified 1', 'Verified 1', 'Verified 2', 'Unverified 3'],
                    $answers,
                    $agent . ' ' . $forward
                );
            }
        }
    }

    /**
     * Gives the status of a request signed at the system time, and how many
     * fetches the element has made in all, each time it is called.
     *
     * @return \Closure(): string
     */
    private function answers(AgentSignatureElement $element, string $agent, string $type): \Closure
    {
        $pipeline = self::pipeline($element);

        return function () use ($element, $pipeline, $agent, $type): string {
            $flowData = Harness::process($pipeline, Harness::signed([
                'signatureAgent' => $agent,
                'agentParameters' => $type,
                'created' => (string) (int) $this->now,
                'expires' => (string) (int) ($this->now + 60),
            ]));

            return Harness::status($flowData) . ' ' . $element->fetchCount();
        };
    }

    /**
     * An agent card at the address, with the members given.
     *
     * @param array<string, mixed> $members
     */
    private static function card(string $url, array $members): string
    {
        return (string) json_encode(['client_id' => $url, 'client_name' => 'Agent'] + $members);
    }

    public function testMaxAgeShortensTheLifetime(): void
    {
        $client = (new FakeHttpClient())->addDirectory(
            RequestSigner::DIRECTORY_URL,
            RequestSigner::directory(),
            'application/http-message-signatures-directory+json',
            ['cache-control' => ['public, max-age=10']]
        );
        $element = $this->element($client);
        $pipeline = self::pipeline($element);

        Harness::process($pipeline, Harness::signed());
        $this->pass(5);
        Harness::process($pipeline, Harness::signed());
        $this->assertSame(1, $element->fetchCount());
        $this->pass(10);
        Harness::process($pipeline, Harness::signed());
        $this->assertSame(2, $element->fetchCount());
    }

    /**
     * @return array<string, array{0: HttpResponse}>
     */
    public static function unusableResponses(): array
    {
        $url = RequestSigner::DIRECTORY_URL;
        $type = ['content-type' => ['application/http-message-signatures-directory+json']];

        return [
            'status 404' => [new HttpResponse(404, $type, RequestSigner::directory(), $url)],
            'redirected' => [new HttpResponse(200, $type, RequestSigner::directory(), 'https://elsewhere.example/keys')],
            'plain JSON from a directory' => [new HttpResponse(200, ['content-type' => ['application/json']], RequestSigner::directory(), $url)],
            'no media type' => [new HttpResponse(200, [], RequestSigner::directory(), $url)],
            'not JSON' => [new HttpResponse(200, $type, 'keys', $url)],
            'no keys' => [new HttpResponse(200, $type, '{"keys":[]}', $url)],
            'a network failure' => [HttpResponse::failed($url, 'connection refused')],
            'a digest that does not match' => [new HttpResponse(200, $type + [
                'content-digest' => ['sha-256=:' . base64_encode(str_repeat("\0", 32)) . ':'],
                'signature' => ['s=:AAAA:'],
                'signature-input' => ['s=("@authority";req);created=1;keyid="x";tag="http-message-signatures-directory"'],
            ], RequestSigner::directory(), $url)],
        ];
    }

    /**
     * @dataProvider unusableResponses
     */
    #[DataProvider('unusableResponses')]
    public function testADirectoryThatCannotBeUsedIsUnavailable(HttpResponse $response): void
    {
        $client = (new FakeHttpClient())->add(RequestSigner::DIRECTORY_URL, $response);

        $flowData = Harness::process(self::pipeline($this->element($client)), Harness::signed());

        $this->assertSame(['Unverified', 'DirectoryUnavailable'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testADirectoryLongerThanTheLimitIsUnavailable(): void
    {
        $flowData = Harness::process(
            self::pipeline($this->element(Harness::answering(), ['MaxResponseBytes' => 100])),
            Harness::signed()
        );

        $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
    }

    public function testADirectorySignedUnderItsTagIsCheckedAndOneUnderAnotherIsNot(): void
    {
        $url = RequestSigner::DIRECTORY_URL;
        $body = RequestSigner::directory();
        $params = '("@authority";req);created=' . RequestSigner::CREATED . ';keyid="' .
            RequestSigner::ED25519_THUMBPRINT . '";tag="http-message-signatures-directory"';
        $base = '"@authority";req: signature-agent.example' . "\n" . '"@signature-params": ' . $params;
        $good = base64_encode(RequestSigner::signBytes($base));
        $type = ['content-type' => ['application/http-message-signatures-directory+json']];
        $signed = static fn (string $signature, string $tag) => new HttpResponse(200, $type + [
            'signature' => ['d=:' . $signature . ':'],
            'signature-input' => ['d=' . str_replace('http-message-signatures-directory', $tag, $params)],
            'content-digest' => ['sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':'],
        ], $body, $url);

        $checks = Harness::process(self::pipeline($this->element((new FakeHttpClient())->add($url, $signed($good, 'http-message-signatures-directory')))), Harness::signed());
        $fails = Harness::process(self::pipeline($this->element((new FakeHttpClient())->add($url, $signed('AAAA', 'http-message-signatures-directory')))), Harness::signed());
        $other = Harness::process(self::pipeline($this->element((new FakeHttpClient())->add($url, $signed('AAAA', 'other')))), Harness::signed());
        // RFC 9421 section 2.3 makes the tag a String, so the same text as
        // a Token is another tag and the response is not checked.
        $asToken = new HttpResponse(200, $type + [
            'signature' => ['d=:AAAA:'],
            'signature-input' => ['d=' . str_replace('tag="http-message-signatures-directory"', 'tag=http-message-signatures-directory', $params)],
            'content-digest' => ['sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':'],
        ], $body, $url);
        $token = Harness::process(self::pipeline($this->element((new FakeHttpClient())->add($url, $asToken))), Harness::signed());

        $this->assertSame('Verified', Harness::status($checks));
        $this->assertSame('DirectoryUnavailable', Harness::reason($fails));
        $this->assertSame('Verified', Harness::status($other));
        $this->assertSame('Verified', Harness::status($token));
    }

    /**
     * A directory response is checked against its Content-Digest whenever it
     * carries one, and against its signature where a readable
     * Signature-Input has a member under the directory tag. A
     * Signature-Input that cannot be read is no signature, so the directory
     * is used. Under the directory tag, a Signature header or member that
     * cannot be read makes the directory unavailable. A Content-Digest that
     * cannot be read is not evidence against the response. A tagged member
     * that is not an Inner List is skipped, and of two tagged members only
     * the first is checked.
     */
    public function testTheResponseSignatureAndDigestFollowTheirRules(): void
    {
        $url = RequestSigner::DIRECTORY_URL;
        $body = RequestSigner::directory();
        $params = '("@authority";req);created=' . RequestSigner::CREATED . ';keyid="' .
            RequestSigner::ED25519_THUMBPRINT . '";tag="http-message-signatures-directory"';
        $base = '"@authority";req: signature-agent.example' . "\n" . '"@signature-params": ' . $params;
        $signature = ':' . base64_encode(RequestSigner::signBytes($base)) . ':';
        $good = 'd=' . $signature;
        $other = str_replace('http-message-signatures-directory', 'other', $params);
        $matching = 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':';
        $differing = 'sha-256=:' . base64_encode(hash('sha256', $body . ' ', true)) . ':';
        $cases = [
            'an unreadable Signature-Input' => [['signature' => $good, 'signature-input' => 'd=' . $params . ',('], 'Verified'],
            'Signature alone' => [['signature' => $good], 'Verified'],
            'a tagged Signature-Input alone' => [['signature-input' => 'd=' . $params], 'DirectoryUnavailable'],
            'an unreadable Signature' => [['signature' => '(', 'signature-input' => 'd=' . $params], 'DirectoryUnavailable'],
            'no Signature member for the tagged label' => [['signature' => str_replace('d=', 'x=', $good), 'signature-input' => 'd=' . $params], 'DirectoryUnavailable'],
            'an unreadable Signature under another tag' => [['signature' => '(', 'signature-input' => 'd=' . $other], 'Verified'],
            'an unreadable Content-Digest under a good signature' => [['content-digest' => '(', 'signature' => $good, 'signature-input' => 'd=' . $params], 'Verified'],
            'a digest that differs with no signature' => [['content-digest' => $differing], 'DirectoryUnavailable'],
            'a digest that matches with no signature' => [['content-digest' => $matching], 'Verified'],
            'a tagged member that is not an Inner List' => [['signature' => 'd=:AAAA:', 'signature-input' => 'd=?1;tag="http-message-signatures-directory"'], 'Verified'],
            'two tagged members, the first signed' => [['signature' => 'd=' . $signature . ', e=:AAAA:', 'signature-input' => 'd=' . $params . ', e=' . $params], 'Verified'],
            'two tagged members, the second signed' => [['signature' => 'd=:AAAA:, e=' . $signature, 'signature-input' => 'd=' . $params . ', e=' . $params], 'DirectoryUnavailable'],
            'a Signature member that is not a Byte Sequence' => [['signature' => 'd=?1', 'signature-input' => 'd=' . $params], 'DirectoryUnavailable'],
            'a Content-Digest with only another algorithm' => [['content-digest' => 'sha-512=:' . base64_encode(hash('sha512', $body . ' ', true)) . ':'], 'Verified'],
        ];
        foreach ($cases as $name => [$headers, $expected]) {
            $sent = ['content-type' => ['application/http-message-signatures-directory+json']];
            foreach ($headers as $header => $value) {
                $sent[$header] = [$value];
            }
            $client = (new FakeHttpClient())->add($url, new HttpResponse(200, $sent, $body, $url));
            $flowData = Harness::process(self::pipeline($this->element($client)), Harness::signed());
            $got = Harness::status($flowData) === 'Verified' ? 'Verified' : Harness::reason($flowData);
            $this->assertSame($expected, $got, $name);
        }
    }

    /**
     * The same header with no parameter is rebuilt.
     */
    public function testAResponseSignatureOverAComponentWithSfBsOrTrMakesTheDirectoryUnavailable(): void
    {
        $this->assertSame('Verified', $this->reasonWithAResponseSignedOver('"x-note"', 'a=1'));
        foreach (['sf', 'bs', 'tr'] as $flag) {
            foreach (['"x-note"' => 'a=1', '"@authority";req' => 'signature-agent.example'] as $component => $value) {
                $component .= ';' . $flag;
                $this->assertSame('DirectoryUnavailable', $this->reasonWithAResponseSignedOver($component, $value), $component);
            }
        }
    }

    /**
     * The key names one member of the header, which is not rebuilt, whether
     * the signature is over the whole header or over the member.
     */
    public function testAResponseSignatureOverAComponentWithKeyMakesTheDirectoryUnavailable(): void
    {
        foreach (['a=1', '1'] as $value) {
            $this->assertSame('DirectoryUnavailable', $this->reasonWithAResponseSignedOver('"x-note";key="a"', $value), $value);
        }
    }

    public function testAResponseSignatureOverAValueThatIsNotAsciiMakesTheDirectoryUnavailable(): void
    {
        $url = RequestSigner::DIRECTORY_URL;
        $params = '("@authority";req "x-note");created=' . RequestSigner::CREATED . ';keyid="' .
            RequestSigner::ED25519_THUMBPRINT . '";tag="http-message-signatures-directory"';
        $results = [];
        foreach (['cafe', "caf\u{e9}"] as $note) {
            $base = '"@authority";req: signature-agent.example' . "\n" . '"x-note": ' . $note . "\n" .
                '"@signature-params": ' . $params;
            $client = (new FakeHttpClient())->addDirectory($url, RequestSigner::directory(), 'application/http-message-signatures-directory+json', [
                'x-note' => [$note],
                'signature' => ['d=:' . base64_encode(RequestSigner::signBytes($base)) . ':'],
                'signature-input' => ['d=' . $params],
            ]);

            $results[] = Harness::reason(Harness::process(self::pipeline($this->element($client)), Harness::signed()));
        }

        $this->assertSame(['Verified', 'DirectoryUnavailable'], $results);
    }

    /**
     * The signature params line is the whole base of a response signature
     * that covers no component, and has the length given.
     */
    public function testADirectorySignedOverNoComponentIsUsedWithinTheLimit(): void
    {
        foreach ([1024 => 'Verified', Constants::MAX_SIGNATURE_BASE_BYTES + 1 => 'DirectoryUnavailable'] as $length => $reason) {
            $start = '"@signature-params": ();keyid="' . RequestSigner::ED25519_THUMBPRINT .
                '";tag="http-message-signatures-directory";nonce="';
            $base = str_pad($start, $length - 1, 'a') . '"';
            $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directory(), 'application/http-message-signatures-directory+json', [
                'signature' => ['d=:' . base64_encode(RequestSigner::signBytes($base)) . ':'],
                'signature-input' => ['d=' . substr($base, strlen('"@signature-params": '))],
            ]);

            $logger = self::keepingLogger();

            $flowData = Harness::process(Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client)], $logger), Harness::signed());

            $this->assertSame($reason, Harness::reason($flowData), $length . ' bytes');
            $said = implode("\n", $logger->messages['warning'] ?? []);
            $this->assertSame(
                $reason === 'Verified' ? 0 : 1,
                substr_count($said, 'the signature base of the response is too long'),
                $length . ' bytes: ' . $said
            );
        }
    }

    public function testADocumentOfUpTo64LevelsIsRead(): void
    {
        foreach ([64 => 'Verified', 65 => 'DirectoryUnavailable'] as $levels => $reason) {
            // The object is the outermost level.
            $json = substr(RequestSigner::directory(), 0, -1) . ',"x":' .
                str_repeat('[', $levels - 1) . str_repeat(']', $levels - 1) . '}';
            $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, $json);

            $flowData = Harness::process(self::pipeline($this->element($client)), Harness::signed());

            $this->assertSame($reason, Harness::reason($flowData), $levels . ' levels');
        }
    }

    public function testKeyTimesInMillisecondsAreReadAsSeconds(): void
    {
        $key = json_decode(RequestSigner::directory(), true)['keys'][0];
        $key['exp'] = (RequestSigner::CREATED - 10) * 1000;
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, (string) json_encode(['keys' => [$key]]));

        $flowData = Harness::process(self::pipeline($this->element($client)), Harness::signed());

        $this->assertSame(['Invalid', 'KeyExpired'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    /**
     * The year 9999 is the last a key time is kept for, so each of these
     * sets no limit on the key once it is read in seconds.
     */
    public function testAKeyTimeOfAnySizeIsReadAsMillisecondsAndLogged(): void
    {
        foreach (['9000000000000000000', '1e19', '10000000000000000000', '1e300'] as $time) {
            foreach (['nbf', 'exp'] as $name) {
                $logger = self::keepingLogger();
                $directory = str_replace('{"kty"', '{"' . $name . '":' . $time . ',"kty"', RequestSigner::directory(), $count);
                $this->assertSame(1, $count);
                $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, $directory);

                $flowData = Harness::process(Harness::pipeline([$this->element($client)], $logger), Harness::signed());

                $this->assertSame('Verified', Harness::reason($flowData), $name . ' ' . $time);
                $this->assertStringContainsString('key times in milliseconds', implode("\n", $logger->messages['debug'] ?? []), $name . ' ' . $time);
            }
        }
    }

    public function testALargeNegativeKeyTimeIsNotReadAsMilliseconds(): void
    {
        $key = JsonWebKey::parse(['kty' => 'OKP', 'nbf' => -1e19, 'exp' => -1e19]);

        $this->assertSame([null, null, false], [$key->notBefore, $key->expires, $key->timesWereInMilliseconds]);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function keyTimesAsDotNetReadsThem(): array
    {
        $past = RequestSigner::CREATED - 10;

        return [
            'a number' => [$past],
            'a number as text' => [(string) $past],
            'a number with a fraction' => [$past + 0.5],
        ];
    }

    /**
     * @dataProvider keyTimesAsDotNetReadsThem
     * @param mixed $exp
     */
    #[DataProvider('keyTimesAsDotNetReadsThem')]
    public function testAKeyTimeIsReadAsDotNetReadsIt($exp): void
    {
        $key = json_decode(RequestSigner::directory(), true)['keys'][0];
        $key['exp'] = $exp;
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, (string) json_encode(['keys' => [$key]]));

        $flowData = Harness::process(self::pipeline($this->element($client)), Harness::signed());

        $this->assertSame(['Invalid', 'KeyExpired'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testAnInlineDirectoryInBase64WithSpacesCannotBeRead(): void
    {
        $encoded = base64_encode(RequestSigner::directory());
        foreach ([' ', '    '] as $spaces) {
            $headers = Harness::signed(['signatureAgent' => 'data:application/http-message-signatures-directory+json;base64,' .
                substr($encoded, 0, 10) . $spaces . substr($encoded, 10)]);

            $flowData = Harness::process(self::pipeline($this->element(Harness::answering(), ['AllowInlineDirectory' => true])), $headers);

            $this->assertSame(['Invalid', 'Malformed'], [Harness::status($flowData), Harness::reason($flowData)]);
        }
    }

    public function testAnInlineDirectoryStatesTheDirectoryMediaTypeAndNoOther(): void
    {
        $type = 'application/http-message-signatures-directory+json';
        $results = [];
        foreach ([$type, strtoupper($type), $type . ';charset=utf-8', $type . 'x', $type . ' ', ' ' . $type, ''] as $stated) {
            $headers = Harness::signed(['signatureAgent' => 'data:' . $stated . ';base64,' . base64_encode(RequestSigner::directory())]);

            $flowData = Harness::process(self::pipeline($this->element(Harness::answering(), ['AllowInlineDirectory' => true])), $headers);

            $results[] = Harness::reason($flowData);
        }

        $this->assertSame(['Verified', 'Verified', 'Verified', 'Malformed', 'Malformed', 'Malformed', 'Malformed'], $results);
    }

    public function testAnInlineDirectoryInUnpaddedBase64CannotBeRead(): void
    {
        $encoded = rtrim(base64_encode(RequestSigner::directory() . ' '), '=');
        $this->assertNotSame(0, strlen($encoded) % 4);
        $headers = Harness::signed(['signatureAgent' => 'data:application/http-message-signatures-directory+json;base64,' . $encoded]);

        $flowData = Harness::process(self::pipeline($this->element(Harness::answering(), ['AllowInlineDirectory' => true])), $headers);

        $this->assertSame(['Invalid', 'Malformed'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testAJwksUriAcceptsPlainJson(): void
    {
        $client = (new FakeHttpClient())->addDirectory('https://keys.example/jwks.json', RequestSigner::directory(), 'application/json');
        $headers = Harness::signed(['signatureAgent' => 'https://keys.example/jwks.json', 'agentParameters' => ';type="jwks_uri"']);

        $flowData = Harness::process(self::pipeline($this->element($client)), $headers);

        $this->assertSame('Verified', Harness::status($flowData));
    }

    public function testAnAgentCardGivesItsKeysAndItsProperties(): void
    {
        $cardUrl = 'https://agent.example/card.json';
        $card = [
            'client_id' => $cardUrl,
            'client_name' => 'Example Agent',
            'jwks_uri' => 'https://agent.example/jwks.json',
            'web_bot_auth' => ['rfc9309-product-token' => 'ExampleBot', 'purpose' => 'search'],
        ];
        $client = (new FakeHttpClient())
            ->add($cardUrl, new HttpResponse(200, ['content-type' => ['application/json']], (string) json_encode($card), $cardUrl))
            ->addDirectory('https://agent.example/jwks.json', RequestSigner::directory(), 'application/json');
        $headers = Harness::signed(['signatureAgent' => $cardUrl, 'agentParameters' => ';type="cimd"']);

        $data = Harness::process(self::pipeline($this->element($client)), $headers)->get('agent-signature');

        $this->assertSame('Verified', $data->get('AgentSignature')->value);
        $this->assertSame('Example Agent', $data->get('AgentSignatureName')->value);
        $this->assertSame('ExampleBot', $data->get('AgentSignatureProductToken')->value);
        $this->assertSame($cardUrl, $data->get('AgentSignatureCardUrl')->value);
        $this->assertSame('search', $data->get('AgentSignaturePurpose')->value);
    }

    public function testACardWithBothJwksAndAJwksUriIsRefused(): void
    {
        $url = 'https://agent.example/card.json';
        $directory = json_decode(RequestSigner::directory(), true);
        $uri = ['jwks_uri' => RequestSigner::DIRECTORY_URL];

        $this->assertNotNull(AgentCard::parse(self::card($url, $uri), $url));
        $this->assertNotNull(AgentCard::parse(self::card($url, ['jwks' => $directory]), $url));
        foreach ([$directory, [], new \stdClass(), 'keys', 1, false, null] as $jwks) {
            $card = self::card($url, $uri + ['jwks' => $jwks]);

            $this->assertNull(AgentCard::parse($card, $url), $card);
        }
    }

    public function testACardWithAnEmptyJwksAndAJwksUriMakesTheDirectoryUnavailable(): void
    {
        $url = 'https://agent.example/card.json';
        $client = Harness::answering()->addDirectory($url, self::card($url, ['jwks_uri' => RequestSigner::DIRECTORY_URL, 'jwks' => []]), 'application/json');

        $flowData = Harness::process(
            self::pipeline($this->element($client)),
            Harness::signed(['signatureAgent' => $url, 'agentParameters' => ';type="cimd"'])
        );

        $this->assertSame(['Unverified', 'DirectoryUnavailable'], [Harness::status($flowData), Harness::reason($flowData)]);
    }

    public function testARegistryCardFillsTheCardProperties(): void
    {
        $cardUrl = 'https://agent.example/card.json';
        $card = ['client_id' => $cardUrl, 'client_name' => 'Listed Agent', 'jwks_uri' => RequestSigner::DIRECTORY_URL];
        $client = Harness::answering()
            ->add('https://registry.example/list', new HttpResponse(200, ['content-type' => ['text/plain']], "# cards\n" . $cardUrl . "\nhttp://plain.example/card\n", 'https://registry.example/list'))
            ->add($cardUrl, new HttpResponse(200, ['content-type' => ['application/json']], (string) json_encode($card), $cardUrl));

        $flowData = Harness::process(
            self::pipeline($this->element($client, ['Registry' => 'https://registry.example/list'])),
            Harness::signed()
        );

        $this->assertSame('Listed Agent', $flowData->get('agent-signature')->get('AgentSignatureName')->value);
        $this->assertNotContains('http://plain.example/card', $client->started);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function addresses(): array
    {
        return [
            'https' => ['https://agent.example/keys', true],
            'http' => ['http://agent.example/keys', false],
            'user information' => ['https://user@agent.example/keys', false],
            'loopback' => ['https://127.0.0.1/keys', false],
            'private' => ['https://192.168.1.1/keys', false],
            'link local' => ['https://169.254.1.1/keys', false],
            'carrier grade' => ['https://100.64.0.1/keys', false],
            'IPv6 loopback' => ['https://[::1]/keys', false],
            'IPv6 unique local' => ['https://[fd00::1]/keys', false],
            'IPv4 mapped' => ['https://[::ffff:10.0.0.1]/keys', false],
            'a public address' => ['https://8.8.8.8/keys', true],
            'a public IPv6 address' => ['https://[2001:4860:4860::8888]/keys', true],
            'documentation' => ['https://203.0.113.1/keys', false],
            'IPv6 documentation' => ['https://[2001:db8::1]/keys', false],
            'this network' => ['https://0.1.2.3/keys', false],
            'benchmarking' => ['https://198.18.0.1/keys', false],
            'reserved' => ['https://240.0.0.1/keys', false],
            'broadcast' => ['https://255.255.255.255/keys', false],
            'multicast' => ['https://224.0.0.1/keys', false],
            'IPv6 multicast' => ['https://[ff02::1]/keys', false],
            'IPv4 compatible' => ['https://[::a00:1]/keys', false],
            'NAT64 carrying a private address' => ['https://[64:ff9b::a00:1]/keys', false],
            'NAT64 carrying a public address' => ['https://[64:ff9b::808:808]/keys', true],
            'local NAT64 carrying loopback' => ['https://[64:ff9b:1:7f00:0:100::]/keys', false],
            '6to4 carrying a private address' => ['https://[2002:a00:1::1]/keys', false],
            'reachable inside a refused block' => ['https://192.0.0.9/keys', true],
            'IPv6 reachable inside a refused block' => ['https://[2001:3::1]/keys', true],
            'IPv6 site local' => ['https://[fec0::1]/keys', false],
            'IPv6 site local at its top' => ['https://[feff::1]/keys', false],
            'IPv4 in two parts' => ['https://127.1/keys', false],
            'IPv4 as one number' => ['https://2130706433/keys', false],
            'IPv4 in hexadecimal' => ['https://0x7f.0.0.1/keys', false],
            'an octet in hexadecimal' => ['https://10.0.0.0x1/keys', false],
            'IPv6 with a zone' => ['https://[fe80::1%25eth0]/keys', false],
            'a percent sign in a name' => ['https://agent%2Eexample/keys', false],
            'a byte outside ASCII' => ["https://\u{ff11}27.0.0.1/keys", false],
            'a name outside ASCII' => ["https://b\u{fc}cher.example/keys", false],
            'a name ending in digits and letters' => ['https://agent.example1/keys', true],
        ];
    }

    /**
     * @dataProvider addresses
     */
    #[DataProvider('addresses')]
    public function testOnlyASafeAddressIsFetched(string $address, bool $safe): void
    {
        $this->assertSame($safe, AddressCheck::isSafe($address));
    }

    public function testANameWithOnlyRefusedAddressesIsUnverifiedWithTheDirectoryUnavailable(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('The curl extension is not loaded.');
        }
        $lookups = [];
        $client = new CurlHttpClient(null, static function (string $host) use (&$lookups): array {
            $lookups[] = $host;

            return ['10.0.0.1', '::1', '192.0.2.1'];
        });
        $element = $this->element(new FakeHttpClient(), ['HttpClient' => $client]);

        $flowData = Harness::process(self::pipeline($element), Harness::signed());

        $this->assertSame(['Unverified', 'DirectoryUnavailable'], [Harness::status($flowData), Harness::reason($flowData)]);
        $this->assertSame([(string) parse_url(RequestSigner::DIRECTORY_URL, PHP_URL_HOST)], $lookups);
    }

    public function testADirectoryMemberMustBeABareOrigin(): void
    {
        foreach (['https://agent.example/path', 'https://agent.example/?x', 'https://agent.example/#x', 'https://u@agent.example'] as $origin) {
            $headers = Harness::signed(['signatureAgent' => $origin]);

            $flowData = Harness::process(self::pipeline($this->element(Harness::answering())), $headers);

            $this->assertSame(['Invalid', 'Malformed'], [Harness::status($flowData), Harness::reason($flowData)], $origin);
        }
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function hosts(): array
    {
        return [
            'a name' => ['a.b', 'a.b'],
            'a dot at the end' => ['a.', 'a.'],
            'an underscore inside and last' => ['a_b.c_', 'a_b.c_'],
            'a hyphen inside and last' => ['a-b.c-', 'a-b.c-'],
            'an encoded name' => ['xn--a', 'xn--a'],
            'more digits than an address holds' => ['1.2.3.256', '1.2.3.256'],
            'labels of 63 characters, and a long name' => [
                str_repeat(str_repeat('a', 63) . '.', 5) . 'b',
                str_repeat(str_repeat('a', 63) . '.', 5) . 'b',
            ],
            'an IPv6 address' => ['[2001:db8::1]', '[2001:db8::1]'],
            'an IPv6 address holding an IPv4 one' => ['[::ffff:1.2.3.4]', '[::ffff:1.2.3.4]'],
            'an empty port' => ['a:', 'a'],
            'the default port with zeros before it' => ['a:0000443', 'a'],
            'the highest port' => ['a:65535', 'a:65535'],
            'a port over the highest' => ['a:65536', null],
            'a port that is not a number' => ['a:1a', null],
            'a signed port' => ['a:+1', null],
            'a label of 64 characters' => [str_repeat('a', 64) . '.test', null],
            'a later label of 64 characters' => ['a.' . str_repeat('a', 64), null],
            'a hyphen first' => ['-a.parity.test', null],
            'a hyphen first in a later label' => ['a.-b', null],
            'an underscore first' => ['_a', null],
            'an underscore first in a later label' => ['a._b', null],
            'only a dot' => ['.', null],
            'an empty label' => ['a..b', null],
            'an empty label first' => ['.a', null],
            'an empty label last' => ['a..', null],
            'an asterisk' => ['*', null],
            'an encoded letter' => ['a%67ent', null],
            'a percent sign alone' => ['a%t', null],
            'a plus sign' => ['a+b', null],
            'a tilde' => ['a~b', null],
            'an equals sign' => ['a=b', null],
            'a less than sign' => ['a<b', null],
            'a vertical bar' => ['a|b', null],
            'a caret' => ['a^b', null],
            'a brace' => ['a{b', null],
            'a space' => ['a b', null],
            'a backslash' => ['a\\\\', null],
            'a backslash before a user part' => ['a\\\\@b', null],
            'a bracket never closed' => ['[::1', null],
            'a bracket never opened' => ['::1]', null],
            'text after a bracket' => ['[::1]a', null],
            'a zone' => ['[fe80::1%25eth0]', null],
            'an IPv4 address in brackets' => ['[1.2.3.4]', null],
            'a later address form' => ['[v1.a]', null],
            'no host' => ['', null],
        ];
    }

    /**
     * @dataProvider hosts
     * @param null|string $origin what follows https:// in the address the
     *   keys are fetched from, or null where the member is not read
     */
    #[DataProvider('hosts')]
    public function testTheHostOfASignatureAgentIsANameOrAnIpv6Address(string $host, ?string $origin): void
    {
        foreach (['', ';type=jwks_uri', ';type=cimd'] as $type) {
            $entries = SignatureAgentEntry::parse('agent1="https://' . $host . '"' . $type, true);

            $this->assertSame($origin === null, $entries === null, $type);
            if ($entries !== null && $type === '') {
                $this->assertSame('https://' . $origin . '/.well-known/http-message-signatures-directory', $entries[0]->keyUrl);
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function pathsAndQueries(): array
    {
        return [
            'every mark a path holds' => ["/a-._~!$&'()*+,;=:@/%7C//", true],
            'every mark a query holds' => ["/?a-._~!$&'()*+,;=:@/?%7c", true],
            'a fragment' => ['/a?b#c/?d', true],
            'a query with no path' => ['?a', true],
            'a long path' => ['/' . str_repeat('a%20/', 20000), true],
            'a vertical bar in the path' => ['/a|b', false],
            'a percent sign at the end' => ['/%', false],
            'a percent sign before other letters' => ['/a?b=%zz', false],
            'a backslash in the path' => ['/a\\\\b', false],
            'a quote in the query' => ['/?a=\\"b', false],
            'a bracket in the path' => ['/[a]', false],
            'a second number sign' => ['/#a#b', false],
            'a space' => ['/a b', false],
        ];
    }

    /**
     * @dataProvider pathsAndQueries
     */
    #[DataProvider('pathsAndQueries')]
    public function testAKeyOrCardAddressHoldsOnlyWhatAnAddressMay(string $rest, bool $read): void
    {
        foreach (['jwks_uri', 'cimd'] as $type) {
            $entries = SignatureAgentEntry::parse('agent1="https://keys.example' . $rest . '";type=' . $type, true);

            $this->assertSame($read, $entries !== null, $type);
        }
    }

    public function testAnAddressThatIsNotOneMakesTheRequestMalformedAndFetchesNothing(): void
    {
        foreach (['https://a..b' => '', 'https://[fe80::1%25eth0]' => '', 'https://keys.example/a|b' => ';type=jwks_uri'] as $address => $type) {
            $client = Harness::answering();
            $headers = Harness::signed(['signatureAgent' => $address, 'agentParameters' => $type]);

            $flowData = Harness::process(self::pipeline($this->element($client)), $headers);

            $this->assertSame(['Invalid', 'Malformed'], [Harness::status($flowData), Harness::reason($flowData)], $address);
            $this->assertSame([], $client->started);
        }
    }

    public function testATypeThatIsNeitherAStringNorATokenIsMalformed(): void
    {
        foreach ([';type', ';type=1', ';type=1.5', ';type=?0', ';type=:YWJj:', ';type=""'] as $parameters) {
            $headers = Harness::signed(['agentParameters' => $parameters]);

            $flowData = Harness::process(self::pipeline($this->element(Harness::answering())), $headers);

            $this->assertSame(['Invalid', 'Malformed'], [Harness::status($flowData), Harness::reason($flowData)], $parameters);
        }
        foreach (['', ';type=directory', ';type="directory"'] as $parameters) {
            $headers = Harness::signed(['agentParameters' => $parameters]);

            $flowData = Harness::process(self::pipeline($this->element(Harness::answering())), $headers);

            $this->assertSame('Verified', Harness::status($flowData), $parameters);
        }
    }

    public function testRequestsNamingManyAddressesWriteNoMoreThanTheLimitOfWarnings(): void
    {
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element(new FakeHttpClient())], $logger);
        for ($i = 0; $i < 1010; ++$i) {
            $flowData = Harness::process($pipeline, Harness::signed(['signatureAgent' => 'https://agent' . $i . '.example']));
            $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
        }

        $this->assertCount(1000, $logger->messages['warning'] ?? []);
        $this->assertCount(10, $logger->messages['debug'] ?? []);
    }

    /**
     * An address already warned of has a warning again after an hour, and
     * so does a new one after the limit was reached.
     */
    public function testTheAddressesWarnedOfAreForgottenAfterAnHour(): void
    {
        $levels = [];
        $fetcher = new DirectoryFetcher(
            fn (): float => $this->now,
            static function (string $level) use (&$levels): void {
                $levels[] = $level;
            }
        );
        $fail = static function (string $url) use ($fetcher): void {
            $fetch = $fetcher->fetch($url, 'jwks_uri');
            $fetch->current();
            $fetch->send(new HttpResponse(500, [], '', $url));
        };
        for ($i = 0; $i < 1000; ++$i) {
            $fail('https://agent' . $i . '.example');
        }
        $this->assertSame(['warning' => 1000], array_count_values($levels));

        $levels = [];
        $this->pass(60 * 60 - 60);
        $fail('https://agent0.example');
        $fail('https://new.example');
        $this->pass(60);
        $fail('https://agent0.example');
        $fail('https://new.example');
        $fail('https://agent0.example');

        $this->assertSame(['debug', 'debug', 'warning', 'warning', 'debug'], $levels);
    }

    /**
     * A key id already warned of, and a new one once 1,000 were, is logged
     * at debug level.
     */
    public function testASharedSecretNotWarnedOfIsLoggedAtDebugLevel(): void
    {
        $logger = self::keepingLogger();
        $client = new FakeHttpClient();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client)], $logger);
        $counts = function (int $agent) use ($logger, $client, $pipeline): array {
            $url = 'https://agent' . $agent . '.example/keys';
            $client->addDirectory($url, '{"keys":[{"kty":"oct","kid":"key' . $agent . '"}]}', 'application/json');
            $flowData = Harness::process($pipeline, Harness::signed([
                'signatureAgent' => $url,
                'agentParameters' => ';type=jwks_uri',
                'keyId' => 'key' . $agent,
                'algorithm' => 'hmac-sha256',
            ]));
            $this->assertSame('UnsupportedAlgorithm', Harness::reason($flowData));
            $result = [];
            foreach (['warning', 'debug'] as $level) {
                $result[] = count(array_filter($logger->messages[$level] ?? [], static fn (string $m): bool => strpos($m, 'shared secret algorithm') !== false));
            }

            return $result;
        };

        $this->assertSame([1, 0], $counts(0));
        $this->assertSame([1, 1], $counts(0));
        for ($i = 1; $i < 1000; ++$i) {
            $last = $counts($i);
        }
        $this->assertSame([1000, 1], $last);
        $this->assertSame([1000, 2], $counts(1000));
    }

    /**
     * Each key is kept in one size, however long the address or the key id
     * is, and two that differ only at the end stay apart.
     */
    public function testTheKeysWarnedOfAreKeptAsDigests(): void
    {
        $keys = (function (): array {
            foreach (['1', '2'] as $end) {
                $key = 'https://agent.example/' . str_repeat('a', 5000) . $end;
                $this->fetcher->failed($key, 'directory', 'the request was redirected');
                $this->logPending($key);
                $this->reportUnsupportedAlgorithm('hmac-sha256', $key);
            }
            $failures = (fn (): array => $this->failuresLogged)->call($this->fetcher);

            return array_map('array_keys', [$failures, $this->pendingLogged, $this->sharedSecretKeysLogged]);
        })->call($this->element(new FakeHttpClient()));

        $lengths = array_map(static fn (array $set): array => array_map('strlen', $set), $keys);
        $this->assertSame([[40, 40], [64, 64], [64, 64]], $lengths);
    }

    /**
     * A redirected fetch was tried, so it has a warning. No fetch is tried
     * for a directory carried in the header, so it is logged at debug level.
     */
    public function testTheLevelOfAFailureFollowsWhetherAFetchWasTried(): void
    {
        $redirected = new HttpResponse(
            200,
            ['content-type' => ['application/http-message-signatures-directory+json']],
            RequestSigner::directory(),
            'https://elsewhere.example/keys'
        );
        $inline = 'data:application/http-message-signatures-directory+json;base64,' . base64_encode('{');
        foreach ([
            ['warning', [], 'the request was redirected'],
            ['debug', ['signatureAgent' => $inline], 'the directory could not be read'],
        ] as [$level, $options, $reason]) {
            $logger = self::keepingLogger();
            $client = (new FakeHttpClient())->add(RequestSigner::DIRECTORY_URL, $redirected);
            $element = $this->element($client, ['AllowInlineDirectory' => true]);

            $flowData = Harness::process(Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger), Harness::signed($options));

            $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
            $this->assertSame([$level], array_keys($logger->messages));
            $this->assertCount(1, $logger->messages[$level]);
            $this->assertStringContainsString($reason, $logger->messages[$level][0]);
        }
    }

    public function testAKeyIdOfASharedSecretIsForgottenAfterAnHour(): void
    {
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, '{"keys":[{"kty":"oct","kid":"secret"}]}');

        $this->assertSame([1, 1, 2, 2], $this->warningsAcrossAnHour(
            $this->element($client),
            ['keyId' => 'secret', 'algorithm' => 'hmac-sha256'],
            'UnsupportedAlgorithm',
            'shared secret'
        ));
    }

    public function testASystemClockSetBackKeepsNoWarningOfASharedSecretBack(): void
    {
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, '{"keys":[{"kty":"oct","kid":"secret"}]}');

        $this->assertSame([1, 1, 2, 2], $this->warningsAcrossAnHour(
            $this->element($client),
            ['keyId' => 'secret', 'algorithm' => 'hmac-sha256'],
            'UnsupportedAlgorithm',
            'shared secret',
            24 * 60 * 60
        ));
    }

    public function testADirectoryWithATimeoutIsForgottenAfterAnHour(): void
    {
        $client = Harness::answering();
        $client->held = true;

        $this->assertSame([1, 1, 2, 2], $this->warningsAcrossAnHour(
            $this->element($client, ['WaitBudget' => 1, 'FetchTimeout' => 2 * 60 * 60 * 1000]),
            [],
            'DirectoryPending',
            'had not been fetched'
        ));
    }

    public function testASystemClockSetBackKeepsNoWarningOfATimeoutBack(): void
    {
        $client = Harness::answering();
        $client->held = true;

        $this->assertSame([1, 1, 2, 2], $this->warningsAcrossAnHour(
            $this->element($client, ['WaitBudget' => 1, 'FetchTimeout' => 2 * 60 * 60 * 1000]),
            [],
            'DirectoryPending',
            'had not been fetched',
            24 * 60 * 60
        ));
    }

    public function testASystemClockSetBackKeepsNoWarningOfAFailedFetchBack(): void
    {
        $levels = [];
        $fetcher = new DirectoryFetcher(
            fn (): float => $this->now,
            static function (string $level) use (&$levels): void {
                $levels[] = $level;
            }
        );
        foreach ([0, 60 * 60 - 60, 60] as $i => $seconds) {
            $this->pass($seconds);
            $fetch = $fetcher->fetch('https://agent.example', 'jwks_uri');
            $fetch->current();
            $fetch->send(new HttpResponse(500, [], '', 'https://agent.example'));
            if ($i === 0) {
                $this->now -= 24 * 60 * 60;
            }
        }

        $this->assertSame(['warning', 'debug', 'warning'], $levels);
    }

    /**
     * Whether a request or an agent card names the address, it has a
     * warning for each kind of document it is fetched as, and none when it
     * fails as the same kind again.
     */
    public function testAnAddressHasAWarningForEachKindOfDocument(): void
    {
        $levels = [];
        $fetcher = new DirectoryFetcher(
            fn (): float => $this->now,
            static function (string $level) use (&$levels): void {
                $levels[] = $level;
            }
        );
        $address = 'https://agent.example/a';
        $cardUrl = 'https://agent.example/card';
        $card = (string) json_encode(['client_id' => $cardUrl, 'client_name' => 'Agent', 'jwks_uri' => $address]);
        $level = static function (\Generator $fetch) use (&$levels, $cardUrl, $card): string {
            $levels = [];
            while ($fetch->valid()) {
                $url = $fetch->current()->url;
                $fetch->send($url === $cardUrl
                    ? new HttpResponse(200, ['content-type' => ['application/json']], $card, $url)
                    : new HttpResponse(500, [], '', $url));
            }

            return implode(' ', $levels);
        };

        $this->assertSame(
            ['warning', 'debug', 'warning', 'debug', 'warning', 'debug', 'debug'],
            [
                $level($fetcher->fetch($address, 'directory')),
                $level($fetcher->fetch($address, 'directory')),
                $level($fetcher->fetch($cardUrl, 'cimd')),
                $level($fetcher->fetch($address, 'jwks_uri')),
                $level($fetcher->fetch($address, 'cimd')),
                $level($fetcher->fetch($address, 'cimd')),
                $level($fetcher->fetch($address, 'directory')),
            ]
        );
    }

    /**
     * Moves both the system clock and the time hrtime gives.
     */
    private function pass(float $seconds): void
    {
        $this->now += $seconds;
        ElapsedTime::advance($seconds);
    }

    /**
     * Sets the system time forward, or back where the seconds are negative.
     */
    private function setSystemTime(float $seconds): void
    {
        $this->now += $seconds;
        ElapsedTime::setSystemTime($seconds);
    }

    /**
     * How many warnings with the text there are after a request, after
     * another a minute before the hour ends, and after each of two at its
     * end. The system clock is set back by the seconds given after the first.
     *
     * @param array<string, mixed> $options
     * @return array<int>
     */
    private function warningsAcrossAnHour(AgentSignatureElement $element, array $options, string $reason, string $text, int $setBack = 0): array
    {
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);
        $counts = [];
        foreach ([0, 60 * 60 - 60, 60, 0] as $i => $seconds) {
            $this->now -= $i === 1 ? $setBack : 0;
            $this->pass($seconds);
            $flowData = Harness::process($pipeline, Harness::signed($options + [
                'created' => (string) (int) $this->now,
                'expires' => (string) (int) ($this->now + 60),
            ]));
            $this->assertSame($reason, Harness::reason($flowData));
            $counts[] = count(array_filter($logger->messages['warning'] ?? [], static fn (string $m): bool => strpos($m, $text) !== false));
        }

        return $counts;
    }

    /**
     * A refused address takes no place among those warned of, so a fetch
     * that is tried and fails after many of them still has a warning.
     */
    public function testAnAddressTheElementRefusesWritesNoWarning(): void
    {
        $logger = self::keepingLogger();
        $client = new FakeHttpClient();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client)], $logger);
        for ($i = 0; $i < 1010; ++$i) {
            $flowData = Harness::process($pipeline, Harness::signed([
                'signatureAgent' => sprintf('https://10.0.%d.%d', intdiv($i, 256), $i % 256),
                'agentParameters' => $i % 2 === 0 ? '' : ';type=cimd',
            ]));
            $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
        }

        $this->assertSame([], $logger->messages['warning'] ?? []);
        $this->assertCount(1010, $logger->messages['debug'] ?? []);
        $this->assertSame([], $client->started);

        Harness::process($pipeline, Harness::signed());

        $this->assertCount(1, $logger->messages['warning'] ?? []);
    }

    /**
     * The client gives the reason for a name whose addresses are all
     * refused. Any other reason is a fetch that was tried.
     */
    public function testANameWithOnlyRefusedAddressesWritesNoWarning(): void
    {
        foreach (['', ';type=cimd'] as $type) {
            foreach ([CurlHttpClient::REFUSED_ADDRESS => 0, 'the connection failed' => 1] as $reason => $warnings) {
                $logger = self::keepingLogger();
                $client = new FakeHttpClient();
                $client->startFails = $reason;
                $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client)], $logger);

                Harness::process($pipeline, Harness::signed(['agentParameters' => $type]));

                $this->assertCount($warnings, $logger->messages['warning'] ?? [], $reason . $type);
                $this->assertCount(1 - $warnings, $logger->messages['debug'] ?? [], $reason . $type);
            }
        }
    }

    public function testAFetchThatRunsOutOfTimeWritesAWarning(): void
    {
        $logger = self::keepingLogger();
        $client = Harness::answering();
        $client->startMs = 300;
        $client->held = true;
        $element = $this->element($client, ['WaitBudget' => 3000, 'FetchTimeout' => 500]);

        $flowData = Harness::process(Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger), Harness::signed());

        $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
        $this->assertCount(1, $logger->messages['warning'] ?? []);
        $this->assertStringContainsString("'" . RequestSigner::DIRECTORY_URL . "' could not be read because the fetch took longer than 500ms", $logger->messages['warning'][0]);
    }

    public function testACardWhoseKeysRunOutOfTimeWritesTheWarningOfTheKeys(): void
    {
        $logger = self::keepingLogger();
        $cardUrl = 'https://agent.example/card';
        $keysUrl = 'https://agent.example/keys';
        $card = ['client_id' => $cardUrl, 'client_name' => 'Agent', 'jwks_uri' => $keysUrl];
        $client = (new FakeHttpClient())->addDirectory($cardUrl, (string) json_encode($card), 'application/json');
        $client->heldUrls = [$keysUrl];
        // Starting the requests uses up the fetch's time, so it ends before
        // the time limit of the request it is on.
        $client->startMs = 600;
        $element = $this->element($client, ['WaitBudget' => 5000, 'FetchTimeout' => 1000]);
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        // A request that names the keys itself fetches them as the same type,
        // so it has no warning of its own.
        foreach ([$cardUrl => ';type=cimd', $keysUrl => ';type=jwks_uri'] as $url => $type) {
            $flowData = Harness::process($pipeline, Harness::signed(['signatureAgent' => $url, 'agentParameters' => $type]));

            $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
            $this->assertCount(1, $logger->messages['warning'] ?? []);
            $this->assertStringContainsString("'" . $keysUrl . "' could not be read because the fetch took longer than 1000ms", $logger->messages['warning'][0]);
        }
    }

    /**
     * A fetch is not tried where its time is up before its request is sent,
     * so it is logged at debug level and the address keeps its warning. One
     * whose request uses all the time as it starts was tried, so it has its
     * warning.
     */
    public function testAFetchWithNoTimeLeftWritesNoWarning(): void
    {
        ElapsedTime::stop();
        $cardUrl = 'https://agent.example/card';
        $keysUrl = 'https://agent.example/keys';
        $card = ['client_id' => $cardUrl, 'client_name' => 'Agent', 'jwks_uri' => $keysUrl];
        // The first has no time at all, and the second uses it all to start
        // the request for the card.
        foreach ([[0, 0, [], 'debug', 'warning'], [150, 100, [$cardUrl], 'warning', 'debug']] as [$startMs, $timeout, $started, $level, $other]) {
            $logger = self::keepingLogger();
            $client = (new FakeHttpClient())->addDirectory($cardUrl, (string) json_encode($card), 'application/json');
            $client->startMs = $startMs;
            $element = $this->element($client, ['WaitBudget' => 1000, 'FetchTimeout' => $timeout]);
            $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

            $flowData = Harness::process($pipeline, Harness::signed(['signatureAgent' => $cardUrl, 'agentParameters' => ';type=cimd']));

            $this->assertSame('DirectoryUnavailable', Harness::reason($flowData));
            $this->assertSame([], $logger->messages[$other] ?? []);
            $this->assertCount(1, $logger->messages[$level] ?? []);
            $this->assertStringContainsString("'" . $cardUrl . "' could not be read because the fetch took longer than " . $timeout . 'ms', $logger->messages[$level][0]);
            $this->assertSame($started, $client->started);
        }
    }

    public function testAnAddressThatFailsAgainWritesNoSecondWarning(): void
    {
        foreach (['', ';type=cimd'] as $type) {
            $logger = self::keepingLogger();
            $client = new FakeHttpClient();
            $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client, ['NegativeCacheLifetime' => 0])], $logger);
            $headers = Harness::signed(['agentParameters' => $type]);

            Harness::process($pipeline, $headers);
            $this->now += 1;
            Harness::process($pipeline, $headers);

            $this->assertCount(2, $client->started);
            $this->assertCount(1, $logger->messages['warning'] ?? []);
            $this->assertStringContainsString('The key directory at', $logger->messages['warning'][0]);
            $this->assertStringContainsString('the response status was 404', $logger->messages['warning'][0]);
            $this->assertSame($logger->messages['warning'], $logger->messages['debug'] ?? []);
        }
    }

    public function testAWarningHoldsWhatWasSentOnOneLineAndCutShort(): void
    {
        $logger = self::keepingLogger();
        $url = "https://keys.example/'" . str_repeat('a', 5000);
        $client = (new FakeHttpClient())->addDirectory($url, '{}', "text/a\nb\\" . str_repeat('c', 5000));
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client)], $logger);

        Harness::process($pipeline, Harness::signed(['signatureAgent' => $url, 'agentParameters' => ';type=jwks_uri']));

        $this->assertCount(1, $logger->messages['warning'] ?? []);
        $message = $logger->messages['warning'][0];
        $this->assertStringContainsString("'https://keys.example/\\x27" . str_repeat('a', 175) . "...'", $message);
        $this->assertStringContainsString("the media type was 'text/a\\x0ab\\\\ccc", $message);
        $this->assertStringNotContainsString("\n", $message);
        $this->assertLessThan(700, strlen($message));
    }

    public function testAnAddressIsWrittenWithItsQuoteLineFeedAndBackslashEscaped(): void
    {
        $messages = [];
        $fetcher = new DirectoryFetcher(
            static fn (): float => (float) Harness::NOW,
            static function (string $level, string $message) use (&$messages): void {
                $messages[] = [$level, $message];
            }
        );
        $address = "https://10.0.0.1/x' could not be read. FAKE\n\\";

        for ($i = 0; $i < 2; ++$i) {
            $this->assertFalse($fetcher->fetch($address, 'jwks_uri')->valid());
        }

        $this->assertSame(['debug', 'debug'], array_column($messages, 0));
        $this->assertStringStartsWith(
            "The key directory at 'https://10.0.0.1/x\\x27 could not be read. FAKE\\x0a\\\\' could not be read because ",
            $messages[0][1]
        );
    }

    public function testARegistryThatCannotBeReadHasAWarningWithItsAddress(): void
    {
        $logger = self::keepingLogger();
        $client = Harness::answering()->addStatus('https://registry.example/list', 500);
        $element = $this->element($client, ['Registry' => 'https://registry.example/list']);

        Harness::process(Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger), Harness::signed());

        $this->assertCount(1, $logger->messages['warning'] ?? []);
        $this->assertStringContainsString("'https://registry.example/list'", $logger->messages['warning'][0]);
    }

    /**
     * Each card a registry lists that can't be read has a warning once an
     * hour, and each read of the registry ends with one that gives how many
     * there were.
     */
    public function testARegistryReadEndsWithTheNumberOfCardsNotRead(): void
    {
        $client = self::registry(['good1', 'good2', 'bad1', 'bad2', 'bad3'], ['good1', 'good2']);
        $element = $this->element($client, ['Registry' => self::REGISTRY]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);
        $closing = "3 of the 5 agent cards in the registry at '" . self::REGISTRY . "' could not be read.";
        foreach ([[3, 0, 1], [3, 3, 2]] as [$warned, $debug, $closed]) {
            self::readRegistries($element, $pipeline);

            $this->assertCount($warned, self::cardLines($logger, 'warning'));
            $this->assertCount($debug, self::cardLines($logger, 'debug'));
            $this->assertSame($closed, count(array_keys($logger->messages['warning'] ?? [], $closing, true)));
            $this->assertCount($warned + $closed, $logger->messages['warning'] ?? []);
        }
    }

    /**
     * Of cards that name the same keys, the first one listed stands, in the
     * order of the registries and of the cards in each, while the read goes
     * on and after it. Each of the others in a registry has a debug line.
     */
    public function testTheFirstOfTwoCardsForTheSameKeysStands(): void
    {
        $url = static fn (string $name): string => 'https://' . $name . '.example/card';
        $second = 'https://second.example/list';
        $client = self::registry(['first', 'same'], [])
            ->add($second, new HttpResponse(200, ['content-type' => ['text/plain']], $url('later'), $second));
        foreach (['first', 'same', 'later'] as $name) {
            $client->addDirectory($url($name), (string) json_encode([
                'client_id' => $url($name), 'client_name' => $name, 'jwks_uri' => RequestSigner::DIRECTORY_URL,
            ]), 'application/json');
        }
        // With no wait budget each request reads one document.
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $second], 'WaitBudget' => 0]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        $names = [];
        for ($i = 0; $i < 10; $i++) {
            $name = Harness::process($pipeline, Harness::signed())->get('agent-signature')->get('AgentSignatureName');
            $names[] = $name->hasValue ? $name->value : null;
        }
        // A request that finds its card carries no read on, so the rest is
        // read for keys that no card names.
        self::finishReads($element);
        $names[] = Harness::process($pipeline, Harness::signed())->get('agent-signature')->get('AgentSignatureName')->value;

        $this->assertContains('first', $names);
        $this->assertSame([], array_diff(array_filter($names), ['first']));
        $ignored = array_values(array_filter(self::cardLines($logger, 'debug'), static fn (string $m): bool => strpos($m, 'is ignored') !== false));
        $this->assertSame(array_map(
            static fn (string $name): string => sprintf(Messages::LOG_CARD_IGNORED, $url($name), $url('first')),
            ['same']
        ), $ignored);
        $this->assertSame([], $logger->messages['warning'] ?? []);
    }

    /**
     * A card that is listed again in the same registry is fetched once in its
     * read and counts once, whether or not it could be read. Another registry
     * that lists it fetches it in a read of its own.
     */
    public function testACardThatIsListedTwiceIsFetchedOnce(): void
    {
        $url = static fn (string $name): string => 'https://' . $name . '.example/card';
        $second = 'https://second.example/list';
        $client = self::registry(['good', 'bad', 'good', 'bad'], ['good'])
            ->add($second, new HttpResponse(200, ['content-type' => ['text/plain']], implode("\n", array_map($url, ['bad', 'good', 'gone'])), $second));
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $second]]);
        $logger = self::keepingLogger();

        self::readRegistries($element, Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger));

        $started = array_count_values($client->started);
        foreach (['good' => 2, 'bad' => 2, 'gone' => 1] as $name => $times) {
            $this->assertSame($times, $started[$url($name)] ?? 0, $name);
        }
        // The two reads share what they warned of.
        $this->assertCount(2, self::cardLines($logger, 'warning'));
        $this->assertCount(1, self::cardLines($logger, 'debug'));
        $this->assertSame([
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 1, 2, self::REGISTRY),
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 2, 3, $second),
        ], array_values(array_filter($logger->messages['warning'], static fn (string $m): bool => strpos($m, 'agent cards in the registry') !== false)));
    }

    public function testARegistryWithEveryCardReadHasNoWarning(): void
    {
        $client = self::registry(['good1', 'good2'], ['good1', 'good2']);
        $element = $this->element($client, ['Registry' => self::REGISTRY]);
        $logger = self::keepingLogger();

        self::readRegistries($element, Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger));

        $this->assertContains('https://good2.example/card', $client->started);
        $this->assertSame([], $logger->messages['warning'] ?? []);
    }

    /**
     * A registry with a line of each kind. A card counts where it was read,
     * where its name has only addresses the element refuses, where it used
     * its time limit, and where it answered with an error. An address refused
     * as it is written and a comment do not count. The cards are read one
     * after another, so none can fail to start because too many fetches are
     * running.
     */
    public function testTheCardsNotReadAreCountedByKindOfLine(): void
    {
        ElapsedTime::stop();
        $card = static fn (string $name): string => 'https://' . $name . '.example/card';
        $client = self::registry(['good', 'refused', 'slow', 'missing'], ['good'], "# cards\n\nhttps://10.0.0.1/card\n");
        $client->add($card('refused'), HttpResponse::failed($card('refused'), CurlHttpClient::REFUSED_ADDRESS));
        $client->heldUrls = [$card('slow')];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 5000, 'FetchTimeout' => 1000]);
        $logger = self::keepingLogger();

        self::readRegistries($element, Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger));

        $this->assertSame([
            sprintf(Messages::LOG_CARD_FETCH_FAILED, $card('slow'), 'the fetch took longer than 1000ms'),
            sprintf(Messages::LOG_CARD_FETCH_FAILED, $card('missing'), 'the response status was 404'),
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 3, 4, self::REGISTRY),
        ], $logger->messages['warning'] ?? []);
        $this->assertCount(1, self::cardLines($logger, 'debug'));
        $this->assertStringContainsString("'" . $card('refused') . "'", self::cardLines($logger, 'debug')[0]);
    }

    /**
     * Each registry has the time limit to itself, so two that use it, each
     * with a warning of its own, leave the one after them to be read.
     */
    public function testARegistryThatUsesItsTimeLimitLeavesTheNextToBeRead(): void
    {
        ElapsedTime::stop();
        $second = 'https://second.example/list';
        $third = 'https://third.example/list';
        $client = self::registry([], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->add($third, new HttpResponse(200, ['content-type' => ['text/plain']], self::LISTED, $third));
        $client->heldUrls = [self::REGISTRY, $second];
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $second, $third], 'WaitBudget' => 5000, 'FetchTimeout' => 500]);
        $logger = self::keepingLogger();

        $this->assertTrue(self::hasCard(Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger)));

        $this->assertSame([
            sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, self::REGISTRY, 'the fetch took longer than 500ms'),
            sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, $second, 'the fetch took longer than 500ms'),
        ], $logger->messages['warning'] ?? []);
    }

    /**
     * One card that uses its time limit leaves the cards after it to be read.
     */
    public function testASlowCardLeavesTheCardsAfterItToBeRead(): void
    {
        ElapsedTime::stop();
        $slow = 'https://slow.example/card';
        $client = self::registry(['slow', 'good', 'listed'], ['good'])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->heldUrls = [$slow];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 5000, 'FetchTimeout' => 1000]);
        $logger = self::keepingLogger();

        $this->assertTrue(self::hasCard(Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger)));

        $this->assertSame(1, self::timesStarted($client, 'https://good.example/card'));
        $this->assertSame([
            sprintf(Messages::LOG_CARD_FETCH_FAILED, $slow, 'the fetch took longer than 1000ms'),
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 1, 3, self::REGISTRY),
        ], $logger->messages['warning'] ?? []);
    }

    /**
     * A key directory that a client gives back after the time limit is a
     * failed fetch, for the request that waited on it and for the next, and
     * one given back before the limit is used.
     *
     * @dataProvider answersAroundTheLimit
     */
    #[DataProvider('answersAroundTheLimit')]
    public function testAKeyDirectoryThatAnswersAfterTheTimeLimitIsNotUsed(int $blocksMs, int $timeoutMs, bool $used): void
    {
        $client = Harness::answering();
        $client->blocksMs = [RequestSigner::DIRECTORY_URL => $blocksMs];
        $element = $this->element($client, ['WaitBudget' => 5000, 'FetchTimeout' => $timeoutMs]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        foreach (['first', 'second'] as $request) {
            $data = Harness::process($pipeline, Harness::signed())->get('agent-signature');
            $this->assertSame($used ? 'Verified' : 'Unverified', $data->get('AgentSignature')->value, "The $request request");
            $this->assertSame($used ? 'Verified' : 'DirectoryUnavailable', $data->get('AgentSignatureReason')->value, "The $request request");
        }
        $this->assertSame([RequestSigner::DIRECTORY_URL], $client->started);
        $warnings = $logger->messages['warning'] ?? [];
        $this->assertCount($used ? 0 : 1, $warnings);
        if (!$used) {
            $this->assertStringContainsString("'" . RequestSigner::DIRECTORY_URL . "' could not be read because the fetch took longer than {$timeoutMs}ms.", $warnings[0]);
        }
    }

    /**
     * An agent card in a registry that a client gives back after the time
     * limit is left out, for the request that waited on it and for the next,
     * and counts as not read. One given back before the limit is used.
     *
     * @dataProvider answersAroundTheLimit
     */
    #[DataProvider('answersAroundTheLimit')]
    public function testACardThatAnswersAfterTheTimeLimitIsLeftOut(int $blocksMs, int $timeoutMs, bool $used): void
    {
        ElapsedTime::stop();
        $cardUrl = 'https://listed.example/card';
        $client = self::registry(['good'], ['good'], $cardUrl . "\n");
        $client->addDirectory($cardUrl, (string) json_encode([
            'client_id' => $cardUrl, 'client_name' => 'Listed Agent', 'jwks_uri' => RequestSigner::DIRECTORY_URL,
        ]), 'application/json');
        $client->blocksMs = [$cardUrl => $blocksMs];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 5000, 'FetchTimeout' => $timeoutMs]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        foreach (['first', 'second'] as $request) {
            $data = Harness::process($pipeline, Harness::signed())->get('agent-signature');
            $this->assertSame('Verified', $data->get('AgentSignature')->value);
            $this->assertSame($used, $data->get('AgentSignatureName')->hasValue, "The $request request");
        }
        $warnings = $logger->messages['warning'] ?? [];
        $this->assertCount($used ? 0 : 2, $warnings);
        if (!$used) {
            $this->assertStringContainsString("The agent card at '" . $cardUrl . "' could not be read because the fetch took longer than {$timeoutMs}ms.", $warnings[0]);
            $this->assertSame("1 of the 2 agent cards in the registry at '" . self::REGISTRY . "' could not be read.", $warnings[1]);
        }
    }

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function answersAroundTheLimit(): array
    {
        return [
            'before the limit' => [600, 1500, true],
            'after the limit' => [600, 200, false],
        ];
    }

    /**
     * A registry whose documents each take 200 ms, more in all than one
     * request waits, is read by requests 10 s apart, longer than the fetch
     * timeout. Each document is fetched once, and there is no warning.
     */
    public function testAHealthyRegistryIsReadByRequestsFarApart(): void
    {
        ElapsedTime::stop();
        $client = self::registry(['good1', 'good2', 'listed'], ['good1', 'good2'])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $documents = [self::REGISTRY, 'https://good1.example/card', 'https://good2.example/card', self::LISTED];
        $client->needsMsOf = array_fill_keys($documents, 200);
        $element = $this->element($client, ['Registry' => self::REGISTRY]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        // Each request waits 350 ms, so three of them wait for the 800 ms.
        foreach ([false, false, true] as $i => $hasCard) {
            $this->assertSame($hasCard, self::hasCard($pipeline), 'Request ' . ($i + 1));
            ElapsedTime::advance(10);
        }

        $this->assertSame(array_merge([RequestSigner::DIRECTORY_URL], $documents), $client->started);
        $this->assertSame([], $logger->messages['warning'] ?? []);
    }

    /**
     * A read of the registries that a request leaves unfinished goes on with
     * the next request, 10 s later, from the document it stopped on. Nothing
     * is asked for twice, and what failed before it has no second warning.
     *
     * @dataProvider readsLeftUnfinished
     */
    #[DataProvider('readsLeftUnfinished')]
    public function testARegistryReadLeftUnfinishedGoesOnWhereItStopped(string $slow): void
    {
        ElapsedTime::stop();
        $failing = 'https://failing.example/list';
        $client = self::registry(['good', 'listed'], ['good'])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->heldUrls = [$slow];
        $element = $this->element($client, ['Registry' => [$failing, self::REGISTRY]]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        $this->assertFalse(self::hasCard($pipeline));
        ElapsedTime::advance(10);
        $client->heldUrls = [];
        $this->assertTrue(self::hasCard($pipeline));

        $this->assertSame([RequestSigner::DIRECTORY_URL, $failing, self::REGISTRY, 'https://good.example/card', self::LISTED], $client->started);
        $this->assertSame([sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, $failing, 'the response status was 404')], $logger->messages['warning'] ?? []);
    }

    /**
     * @return array<string, array<string>>
     */
    public static function readsLeftUnfinished(): array
    {
        return ['on the registry after one that fails' => [self::REGISTRY], 'on the second card' => [self::LISTED]];
    }

    /**
     * A registry or card counts as failed, with its one line, once requests
     * have waited on it for the fetch timeout between them. The request that
     * uses the last of that time goes on with what comes after it.
     *
     * @dataProvider documentsThatDoNotAnswer
     * @param array<string> $lines
     */
    #[DataProvider('documentsThatDoNotAnswer')]
    public function testADocumentWaitedOnForTheFetchTimeoutCountsAsFailed(string $slow, array $lines): void
    {
        ElapsedTime::stop();
        $last = 'https://last.example/list';
        $client = self::registry(['slow'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->add($last, new HttpResponse(200, ['content-type' => ['text/plain']], self::LISTED, $last));
        $client->heldUrls = [$slow];
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $last], 'WaitBudget' => 400, 'FetchTimeout' => 1000]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        foreach (['first', 'second'] as $request) {
            $this->assertFalse(self::hasCard($pipeline), "The $request request");
            $this->assertSame([], $logger->messages['warning'] ?? [], "The $request request");
            ElapsedTime::advance(10);
        }
        $this->assertTrue(self::hasCard($pipeline));

        $this->assertSame($lines, $logger->messages['warning'] ?? []);
        foreach ([$slow, $last, self::LISTED] as $url) {
            $this->assertSame(1, self::timesStarted($client, $url), $url);
        }

        // The read has ended, so an agent with no card starts nothing.
        $other = 'https://other.example';
        $client->addDirectory($other . '/.well-known/http-message-signatures-directory', RequestSigner::directory());
        $started = count($client->started);
        $this->assertFalse(self::hasCard($pipeline, $other));
        $this->assertCount($started + 1, $client->started);
    }

    /**
     * @return array<string, array{string, array<string>}>
     */
    public static function documentsThatDoNotAnswer(): array
    {
        $card = 'https://slow.example/card';
        $reason = 'the fetch took longer than 1000ms';

        return [
            'a registry' => [self::REGISTRY, [sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, self::REGISTRY, $reason)]],
            'a card' => [$card, [
                sprintf(Messages::LOG_CARD_FETCH_FAILED, $card, $reason),
                sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 1, 1, self::REGISTRY),
            ]],
        ];
    }

    /**
     * A registry that takes five requests, 10 s apart, to answer is read
     * where it needs less than the fetch timeout, and otherwise fails with
     * one warning. It is asked for once either way, and nothing is waited on
     * after that.
     *
     * @dataProvider slowRegistries
     */
    #[DataProvider('slowRegistries')]
    public function testARegistryIsWaitedOnAcrossFiveRequests(int $needsMs, bool $read): void
    {
        ElapsedTime::stop();
        $client = self::registry(['listed'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->needsMsOf = [self::REGISTRY => $needsMs];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 400, 'FetchTimeout' => 2000]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        for ($request = 1; $request <= 4; ++$request) {
            $this->assertFalse(self::hasCard($pipeline), "Request $request");
            $this->assertSame([], $logger->messages['warning'] ?? [], "Request $request");
            ElapsedTime::advance(10);
        }
        $this->assertSame($read, self::hasCard($pipeline));
        $waits = $client->waits;
        ElapsedTime::advance(10);
        $this->assertSame($read, self::hasCard($pipeline));

        $this->assertSame($waits, $client->waits);
        $this->assertSame(array_merge([RequestSigner::DIRECTORY_URL, self::REGISTRY], $read ? [self::LISTED] : []), $client->started);
        $this->assertSame($read ? [] : [sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, self::REGISTRY, 'the fetch took longer than 2000ms')], $logger->messages['warning'] ?? []);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function slowRegistries(): array
    {
        return ['answers within the fetch timeout' => [1900, true], 'answers after it' => [2100, false]];
    }

    /**
     * A registry or card whose connection the server closes between two
     * requests has failed, with its usual warning. It isn't asked for again,
     * and the read goes on.
     *
     * @dataProvider connectionsClosed
     * @param array<string> $lines
     */
    #[DataProvider('connectionsClosed')]
    public function testAConnectionClosedBetweenRequestsIsAFailure(string $closed, array $lines): void
    {
        ElapsedTime::stop();
        $last = 'https://last.example/list';
        $client = self::registry(['closed'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->add($last, new HttpResponse(200, ['content-type' => ['text/plain']], self::LISTED, $last));
        $client->needsMsOf = [$closed => 1000];
        $client->closes = [$closed];
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $last]]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        $this->assertFalse(self::hasCard($pipeline));
        ElapsedTime::advance(10);
        $this->assertTrue(self::hasCard($pipeline));

        $this->assertSame(1, self::timesStarted($client, $closed));
        $this->assertSame($lines, $logger->messages['warning'] ?? []);
    }

    /**
     * @return array<string, array{string, array<string>}>
     */
    public static function connectionsClosed(): array
    {
        $card = 'https://closed.example/card';
        $reason = DirectoryFetcher::FAILED;

        return [
            'a registry' => [self::REGISTRY, [sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, self::REGISTRY, $reason)]],
            'a card' => [$card, [
                sprintf(Messages::LOG_CARD_FETCH_FAILED, $card, $reason),
                sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 1, 1, self::REGISTRY),
            ]],
        ];
    }

    /**
     * A card whose request the client throws on as it starts has failed. Where the first of two uses the rest of the
     * request's wait budget, the second waits for the next request, 10 s
     * later, and is asked for once.
     */
    public function testCardsTheClientThrowsOnKeepTheirReasonAcrossRequests(): void
    {
        ElapsedTime::stop();
        $answering = self::registry(['first', 'second', 'listed'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client = new class ($answering) implements HttpClient {
            private FakeHttpClient $answering;

            public function __construct(FakeHttpClient $answering)
            {
                $this->answering = $answering;
            }

            public function start(string $url, array $headers, int $maxBytes, int $timeoutMs): HttpTransfer
            {
                if ($url === 'https://first.example/card' || $url === 'https://second.example/card') {
                    $this->answering->started[] = $url;
                    ElapsedTime::advanceMs($url === 'https://first.example/card' ? 400 : 0);

                    throw new \RuntimeException('the client failed');
                }

                return $this->answering->start($url, $headers, $maxBytes, $timeoutMs);
            }
        };
        $element = $this->element($answering, ['HttpClient' => $client, 'Registry' => self::REGISTRY]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        $this->assertFalse(self::hasCard($pipeline));
        $this->assertCount(1, $logger->messages['warning'] ?? []);
        $this->assertSame(0, self::timesStarted($answering, 'https://second.example/card'));
        ElapsedTime::advance(10);
        $this->assertTrue(self::hasCard($pipeline));

        $this->assertSame(1, self::timesStarted($answering, 'https://second.example/card'));
        $this->assertSame([
            sprintf(Messages::LOG_CARD_FETCH_FAILED, 'https://first.example/card', DirectoryFetcher::FAILED),
            sprintf(Messages::LOG_CARD_FETCH_FAILED, 'https://second.example/card', DirectoryFetcher::FAILED),
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 2, 3, self::REGISTRY),
        ], $logger->messages['warning'] ?? []);
    }

    /**
     * A card that uses its time limit in the second request that waits on it,
     * 10 s after the first, leaves the rest of the read to go on there. The
     * closing count has only the card that failed, and the registry after it
     * has its own line.
     */
    public function testTheReadGoesOnPastACardThatFailsAfterAPause(): void
    {
        ElapsedTime::stop();
        $slow = 'https://slow.example/card';
        $last = 'https://last.example/list';
        $client = self::registry(['good', 'slow', 'listed'], ['good'])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->heldUrls = [$slow];
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $last], 'WaitBudget' => 400, 'FetchTimeout' => 600]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        $this->assertFalse(self::hasCard($pipeline));
        ElapsedTime::advance(10);
        $this->assertTrue(self::hasCard($pipeline));
        self::finishReads($element);

        $this->assertSame([
            sprintf(Messages::LOG_CARD_FETCH_FAILED, $slow, 'the fetch took longer than 600ms'),
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 1, 3, self::REGISTRY),
            sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, $last, 'the response status was 404'),
        ], $logger->messages['warning'] ?? []);
        $this->assertSame(array_unique($client->started), $client->started);
    }

    /**
     * A request starts no registry or card once its wait budget is used, even
     * where the client pays no heed to the time it is given. The next request
     * starts the one that comes next.
     */
    public function testARequestStartsNoCardAfterItsWaitBudget(): void
    {
        ElapsedTime::stop();
        $client = self::registry(['good1', 'good2', 'listed'], ['good1', 'good2'])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->blocksMs = array_fill_keys([self::REGISTRY, 'https://good1.example/card', 'https://good2.example/card', self::LISTED], 300);
        $element = $this->element($client, ['Registry' => self::REGISTRY]);
        $pipeline = self::pipeline($element);

        $this->assertFalse(self::hasCard($pipeline));
        $this->assertSame([RequestSigner::DIRECTORY_URL, self::REGISTRY, 'https://good1.example/card'], $client->started);
        ElapsedTime::advance(10);
        $this->assertTrue(self::hasCard($pipeline));
        $this->assertSame(1, self::timesStarted($client, 'https://good2.example/card'));
    }

    /**
     * A request waits only until its card has been read, and one whose card
     * has been read starts none of the rest, however much later.
     */
    public function testACardAlreadyReadIsGivenWithoutAWait(): void
    {
        ElapsedTime::stop();
        $client = self::registry(['slow'], [], self::LISTED . "\n")->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->heldUrls = ['https://slow.example/card'];
        $element = $this->element($client, ['Registry' => self::REGISTRY]);
        $pipeline = self::pipeline($element);

        $this->assertTrue(self::hasCard($pipeline));
        $this->assertNotContains('https://slow.example/card', $client->started);
        $started = $client->started;
        $waits = $client->waits;
        $this->assertTrue(self::hasCard($pipeline));
        ElapsedTime::advance(10);
        $this->assertTrue(self::hasCard($pipeline));

        $this->assertSame($started, $client->started);
        $this->assertSame($waits, $client->waits);
    }

    /**
     * A request whose key directory used all of its wait budget doesn't
     * start the read of the registries, and leaves one that has started as
     * it is.
     */
    public function testARequestWithNoTimeLeftLeavesTheRegistryRead(): void
    {
        ElapsedTime::stop();
        $client = self::registry(['listed'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $agents = ['https://slow1.example', 'https://slow2.example'];
        foreach ($agents as $agent) {
            $directory = $agent . '/.well-known/http-message-signatures-directory';
            $client->addDirectory($directory, RequestSigner::directory());
            $client->blocksMs[$directory] = 400;
        }
        $client->needsMsOf = [self::REGISTRY => 500];
        $element = $this->element($client, ['Registry' => self::REGISTRY]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        $this->assertFalse(self::hasCard($pipeline, $agents[0]));
        $this->assertSame(0, self::timesStarted($client, self::REGISTRY));
        $this->assertFalse(self::hasCard($pipeline));
        ElapsedTime::advance(10);
        $waits = $client->waits;
        $this->assertFalse(self::hasCard($pipeline, $agents[1]));
        $this->assertSame($waits + 1, $client->waits);
        $this->assertTrue(self::hasCard($pipeline));
        $this->assertSame(1, self::timesStarted($client, self::REGISTRY));
        $this->assertSame([], $logger->messages['warning'] ?? []);
    }

    /**
     * With no wait budget each request still takes the read of the
     * registries on, by what has answered.
     */
    public function testTheRegistriesAreReadWithNoWaitBudget(): void
    {
        ElapsedTime::stop();
        $client = self::registry(['listed'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $pipeline = self::pipeline($this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 0]));

        $this->assertFalse(self::hasCard($pipeline));
        ElapsedTime::advance(10);
        $this->assertTrue(self::hasCard($pipeline));
        $this->assertSame(1, self::timesStarted($client, self::REGISTRY));
    }

    /**
     * With no wait budget, a registry or card that never answers fails with
     * its warning, and the read goes on with the one after it. The time
     * between two requests counts, up to a twentieth of the fetch timeout, so
     * it takes 20 requests after the first where they are far apart, and the
     * fetch timeout where they are not.
     *
     * @dataProvider deadDocumentsWithNoWaitBudget
     * @param array<string> $lines
     */
    #[DataProvider('deadDocumentsWithNoWaitBudget')]
    public function testADocumentThatNeverAnswersFailsWithNoWaitBudget(string $dead, array $lines, int $apartMs, int $requests): void
    {
        ElapsedTime::stop();
        $last = 'https://last.example/list';
        $client = self::registry(['dead'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->add($last, new HttpResponse(200, ['content-type' => ['text/plain']], self::LISTED, $last));
        $client->heldUrls = [$dead];
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $last], 'WaitBudget' => 0, 'FetchTimeout' => 1000]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        for ($i = 0; self::timesStarted($client, $dead) === 0 && $i < 5; ++$i) {
            $this->assertFalse(self::hasCard($pipeline));
        }
        for ($i = 2; $i < $requests; ++$i) {
            ElapsedTime::advanceMs($apartMs);
            $this->assertFalse(self::hasCard($pipeline));
        }
        $this->assertSame([], $logger->messages['warning'] ?? [], 'One request before the limit');
        ElapsedTime::advanceMs($apartMs);
        $this->assertFalse(self::hasCard($pipeline));
        $this->assertSame($lines, $logger->messages['warning'] ?? []);

        // The next request reads the registry after it, and the one after
        // that the card it lists.
        ElapsedTime::advanceMs($apartMs);
        $this->assertFalse(self::hasCard($pipeline));
        ElapsedTime::advanceMs($apartMs);
        $this->assertTrue(self::hasCard($pipeline));
        $this->assertSame($lines, $logger->messages['warning'] ?? []);
        foreach ([$dead, $last, self::LISTED] as $url) {
            $this->assertSame(1, self::timesStarted($client, $url), $url);
        }
    }

    /**
     * @return array<string, array{string, array<string>, int, int}>
     */
    public static function deadDocumentsWithNoWaitBudget(): array
    {
        $card = 'https://dead.example/card';
        $reason = 'the fetch took longer than 1000ms';
        $registry = [sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, self::REGISTRY, $reason)];
        $cards = [sprintf(Messages::LOG_CARD_FETCH_FAILED, $card, $reason), sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 1, 1, self::REGISTRY)];

        return [
            'a registry, 10 s apart' => [self::REGISTRY, $registry, 10000, 21],
            'a card, 10 s apart' => [$card, $cards, 10000, 21],
            'a registry, 10 ms apart' => [self::REGISTRY, $registry, 10, 101],
            'a card, 10 ms apart' => [$card, $cards, 10, 101],
        ];
    }

    /**
     * With no wait budget, a registry and its cards that need every wait they
     * may have are read by requests 10 s apart, each fetched once and with no
     * warning. Each document counts from its own first request, and an answer
     * there at the last wait is used.
     */
    public function testAHealthyRegistryIsReadWithNoWaitBudgetByRequestsFarApart(): void
    {
        ElapsedTime::stop();
        $client = self::registry(['good', 'listed'], ['good'])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $documents = [self::REGISTRY, 'https://good.example/card', self::LISTED];
        $client->needsWaitsOf = array_fill_keys($documents, 21);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 0])], $logger);

        $requests = 0;
        do {
            ElapsedTime::advance(10);
            $hasCard = self::hasCard($pipeline);
        } while (!$hasCard && ++$requests < 200);

        $this->assertTrue($hasCard);
        $this->assertSame(array_merge([RequestSigner::DIRECTORY_URL], $documents), $client->started);
        $this->assertSame([], $logger->messages['warning'] ?? []);
    }

    /**
     * With no wait budget, a registry whose server sends it slowly is read
     * within its fetch timeout. It has the steps of a real connection, being
     * five waits and then 1.5 s until the answer is there. The gap of 250 ms
     * is a twentieth of the fetch timeout, so every one counts in full there.
     *
     * @dataProvider gapsBetweenRequests
     */
    #[DataProvider('gapsBetweenRequests')]
    public function testASlowRegistryIsReadWithNoWaitBudget(int $apartMs, int $needed): void
    {
        ElapsedTime::stop();
        $client = self::registry(['listed'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->needsWaitsOf = [self::REGISTRY => 5];
        $client->sendsForMsOf = [self::REGISTRY => 1500];
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 0])], $logger);

        for ($i = 0; self::timesStarted($client, self::REGISTRY) === 0 && $i < 5; ++$i) {
            $this->assertFalse(self::hasCard($pipeline));
        }
        for ($requests = 1; self::timesStarted($client, self::LISTED) === 0 && $requests < 50; ++$requests) {
            ElapsedTime::advanceMs($apartMs);
            $hasCard = self::hasCard($pipeline);
        }

        // The card is read by the request after the one that read the list.
        $this->assertSame($needed + 1, $requests);
        $this->assertTrue($hasCard ?? false);
        $this->assertSame(1, self::timesStarted($client, self::REGISTRY));
        $this->assertSame([], $logger->messages['warning'] ?? []);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function gapsBetweenRequests(): array
    {
        return ['250 ms apart' => [250, 11], '1 s apart' => [1000, 7]];
    }

    /**
     * With any wait budget, the time between two requests counts for nothing,
     * and a registry that never answers fails once requests have waited on it
     * for the fetch timeout.
     */
    public function testTheTimeBetweenRequestsDoesNotCountWithAWaitBudget(): void
    {
        ElapsedTime::stop();
        $client = self::registry([], []);
        $client->heldUrls = [self::REGISTRY];
        $logger = self::keepingLogger();
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 1, 'FetchTimeout' => 100]);
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        for ($i = 0; $i < 60; ++$i) {
            $this->assertFalse(self::hasCard($pipeline));
            ElapsedTime::advance(10);
        }
        $this->assertSame(1, self::timesStarted($client, self::REGISTRY));
        $this->assertSame([], $logger->messages['warning'] ?? []);
        for ($i = 0; $i < 60; ++$i) {
            $this->assertFalse(self::hasCard($pipeline));
        }
        $this->assertSame([sprintf(Messages::LOG_REGISTRY_FETCH_FAILED, self::REGISTRY, 'the fetch took longer than 100ms')], $logger->messages['warning'] ?? []);
    }

    /**
     * With no wait budget, a healthy card after one that never answers has
     * every wait it may have too, as the count starts at its own first
     * request.
     */
    public function testACardAfterOneThatNeverAnswersHasALimitOfItsOwnWithNoWaitBudget(): void
    {
        ElapsedTime::stop();
        $dead = 'https://dead.example/card';
        $client = self::registry(['dead', 'listed'], [])->addDirectory(self::LISTED, self::listedCard(), 'application/json');
        $client->heldUrls = [$dead];
        $client->needsWaitsOf = [self::LISTED => 21];
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 0])], $logger);

        $requests = 0;
        do {
            ElapsedTime::advance(10);
            $hasCard = self::hasCard($pipeline);
        } while (!$hasCard && ++$requests < 200);

        $this->assertTrue($hasCard);
        $this->assertSame([
            sprintf(Messages::LOG_CARD_FETCH_FAILED, $dead, 'the fetch took longer than 5000ms'),
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 1, 2, self::REGISTRY),
        ], $logger->messages['warning'] ?? []);
        foreach ([self::REGISTRY, $dead, self::LISTED] as $url) {
            $this->assertSame(1, self::timesStarted($client, $url), $url);
        }
    }

    /**
     * The card of the agent that Harness::signed() names.
     */
    private static function listedCard(): string
    {
        return (string) json_encode([
            'client_id' => self::LISTED, 'client_name' => 'Listed Agent', 'jwks_uri' => RequestSigner::DIRECTORY_URL,
        ]);
    }

    /**
     * Whether a request from an agent, which is verified, has a card.
     */
    private static function hasCard(Pipeline $pipeline, string $agent = RequestSigner::AGENT_ORIGIN): bool
    {
        $data = Harness::process($pipeline, Harness::signed(['signatureAgent' => $agent]))->get('agent-signature');
        self::assertSame('Verified', $data->get('AgentSignature')->value);

        return $data->get('AgentSignatureName')->hasValue;
    }

    private static function timesStarted(FakeHttpClient $client, string $url): int
    {
        return count(array_keys($client->started, $url, true));
    }

    /**
     * A registry that uses its time limit while the request that started it
     * waits fails, with one warning, and isn't started again.
     */
    public function testARegistryReadWaitedOnPastTheTimeLimitIsNotStartedAgain(): void
    {
        $client = self::registry(['good'], ['good']);
        $client->blocksMs = [self::REGISTRY => 400];
        $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 5000, 'FetchTimeout' => 200]);
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);

        for ($i = 0; $i < 2; ++$i) {
            $data = Harness::process($pipeline, Harness::signed())->get('agent-signature');
            $this->assertFalse($data->get('AgentSignatureName')->hasValue);
        }
        $this->assertCount(1, array_keys($client->started, self::REGISTRY, true));
        $warnings = $logger->messages['warning'] ?? [];
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("'" . self::REGISTRY . "' could not be read because the fetch took longer than 200ms.", $warnings[0]);
    }

    /**
     * Where the time runs out on a registry, or on a card, the cards already
     * read still describe the agents they name.
     *
     * @dataProvider heldAfterACard
     */
    #[DataProvider('heldAfterACard')]
    public function testTheCardsReadBeforeTheTimeRunsOutAreKept(string $held, string $cardReason, string $registryReason): void
    {
        ElapsedTime::stop();
        $cardUrl = 'https://listed.example/card';
        $second = 'https://second.example/list';
        $client = Harness::answering();
        $client->add(self::REGISTRY, new HttpResponse(200, ['content-type' => ['text/plain']], $cardUrl . "\nhttps://held.example/card", self::REGISTRY));
        $client->addDirectory($cardUrl, (string) json_encode([
            'client_id' => $cardUrl, 'client_name' => 'Listed Agent', 'jwks_uri' => RequestSigner::DIRECTORY_URL,
        ]), 'application/json');
        $client->heldUrls = [$held];
        $element = $this->element($client, ['Registry' => [self::REGISTRY, $second], 'WaitBudget' => 5000, 'FetchTimeout' => 1000]);

        // The first request reads the registries, and the second uses what
        // the element kept of them.
        $logger = self::keepingLogger();
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);
        foreach (['first', 'second'] as $request) {
            $data = Harness::process($pipeline, Harness::signed())->get('agent-signature');
            $this->assertSame('Verified', $data->get('AgentSignature')->value);
            $this->assertTrue($data->get('AgentSignatureName')->hasValue, "The $request request has no card.");
            $this->assertSame('Listed Agent', $data->get('AgentSignatureName')->value);
            // A request stops at its own card.
            self::finishReads($element);
        }
        $this->assertContains($held, $client->started);
        $this->assertCount(1, array_keys($client->started, self::REGISTRY, true));
        // The warnings say what was left out beside the card that was kept.
        $warnings = $logger->messages['warning'] ?? [];
        $this->assertCount(3, $warnings);
        $this->assertStringContainsString("The agent card at 'https://held.example/card' could not be read because " . $cardReason . '.', $warnings[0]);
        $this->assertSame("1 of the 2 agent cards in the registry at '" . self::REGISTRY . "' could not be read.", $warnings[1]);
        $this->assertStringContainsString("The agent card registry at '" . $second . "' could not be read because " . $registryReason . '.', $warnings[2]);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function heldAfterACard(): array
    {
        return [
            'on the registry after it' => ['https://second.example/list', 'the response status was 404', 'the fetch took longer than 1000ms'],
            'on the card after it' => ['https://held.example/card', 'the fetch took longer than 1000ms', 'the response status was 404'],
        ];
    }

    /**
     * A client that fails in any way on the first registry, or on a card it
     * lists, leaves the registry after it to be read, with a warning that
     * names what failed and why.
     *
     * @dataProvider clientFailures
     */
    #[DataProvider('clientFailures')]
    public function testARegistryIsReadWhereTheClientFailsOnTheOneBefore(string $failing, string $how, string $cause): void
    {
        $second = 'https://second.example/list';
        $answering = self::registry(['bad'], ['good']);
        $answering->add($second, new HttpResponse(200, ['content-type' => ['text/plain']], 'https://good.example/card', $second));
        $client = new class ($answering, $failing, $how) implements HttpClient {
            private FakeHttpClient $answering;
            private string $failing;
            private string $how;

            public function __construct(FakeHttpClient $answering, string $failing, string $how)
            {
                $this->answering = $answering;
                $this->failing = $failing;
                $this->how = $how;
            }

            public function start(string $url, array $headers, int $maxBytes, int $timeoutMs): HttpTransfer
            {
                if ($url !== $this->failing) {
                    return $this->answering->start($url, $headers, $maxBytes, $timeoutMs);
                }
                if ($this->how === 'start') {
                    throw new \RuntimeException('the client failed');
                }

                return new class () implements HttpTransfer {
                    public function wait(int $milliseconds): ?HttpResponse
                    {
                        throw new \RuntimeException('the client failed');
                    }
                };
            }
        };
        $element = $this->element($answering, ['HttpClient' => $client, 'Registry' => [self::REGISTRY, $second], 'WaitBudget' => 5000]);
        $logger = self::keepingLogger();

        self::readRegistries($element, Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger));

        $this->assertContains('https://good.example/card', $answering->started);
        $warnings = $logger->messages['warning'] ?? [];
        // The registry of the card has a line that gives how many were not read.
        $this->assertCount($failing === self::REGISTRY ? 1 : 2, $warnings);
        $this->assertStringContainsString("'" . $failing . "' could not be read because " . $cause . '.', $warnings[0]);
        $this->assertStringNotContainsString($second, implode(' ', $warnings));
    }

    /**
     * @return array<string, array<string>>
     */
    public static function clientFailures(): array
    {
        $card = 'https://bad.example/card';

        return [
            'a registry it throws on as it starts' => [self::REGISTRY, 'start', 'the request failed'],
            'a registry it throws on as it waits' => [self::REGISTRY, 'wait', 'the request failed'],
            'a card it throws on as it starts' => [$card, 'start', 'the request failed'],
            'a card it throws on as it waits' => [$card, 'wait', 'the request failed'],
        ];
    }

    /**
     * Each log entry about a registry, or a card it lists, gives the address
     * without the query and the fragment, and nothing the client wrote. The
     * whole address is what is counted, so two cards that differ only in the
     * query are each warned of.
     */
    public function testLinesOfARegistryGiveAddressesWithoutTheQuery(): void
    {
        $registry = 'https://registry.example/list?list=one';
        $card = static fn (string $name): string => 'https://' . $name . '.example/card?version=';
        $listed = [$card('bad') . '1', $card('bad') . '2', $card('fails') . '1', $card('first') . '1', $card('second') . '2'];
        $client = Harness::answering();
        $client->add($registry, new HttpResponse(200, ['content-type' => ['text/plain']], implode("\n", $listed), $registry));
        $client->add($listed[2], HttpResponse::failed($listed[2], 'no answer from ' . $listed[2]));
        foreach ([$listed[3], $listed[4]] as $url) {
            $client->addDirectory($url, (string) json_encode(['client_id' => $url, 'jwks_uri' => 'https://keys.example/keys']), 'application/json');
        }
        $unread = 'https://unread.example/list?list=two';
        $client->add($unread, HttpResponse::failed($unread, 'no answer from ' . $unread));
        $element = $this->element($client, ['Registry' => [$registry, $unread, 'https://name:word@ignored.example/list?list=three'], 'WaitBudget' => 5000]);
        $logger = self::keepingLogger();

        self::readRegistries($element, Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger));

        $failed = static fn (string $message, string $url, string $reason): string => sprintf($message, $url, $reason);
        $status = 'the response status was 404';
        $this->assertSame([
            sprintf(Messages::LOG_REGISTRY_IGNORED, 'https://ignored.example/list'),
            $failed(Messages::LOG_CARD_FETCH_FAILED, 'https://bad.example/card', $status),
            $failed(Messages::LOG_CARD_FETCH_FAILED, 'https://bad.example/card', $status),
            $failed(Messages::LOG_CARD_FETCH_FAILED, 'https://fails.example/card', DirectoryFetcher::FAILED),
            sprintf(Messages::LOG_REGISTRY_CARDS_NOT_READ, 3, 5, 'https://registry.example/list'),
            $failed(Messages::LOG_REGISTRY_FETCH_FAILED, 'https://unread.example/list', DirectoryFetcher::FAILED),
        ], $logger->messages['warning'] ?? []);
        $this->assertContains(sprintf(Messages::LOG_CARD_IGNORED, 'https://second.example/card', 'https://first.example/card'), $logger->messages['debug'] ?? []);
    }

    /**
     * @dataProvider shownAddresses
     */
    #[DataProvider('shownAddresses')]
    public function testAShownAddressHasNoUserInformationQueryOrFragment(string $address, string $shown): void
    {
        $this->assertSame($shown, AddressCheck::shown($address));
    }

    /**
     * @return array<array{string, string}>
     */
    public static function shownAddresses(): array
    {
        return [
            ['https://name:word@registry.test:8443/a%20b?k=v#p', 'https://registry.test:8443/a%20b'],
            ['https://registry.test/@list?mail=a@b', 'https://registry.test/@list'],
            ['http://[::1]:81/list?k=v', 'http://[::1]:81/list'],
            ['https://a@corp.test:wo?rd@registry.test/list', 'https://...'],
            ['https://name:wo/rd?s@registry.test/list', 'https://...'],
            ['https://name:wo#rd@registry.test/list', 'https://...'],
            ['https://name/wo^rd@registry.test/list', 'https://...'],
            ['name:word@registry.test/list', '...'],
            ['a@b://registry.test/list', '...'],
            ['a:b@c://registry.test/list', '...'],
            ['registry.test/list?k=v&back=https://a@b.test', '...'],
            ['ftp://name:12/3@registry.test/list', 'ftp://...'],
            ['//name:word@registry.test/list', '...'],
            ['registry.test/list?k=v', 'registry.test/list'],
        ];
    }

    /**
     * More than 1,000 cards of a registry that can't be read leave the
     * warning of a card that a request names, and that warning leaves
     * theirs, with a supplied cache and without one.
     */
    public function testRegistryCardsHaveALimitOfTheirOwn(): void
    {
        foreach ([null, new ArrayCache()] as $cache) {
            $client = self::registry(array_map(static fn (int $i): string => 'bad' . $i, range(0, 1009)), []);
            $element = $this->element($client, ['Registry' => self::REGISTRY, 'WaitBudget' => 10000, 'FetchTimeout' => 10000, 'Cache' => $cache]);
            $logger = self::keepingLogger();
            $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);
            $request = static fn (string $name) => Harness::process($pipeline, Harness::signed([
                'signatureAgent' => 'https://' . $name . '.example/card', 'agentParameters' => ';type=cimd',
            ]));

            $request('bad0');
            $this->assertCount(1, $logger->messages['warning'] ?? []);

            self::readRegistries($element, $pipeline);
            // In a supplied cache some of the cards share a place.
            $cards = $cache === null ? 1000 : count(preg_grep('~^agentsignature\.cards\.[0-9]{1,3}$~', array_keys($cache->values)) ?: []);
            $this->assertGreaterThan(600, $cards);
            $this->assertCount($cards + 2, $logger->messages['warning'] ?? []);
            $this->assertCount(1010 - $cards, self::cardLines($logger, 'debug'));
            $this->assertStringStartsWith('1010 of the 1010 agent cards', $logger->messages['warning'][$cards + 1]);

            $request('bad1');
            $this->assertCount($cards + 3, $logger->messages['warning'] ?? []);
            $this->assertStringContainsString("'https://bad1.example/card'", $logger->messages['warning'][$cards + 2]);
            foreach (array_keys($cache->values ?? []) as $key) {
                $this->assertMatchesRegularExpression('~^[A-Za-z0-9_.]{1,64}$~', $key);
            }
        }
    }

    /**
     * A client that serves a registry of the cards with these names, and
     * those of them to be read, with the test directory.
     *
     * @param array<string> $listed
     * @param array<string> $read
     */
    private static function registry(array $listed, array $read, string $before = ''): FakeHttpClient
    {
        $url = static fn (string $name): string => 'https://' . $name . '.example/card';
        $client = Harness::answering();
        $client->add(self::REGISTRY, new HttpResponse(200, ['content-type' => ['text/plain']], $before . implode("\n", array_map($url, $listed)), self::REGISTRY));
        foreach ($read as $name) {
            $client->addDirectory($url($name), (string) json_encode([
                'client_id' => $url($name), 'client_name' => 'Agent', 'jwks_uri' => 'https://' . $name . '.example/keys',
            ]), 'application/json');
        }

        return $client;
    }

    /**
     * Reads the registries with a request, as though none had yet.
     */
    private static function readRegistries(AgentSignatureElement $element, Pipeline $pipeline): void
    {
        foreach (self::registriesOf($element) as $registry) {
            (function (): void {
                $this->read = null;
                $this->fetchedAt = null;
            })->call($registry);
        }
        Harness::process($pipeline, Harness::signed());
        self::finishReads($element);
    }

    /**
     * Carries each read on to its end, as requests for keys that no card
     * names do.
     */
    private static function finishReads(AgentSignatureElement $element): void
    {
        foreach (self::registriesOf($element) as $registry) {
            while ($registry->isReading()) {
                $registry->find('https://none.example/keys', ElapsedTime::hrtime(true) + 60 * 1000000000);
            }
        }
    }

    /**
     * @return array<CardRegistry>
     */
    private static function registriesOf(AgentSignatureElement $element): array
    {
        return (function (): array {
            return $this->registries;
        })->call($element);
    }

    /**
     * The messages at a level about one agent card.
     *
     * @return array<string>
     */
    private static function cardLines(Logger $logger, string $level): array
    {
        return array_values(array_filter($logger->messages[$level] ?? [], static fn (string $m): bool => strpos($m, 'The agent card at') === 0));
    }

    public function testTextIsLoggedAsPrintableCharactersCutTo200(): void
    {
        $this->assertSame('a "b" ~', Messages::loggable('a "b" ~'));
        $this->assertSame('a \\x27b\\x27', Messages::loggable("a 'b'"));
        $this->assertSame('\\\\x0a \\x0a\\x7f\\xc3\\xa9', Messages::loggable("\\x0a \n\x7f\u{e9}"));
        $this->assertSame(str_repeat('a', 200), Messages::loggable(str_repeat('a', 200)));
        $this->assertSame(str_repeat('a', 200) . '...', Messages::loggable(str_repeat('a', 201)));
        $this->assertSame('019 ', Messages::loggable('019 '));
    }

    public function testAnEscapeIsNeverCut(): void
    {
        $letters = str_repeat('a', 199);
        foreach (["\n", '\\', "\nb", "'"] as $after) {
            $this->assertSame($letters . '...', Messages::loggable($letters . $after));
        }
        $this->assertSame(str_repeat('a', 196) . '\\x0a', Messages::loggable(str_repeat('a', 196) . "\n"));
    }

    /**
     * The reason for a request whose key directory response is signed over
     * the request's authority and one more component, whose line in the
     * signature base holds $value. The response has an X-Note header of
     * "a=1".
     */
    private function reasonWithAResponseSignedOver(string $component, string $value): string
    {
        $params = '("@authority";req ' . $component . ');created=' . RequestSigner::CREATED . ';keyid="' .
            RequestSigner::ED25519_THUMBPRINT . '";tag="http-message-signatures-directory"';
        $base = '"@authority";req: signature-agent.example' . "\n" . $component . ': ' . $value . "\n" .
            '"@signature-params": ' . $params;
        $client = (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, RequestSigner::directory(), 'application/http-message-signatures-directory+json', [
            'x-note' => ['a=1'],
            'signature' => ['d=:' . base64_encode(RequestSigner::signBytes($base)) . ':'],
            'signature-input' => ['d=' . $params],
        ]);

        return Harness::reason(Harness::process(self::pipeline($this->element($client)), Harness::signed()));
    }

    /**
     * A logger that throws on every message leaves the request the answer it
     * has with one that works, whichever message it is, and leaves no fetch
     * unfinished.
     *
     * @dataProvider messagesOfARequest
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $options
     * @param array<string> $texts what each message holds, in order
     */
    #[DataProvider('messagesOfARequest')]
    public function testALoggerThatThrowsLeavesTheRequestItsAnswer(\Closure $client, array $settings, array $options, string $status, string $reason, array $texts, int $unfinished = 0): void
    {
        $logger = self::throwingLogger();
        $element = $this->element($client(), $settings);

        $flowData = Harness::process(Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger), Harness::signed($options));

        $this->assertSame([], array_map(static fn (\Throwable $e): string => $e->getMessage(), $flowData->errors));
        $this->assertSame([$status, $reason], [Harness::status($flowData), Harness::reason($flowData)]);
        $this->assertCount(count($texts), $logger->given);
        foreach ($texts as $i => $text) {
            $this->assertStringContainsString($text, $logger->given[$i]);
        }
        $this->assertSame($unfinished, $element->unfinishedFetchCount());
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function messagesOfARequest(): array
    {
        $held = static function (): FakeHttpClient {
            $client = Harness::answering();
            $client->held = true;

            return $client;
        };
        $secret = static fn (): FakeHttpClient => (new FakeHttpClient())
            ->addDirectory(RequestSigner::DIRECTORY_URL, '{"keys":[{"kty":"oct","kid":"secret"}]}');
        $milliseconds = static function (): FakeHttpClient {
            $key = json_decode(RequestSigner::directory(), true)['keys'][0];
            $key['nbf'] = (RequestSigner::CREATED - 10) * 1000;

            return (new FakeHttpClient())->addDirectory(RequestSigner::DIRECTORY_URL, (string) json_encode(['keys' => [$key]]));
        };
        $slow = ['WaitBudget' => 1, 'FetchTimeout' => 60000];
        $inline = 'data:application/http-message-signatures-directory+json;base64,' . base64_encode('{');

        return [
            'a failed fetch' => [static fn (): FakeHttpClient => new FakeHttpClient(), [], [], 'Unverified', 'DirectoryUnavailable', ['the response status was 404']],
            'a fetch out of time' => [$held, ['WaitBudget' => 5000, 'FetchTimeout' => 100], [], 'Unverified', 'DirectoryUnavailable', ['could not be read because']],
            'an unreadable directory in the header' => [static fn (): FakeHttpClient => new FakeHttpClient(), ['AllowInlineDirectory' => true], ['signatureAgent' => $inline], 'Unverified', 'DirectoryUnavailable', ['the directory could not be read']],
            'a Timeout' => [$held, $slow, [], 'Timeout', 'DirectoryPending', ['had not been fetched'], 1],
            'a shared secret' => [$secret, [], ['keyId' => 'secret', 'algorithm' => 'hmac-sha256'], 'Unverified', 'UnsupportedAlgorithm', ['shared secret algorithm']],
            'key times in milliseconds' => [$milliseconds, [], [], 'Verified', 'Verified', ['key times in milliseconds']],
            'a registry that fails' => [static fn (): FakeHttpClient => Harness::answering(), ['Registry' => self::REGISTRY], [], 'Verified', 'Verified', ['The agent card registry at']],
            'a registry card that fails' => [static fn (): FakeHttpClient => self::registry(['bad'], []), ['Registry' => self::REGISTRY], [], 'Verified', 'Verified', ['The agent card at', '1 of the 1 agent cards']],
        ];
    }

    public function testALoggerThatThrowsLeavesTheAnswerWhereNoMoreFetchesCanStart(): void
    {
        $limit = \fiftyone\pipeline\agentsignature\Constants::MAX_UNFINISHED_FETCHES;
        $client = Harness::answering();
        $client->held = true;
        $logger = self::throwingLogger();
        $element = $this->element($client, ['WaitBudget' => 1, 'FetchTimeout' => 60000]);
        $pipeline = Harness::pipeline([SourceEngine::desktopChrome(), $element], $logger);
        for ($i = 0; $i <= $limit; ++$i) {
            $flowData = Harness::process($pipeline, Harness::signed(['signatureAgent' => 'https://agent' . $i . '.example']));

            $this->assertSame([], $flowData->errors);
            $this->assertSame('Timeout', Harness::status($flowData));
        }

        $this->assertStringContainsString('already holds ' . $limit . ' fetches unfinished', $logger->given[$limit]);
    }

    /**
     * The messages written as the Pipeline is built leave it built, with a
     * logger that throws, and its requests answered.
     */
    public function testALoggerThatThrowsLeavesThePipelineBuilt(): void
    {
        $logger = self::throwingLogger();
        $element = $this->element(Harness::answering(), ['Registry' => 'http://registry.example/']);
        $thrown = null;
        $status = null;
        try {
            $status = Harness::status(Harness::process(Harness::pipeline([$element, SourceEngine::desktopChrome()], $logger), Harness::signed()));
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }

        $this->assertNull($thrown);
        $this->assertSame('Verified', $status);
        $this->assertCount(1, $logger->given);
        $this->assertStringContainsString('is ignored', $logger->given[0]);
    }

    /**
     * A logger that keeps the element's messages and throws on each.
     */
    private static function throwingLogger(): Logger
    {
        return new class ('debug') extends Logger {
            /** @var array<string> The messages given */
            public array $given = [];

            public function log(string $level, string $message): void
            {
                // The element writes no errors, so an error is the Pipeline's.
                if ($level !== 'error') {
                    $this->given[] = $message;
                    throw new \RuntimeException('the logger failed');
                }
            }
        };
    }

    private static function keepingLogger(): Logger
    {
        return new class ('debug') extends Logger {
            /** @var array<string, array<string>> The messages by level */
            public array $messages = [];

            public function logInternal(array $log): void
            {
                $this->messages[$log['level']][] = $log['message'];
            }
        };
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function element(FakeHttpClient $client, array $settings = []): AgentSignatureElement
    {
        return Harness::element($client, $settings + ['Clock' => fn (): float => $this->now]);
    }

    private static function pipeline(AgentSignatureElement $element): Pipeline
    {
        return Harness::pipeline([SourceEngine::desktopChrome(), $element]);
    }
}
