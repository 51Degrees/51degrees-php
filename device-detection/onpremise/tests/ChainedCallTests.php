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

namespace fiftyone\pipeline\devicedetection\tests;

use fiftyone\pipeline\devicedetection\examples\onpremise\classes\ExampleUtils;
use PHPUnit\Framework\TestCase;

/**
 * An object returned by the native configuration or engine, such as a
 * collection's configuration or the engine's list of evidence keys, is part
 * of the object it comes from, and stays usable after PHP has nothing else
 * that holds that object. Each script runs in its own PHP, because reading
 * freed memory can stop PHP.
 */
class ChainedCallTests extends TestCase
{
    private const LITE_DATA_FILE = __DIR__ .
        '/../../../cxx/data/device-detection/51Degrees-LiteV4.1.hash';

    // Each read is repeated so that memory freed in the chain is used again
    // by what follows, which is when reading it gives a wrong value.
    private const ROUNDS = 1000;

    // Reads a collection's configuration from a configuration nothing else
    // holds, after configurations made later have had the chance to take
    // that configuration's memory.
    private const CONFIG_SCRIPT = <<<'PHP'
<?php
$rounds = (int) $argv[1];
$getters = ['getStrings', 'getProperties', 'getValues', 'getProfiles',
    'getNodes', 'getProfileOffsets'];
for ($round = 0; $round < $rounds; ++$round) {
    foreach ($getters as $getter) {
        $collection = (function () use ($getter) {
            $config = new \ConfigHashSwig();
            $config->$getter()->setCapacity(12345);
            return $config->$getter();
        })();
        $later = [];
        for ($i = 0; $i < 8; ++$i) {
            $other = new \ConfigHashSwig();
            $other->$getter()->setCapacity(7);
            $later[] = $other;
        }
        $capacity = $collection->getCapacity();
        $chained = (new \ConfigHashSwig())->$getter()->getConcurrency();
        if ($capacity !== 12345 || $chained < 1) {
            echo "{$getter} round {$round}: capacity {$capacity}, concurrency {$chained}\n";
            exit(1);
        }
    }
}
echo "same\n";
PHP;

    // Reads the evidence keys and the metadata of engines nothing else holds,
    // after an engine made later has had the chance to take their memory,
    // and compares them with the same reads from that engine.
    private const ENGINE_SCRIPT = <<<'PHP'
<?php
$dataFile = $argv[1];
$make = function () use ($dataFile) {
    return new \EngineHashSwig($dataFile, new \ConfigHashSwig(),
        new \RequiredPropertiesConfigSwig(new \VectorStringSwig()));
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

    public static function setUpBeforeClass(): void
    {
        ExampleUtils::downloadMissingDataFile(self::LITE_DATA_FILE);
    }

    protected function setUp(): void
    {
        if (!extension_loaded('FiftyOneDegreesHashEngine')) {
            $this->markTestSkipped('The FiftyOneDegreesHashEngine native extension is not loaded.');
        }
    }

    public function testACollectionConfigurationKeepsItsConfiguration(): void
    {
        $this->assertSame('same', $this->runScript(self::CONFIG_SCRIPT, (string) self::ROUNDS));
    }

    public function testTheEngineIsKeptWhileItsKeysOrMetaDataAreHeld(): void
    {
        $dataFile = realpath(self::LITE_DATA_FILE);
        $this->assertNotFalse($dataFile, 'The Lite data file is missing.');
        $this->assertSame('same', $this->runScript(self::ENGINE_SCRIPT, $dataFile));
    }

    /**
     * Runs the script in its own PHP with the one argument, and gives the
     * last line it printed once it has exited with status 0.
     */
    private function runScript(string $source, string $argument): string
    {
        $script = tempnam(sys_get_temp_dir(), 'chained');
        file_put_contents($script, $source);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) .
                ' ' . escapeshellarg($argument) . ' 2>&1';
            exec($command, $lines, $status);
        } finally {
            unlink($script);
        }
        $printed = implode("\n", $lines);
        $this->assertSame(0, $status, $printed);

        return (string) end($lines);
    }
}
