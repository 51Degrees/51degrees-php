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

namespace fiftyone\pipeline\devicedetection\tests;

use fiftyone\pipeline\devicedetection\examples\onpremise\classes\ExampleUtils;
use PHPUnit\Framework\TestCase;

/**
 * Device detection from the data file with the agent signature element in the
 * same Pipeline, before it or after it. The device data is what device
 * detection gives without the element, for each outcome of the signature.
 * Each case starts its own PHP process, as the engine is built when PHP
 * starts. It uses the data file this process started with, or the Lite data
 * file where it started with none.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
class AgentSignatureTests extends TestCase
{
    private const LITE_DATA_FILE = __DIR__ .
        '/../../../cxx/data/device-detection/51Degrees-LiteV4.1.hash';

    // Prints the outcome as JSON. The arguments are the autoloader, the
    // status, and 1 where the agent signature element is first.
    private const RUN = <<<'PHP'
        require $argv[1];
        echo json_encode(
            fiftyone\pipeline\devicedetection\tests\classes\AgentSignatureRun::outcome($argv[2], (bool) $argv[3]),
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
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

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function outcomes(): array
    {
        $cases = [];
        foreach (['Absent', 'Invalid', 'Unverified', 'Timeout', 'Verified'] as $status) {
            $cases[$status . ', after device detection'] = [$status, false];
            $cases[$status . ', before device detection'] = [$status, true];
        }

        return $cases;
    }

    /**
     * @dataProvider outcomes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
    public function testTheDeviceDataIsAsDeviceDetectionGivesIt(string $status, bool $first): void
    {
        $outcome = $this->outcome($status, $first);

        $this->assertSame([], $outcome['errors']);
        $this->assertSame($status, $outcome['status']);
        $this->assertSame('Chrome', $outcome['browser']);
        $this->assertSame($outcome['without'], $outcome['with']);
    }

    /**
     * @return array<string, mixed>
     */
    private function outcome(string $status, bool $first): array
    {
        $dataFile = (string) ini_get('FiftyOneDegreesHashEngine.data_file');
        if (\FiftyOneDegreesHashEngine::engine_get() === null) {
            $dataFile = realpath(self::LITE_DATA_FILE);
            $this->assertNotFalse($dataFile, 'The Lite data file is missing.');
        }
        $autoload = dirname(
            (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(),
            2
        ) . '/autoload.php';
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d',
            "FiftyOneDegreesHashEngine.data_file={$dataFile}",
            '-r',
            self::RUN,
            '--',
            $autoload,
            $status,
            $first ? '1' : '0',
        ]));
        exec($command . ' 2>&1', $lines, $exit);
        $printed = implode("\n", $lines);
        $this->assertSame(0, $exit, $printed);
        $outcome = json_decode($printed, true);
        $this->assertIsArray($outcome, $printed);

        return $outcome;
    }
}
