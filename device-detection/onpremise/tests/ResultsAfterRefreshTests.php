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

use fiftyone\pipeline\tests\ChildPhp;
use PHPUnit\Framework\TestCase;

/**
 * Results are read with the properties of the data set they were made from,
 * however many refreshes the engine has had since. resultsAfterRefresh.php
 * stands in for the native engine with two data sets that hold different
 * properties, so this needs no extension and no data file.
 */
class ResultsAfterRefreshTests extends TestCase
{
    private const NO_VALUE = 'No value in this data set.';

    private const MISSING = 'missing';

    public function testResultsKeepTheirPropertiesThroughARefresh(): void
    {
        $read = self::read();

        $first = [
            'HardwareVendor' => self::property(true, 'Example'),
            'PlatformName' => self::property(true, 'First'),
            'BrowserName' => self::property(false, self::NO_VALUE),
        ];
        $this->assertSame($first, $read['first']);
        $this->assertSame([
            'HardwareVendor' => self::property(false, self::MISSING),
            'PlatformName' => self::property(true, 'Second'),
            'BrowserName' => self::property(true, 'Browser'),
        ], $read['second']);
    }

    public function testResultsKeepTheirPropertiesThroughASecondRefresh(): void
    {
        $read = self::read();

        $this->assertSame('Example', $read['firstAgain']['HardwareVendor']['get']);
        $this->assertFalse($read['firstAgain']['BrowserName']['isset']);
        $this->assertSame('Browser', $read['secondAgain']['BrowserName']['get']);
        $this->assertFalse($read['secondAgain']['HardwareVendor']['isset']);
    }

    /**
     * @return array<string, bool|string>
     */
    private static function property(bool $isset, string $value): array
    {
        return ['isset' => $isset, 'get' => $value, 'getValueAsString' => $value];
    }

    /**
     * @return array<string, array<string, array<string, bool|string>>>
     */
    private static function read(): array
    {
        $autoload = dirname(
            (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))
                ->getFileName(),
            2
        ) . '/autoload.php';
        $command = array_merge(
            [PHP_BINARY, '-n'],
            ChildPhp::settings(),
            [__DIR__ . '/resultsAfterRefresh.php', $autoload]
        );
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $lines, $status);
        $printed = implode("\n", $lines);
        self::assertSame(0, $status, $printed);
        $read = json_decode($printed, true);
        self::assertIsArray($read, $printed);

        return $read;
    }
}
