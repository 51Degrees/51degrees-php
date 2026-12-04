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

namespace fiftyone\pipeline\ipintelligence\tests;

use fiftyone\pipeline\ipintelligence\examples\classes\ExampleConstants;
use fiftyone\pipeline\ipintelligence\examples\classes\ExampleUtils;
use PHPUnit\Framework\TestCase;

/**
 * A value read through a chain of calls, such as
 * `$results->getValuesAsWeightedStringList($name)->getValue()->get(0)->getValue()`,
 * is the value read with each step held in a variable. PHP frees a value
 * returned in the middle of a chain once the next call returns, so
 * anything the chain goes on to read must not point into it. The chain runs
 * in its own PHP, because reading freed memory can stop PHP.
 */
class ChainedCallTests extends TestCase
{
    // The properties of every IP Intelligence data file, the free Lite one
    // included, each a weighted list of strings.
    private const PROPERTIES = ['RegisteredCountry', 'RegisteredName', 'RegisteredOwner'];

    // Each read is repeated so that memory freed in the chain is used again
    // by what follows, which is when reading it gives a wrong value.
    private const ROUNDS = 1000;

    private const SCRIPT = <<<'PHP'
<?php
[, $dataFile, $rounds] = $argv;
$properties = array_slice($argv, 3);
$engine = new \FiftyOneDegreesIpiEngineIpiSwig(
    $dataFile,
    new \FiftyOneDegreesIpiConfigIpiSwig(),
    new \FiftyOneDegreesIpiRequiredPropertiesConfigSwig(
        new \FiftyOneDegreesIpiVectorStringSwig()
    )
);
$results = $engine->process('116.154.188.222');
for ($round = 0; $round < (int) $rounds; ++$round) {
    foreach ($properties as $name) {
        $value = $results->getValuesAsWeightedStringList($name);
        $list = $value->getValue();
        $item = $list->get(0);
        $held = $item->getValue() . ' ' . $item->getShortRawWeight();

        $chained = $results->getValuesAsWeightedStringList($name)
            ->getValue()->get(0)->getValue() . ' ' .
            $results->getValuesAsWeightedStringList($name)
                ->getValue()->get(0)->getShortRawWeight();
        $kept = $results->getValuesAsWeightedStringList($name)->getValue()->get(0);
        $later = str_repeat('x', 4096) . $round;
        $keptRead = $kept->getValue() . ' ' . $kept->getShortRawWeight();

        if ($chained !== $held || $keptRead !== $held) {
            echo "{$name} round {$round}: held '{$held}', chained '{$chained}', kept '{$keptRead}'\n";
            exit(1);
        }
        if ($round === 0) {
            echo "{$name}: {$held}\n";
        }
    }
}
echo "same\n";
PHP;

    // Reads a collection's configuration from a configuration nothing else
    // holds, after configurations made later have had the chance to take
    // that configuration's memory.
    private const CONFIG_SCRIPT = <<<'PHP'
<?php
$rounds = (int) $argv[1];
$getters = ['getStrings', 'getComponents', 'getMaps', 'getProperties',
    'getValues', 'getProfiles', 'getGraphs', 'getProfileGroups',
    'getProfileOffsets', 'getPropertyTypes', 'getGraph'];
for ($round = 0; $round < $rounds; ++$round) {
    foreach ($getters as $getter) {
        $collection = (function () use ($getter) {
            $config = new \FiftyOneDegreesIpiConfigIpiSwig();
            $config->$getter()->setCapacity(12345);
            return $config->$getter();
        })();
        $later = [];
        for ($i = 0; $i < 8; ++$i) {
            $other = new \FiftyOneDegreesIpiConfigIpiSwig();
            $other->$getter()->setCapacity(7);
            $later[] = $other;
        }
        $capacity = $collection->getCapacity();
        $chained = (new \FiftyOneDegreesIpiConfigIpiSwig())->$getter()
            ->getConcurrency();
        if ($capacity !== 12345 || $chained < 1) {
            echo "{$getter} round {$round}: capacity {$capacity}, concurrency {$chained}\n";
            exit(1);
        }
    }
}
$config = new \FiftyOneDegreesIpiConfigIpiSwig();
$config->getStrings()->setCapacity(99);
echo $config->getStrings()->getCapacity() === 99 ? "same\n" : "not changed\n";
PHP;

    // Reads the evidence keys and the metadata of engines nothing else holds,
    // after an engine made later has had the chance to take their memory,
    // and compares them with the same reads from that engine.
    private const ENGINE_SCRIPT = <<<'PHP'
<?php
$dataFile = $argv[1];
$make = function () use ($dataFile) {
    return new \FiftyOneDegreesIpiEngineIpiSwig($dataFile,
        new \FiftyOneDegreesIpiConfigIpiSwig(),
        new \FiftyOneDegreesIpiRequiredPropertiesConfigSwig(
            new \FiftyOneDegreesIpiVectorStringSwig()));
};
$read = function ($keys, $metaData) {
    $list = [];
    for ($i = 0; $i < $keys->size(); ++$i) {
        $list[] = $keys->get($i);
    }
    return implode(',', $list) . ' properties ' .
        $metaData->getProperties()->getSize();
};
$keys = $make()->getKeys();
$metaData = $make()->getMetaData();
$held = $make();
$expected = $read($held->getKeys(), $held->getMetaData());
$found = $read($keys, $metaData);
if ($found !== $expected) {
    echo "expected '{$expected}', found '{$found}'\n";
    exit(1);
}
echo "same\n";
PHP;

    protected function setUp(): void
    {
        if (!extension_loaded('FiftyOneDegreesIpIntelligenceEngine')) {
            $this->markTestSkipped(
                'The FiftyOneDegreesIpIntelligenceEngine native extension is not loaded.'
            );
        }
    }

    public function testAChainedReadOfAWeightedValueIsTheHeldRead(): void
    {
        $dataFile = realpath($this->liteDataFile());
        $this->assertNotFalse($dataFile, 'The Lite data file is missing.');
        $script = tempnam(sys_get_temp_dir(), 'chained');
        file_put_contents($script, self::SCRIPT);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) .
                ' ' . escapeshellarg($dataFile) . ' ' . self::ROUNDS . ' ' .
                implode(' ', array_map('escapeshellarg', self::PROPERTIES)) .
                ' 2>&1';
            exec($command, $lines, $status);
        } finally {
            unlink($script);
        }
        $printed = implode("\n", $lines);
        $this->assertSame(0, $status, $printed);
        $this->assertSame('same', end($lines), $printed);
        foreach (self::PROPERTIES as $name) {
            $this->assertStringContainsString("{$name}: ", $printed);
        }
    }

    public function testACollectionConfigurationKeepsItsConfiguration(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'config');
        file_put_contents($script, self::CONFIG_SCRIPT);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) .
                ' ' . self::ROUNDS . ' 2>&1';
            exec($command, $lines, $status);
        } finally {
            unlink($script);
        }
        $printed = implode("\n", $lines);
        $this->assertSame(0, $status, $printed);
        $this->assertSame('same', end($lines), $printed);
    }

    public function testTheEngineIsKeptWhileItsKeysOrMetaDataAreHeld(): void
    {
        $dataFile = realpath($this->liteDataFile());
        $this->assertNotFalse($dataFile, 'The Lite data file is missing.');
        $script = tempnam(sys_get_temp_dir(), 'engine');
        file_put_contents($script, self::ENGINE_SCRIPT);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) .
                ' ' . escapeshellarg($dataFile) . ' 2>&1';
            exec($command, $lines, $status);
        } finally {
            unlink($script);
        }
        $printed = implode("\n", $lines);
        $this->assertSame(0, $status, $printed);
        $this->assertSame('same', end($lines), $printed);
    }

    /**
     * The free Lite data file. CI fetches it into the package's assets
     * folder under its asset name, and a fresh clone downloads it into the
     * data repository.
     */
    private function liteDataFile(): string
    {
        $asset = __DIR__ . '/../assets/51Degrees-LiteIpiV41.ipi';
        if (is_file($asset)) {
            return $asset;
        }
        $path = __DIR__ . '/../../cxx/data/ip-intelligence/' .
            ExampleConstants::LITE_DATA_FILE_NAME;
        $this->assertTrue(
            ExampleUtils::downloadMissingDataFile($path),
            'The free Lite data file could not be found or downloaded.'
        );

        return $path;
    }
}
