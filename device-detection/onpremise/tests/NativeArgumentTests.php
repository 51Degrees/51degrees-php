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
 * The native classes refuse a call they cannot make with an exception,
 * including one given an object the extension did not make, and the
 * evidence classes keep their values. Each call runs in its own PHP, so
 * a call that stops PHP fails its test and leaves the others to run.
 */
class NativeArgumentTests extends TestCase
{
    private const LITE_DATA_FILE = __DIR__ .
        '/../../../cxx/data/device-detection/51Degrees-LiteV4.1.hash';

    // Makes the engine from the data file named first, and refreshes it
    // from a null file name.
    private const REFRESH_NULL_SCRIPT = <<<'PHP'
<?php
$engine = new \EngineHashSwig($argv[1], new \ConfigHashSwig(),
    new \RequiredPropertiesConfigSwig(new \VectorStringSwig()));
try {
    $engine->refreshData(null);
    echo "refreshed\n";
} catch (\Throwable $e) {
    echo get_class($e) . ': ' . $e->getMessage() . "\n";
}
PHP;

    // Calls a method of results that no native results stand behind, made
    // by new and by unserialize().
    private const NO_NATIVE_SCRIPT = <<<'PHP'
<?php
foreach ([
    fn () => new \ResultsHashSwig(),
    fn () => unserialize('O:15:"ResultsHashSwig":0:{}'),
] as $make) {
    try {
        $make()->getDeviceId();
        echo "answered\n";
    } catch (\Throwable $e) {
        echo get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}
PHP;

    // Makes the engine from the data file named first, and passes it
    // evidence that no native evidence stands behind.
    private const NO_NATIVE_ARGUMENT_SCRIPT = <<<'PHP'
<?php
$engine = new \EngineHashSwig($argv[1], new \ConfigHashSwig(),
    new \RequiredPropertiesConfigSwig(new \VectorStringSwig()));
try {
    $engine->process(unserialize('O:27:"EvidenceDeviceDetectionSwig":0:{}'));
    echo "processed\n";
} catch (\Throwable $e) {
    echo get_class($e) . ': ' . $e->getMessage() . "\n";
}
PHP;

    // Uses each map method of the evidence base class and of the Device
    // Detection evidence class.
    private const EVIDENCE_SCRIPT = <<<'PHP'
<?php
foreach (['EvidenceBaseSwig', 'EvidenceDeviceDetectionSwig'] as $class) {
    $evidence = new $class();
    $seen = [$evidence->size(), $evidence->is_empty()];
    $evidence->set('header.user-agent', 'Mozilla/5.0 (iPhone)');
    $seen[] = $evidence->get('header.user-agent');
    $seen[] = $evidence->has_key('header.user-agent');
    $seen[] = $evidence->size();
    $evidence->del('header.user-agent');
    $seen[] = $evidence->has_key('header.user-agent');
    $evidence->set('query.a', '1');
    $evidence->clear();
    $seen[] = $evidence->size();
    try {
        $evidence->get('header.user-agent');
        $seen[] = 'found';
    } catch (\Throwable $e) {
        $seen[] = 'missing';
    }
    echo $class . ' ' . json_encode($seen) . "\n";
}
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

    public function testANullFileNameIsRefused(): void
    {
        $dataFile = realpath(self::LITE_DATA_FILE);
        $this->assertNotFalse($dataFile, 'The Lite data file is missing.');

        $this->assertSame(
            ['TypeError: The file name must be a string, not null.'],
            $this->runScript(self::REFRESH_NULL_SCRIPT, $dataFile)
        );
    }

    public function testResultsWithNoNativeResultsAreRefused(): void
    {
        $refused = 'TypeError: This object has no native object behind it, ' .
            'as the extension did not make it.';

        $this->assertSame([$refused, $refused], $this->runScript(self::NO_NATIVE_SCRIPT));
    }

    public function testAnArgumentWithNoNativeObjectIsRefused(): void
    {
        $dataFile = realpath(self::LITE_DATA_FILE);
        $this->assertNotFalse($dataFile, 'The Lite data file is missing.');

        $this->assertSame(
            ["TypeError: No matching function for overloaded 'EngineHashSwig_process'"],
            $this->runScript(self::NO_NATIVE_ARGUMENT_SCRIPT, $dataFile)
        );
    }

    public function testEvidenceKeepsItsValues(): void
    {
        $seen = '[0,true,"Mozilla\\/5.0 (iPhone)",true,1,false,0,"missing"]';

        $this->assertSame(
            ["EvidenceBaseSwig {$seen}", "EvidenceDeviceDetectionSwig {$seen}"],
            $this->runScript(self::EVIDENCE_SCRIPT)
        );
    }

    /**
     * Runs the script in its own PHP, with the arguments, and gives the lines
     * it printed once it has exited with status 0.
     *
     * @return string[]
     */
    private function runScript(string $source, string ...$arguments): array
    {
        $script = tempnam(sys_get_temp_dir(), 'native');
        file_put_contents($script, $source);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) .
                implode('', array_map(fn ($a) => ' ' . escapeshellarg($a), $arguments)) .
                ' 2>&1';
            exec($command, $lines, $status);
        } finally {
            unlink($script);
        }
        $this->assertSame(0, $status, implode("\n", $lines));

        return $lines;
    }
}
