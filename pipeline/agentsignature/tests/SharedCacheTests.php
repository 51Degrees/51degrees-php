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
use fiftyone\pipeline\agentsignature\tests\classes\ArrayCache;
use fiftyone\pipeline\agentsignature\tests\classes\FakeHttpClient;
use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\RequestSigner;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\core\FlowData;
use PHPUnit\Framework\TestCase;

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

    public function testAFailureIsSharedForTheNegativeLifetime(): void
    {
        $cache = new ArrayCache();
        $failing = (new FakeHttpClient())->addStatus(RequestSigner::DIRECTORY_URL, 500);
        self::processed($this->element($failing, $cache));
        $answering = Harness::answering();

        $within = self::processed($this->element($answering, $cache));
        $this->now += 301;
        $after = self::processed($this->element($answering, $cache));

        $this->assertSame('DirectoryUnavailable', Harness::reason($within));
        $this->assertSame('Verified', Harness::status($after));
        $this->assertCount(1, $answering->started);
    }

    public function testASharedDirectoryOlderThanItsLifetimeIsFetchedAgain(): void
    {
        $cache = new ArrayCache();
        self::processed($this->element(Harness::answering(), $cache));
        $this->now += 24 * 60 * 60 + 1;
        $client = Harness::answering();

        $flowData = self::processed($this->element($client, $cache));

        $this->assertSame('Verified', Harness::status($flowData));
        $this->assertCount(1, $client->started);
    }

    public function testTheEntryIsKeptForTwoLifetimesAndItsKeyIsOnePsr16Allows(): void
    {
        $cache = new ArrayCache();

        self::processed($this->element(Harness::answering(), $cache));

        $this->assertCount(1, $cache->values);
        $key = (string) array_key_first($cache->values);
        $this->assertMatchesRegularExpression('~^[A-Za-z0-9_.]{1,64}$~', $key);
        $this->assertSame(2 * 24 * 60 * 60, $cache->ttls[$key]);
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

    private static function processed(AgentSignatureElement $element): FlowData
    {
        return Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), $element]),
            Harness::signed(['created' => (string) RequestSigner::CREATED])
        );
    }
}
