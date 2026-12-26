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

use fiftyone\pipeline\ipintelligence\examples\classes\PerformanceConsoleOnPremise;
use PHPUnit\Framework\TestCase;

/**
 * How the performance example reads the IP addresses it looks up from a
 * YAML evidence file, in the form of the data repository's
 * ip-intelligence/evidence.yml. Reading the file needs no native extension.
 */
class PerformanceEvidenceTests extends TestCase
{
    /** @var string */
    private $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'evidence');
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testReadsEachClientIpInOrder(): void
    {
        file_put_contents(
            $this->file,
            "---\nserver.client-ip: 96.235.219.216\n" .
            "---\nserver.client-ip: 7d0f:e839:2eaa:cddb:06ac:4ea1:5c37:d8b9\n" .
            "---\nquery.client-ip: 1.3.32.31\n"
        );

        $this->assertSame(
            [
                '96.235.219.216',
                '7d0f:e839:2eaa:cddb:06ac:4ea1:5c37:d8b9',
                '1.3.32.31'
            ],
            PerformanceConsoleOnPremise::readIpAddresses($this->file)
        );
    }

    public function testReadsAQuotedClientIp(): void
    {
        file_put_contents(
            $this->file,
            "---\nserver.client-ip: '::1'\n---\nquery.client-ip: \"10.0.0.1\"\n"
        );

        $this->assertSame(
            ['::1', '10.0.0.1'],
            PerformanceConsoleOnPremise::readIpAddresses($this->file)
        );
    }

    public function testLeavesOutOtherEvidence(): void
    {
        file_put_contents(
            $this->file,
            "---\nheader.user-agent: Mozilla/5.0\n" .
            "server.client-ip: 45.236.48.61\n---\n{}\n"
        );

        $this->assertSame(
            ['45.236.48.61'],
            PerformanceConsoleOnPremise::readIpAddresses($this->file)
        );
    }

    public function testFailsOnAFileThatCannotBeRead(): void
    {
        unlink($this->file);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($this->file);
        PerformanceConsoleOnPremise::readIpAddresses($this->file);
    }

    /**
     * A call straight to the native engine leaves out the FlowData and the
     * Pipeline, so its figure cannot be compared with those of the Node and
     * Python benchmarks, which measure through a Pipeline.
     */
    public function testLooksUpThroughThePipeline(): void
    {
        $source = file_get_contents(
            (new \ReflectionClass(PerformanceConsoleOnPremise::class))->getFileName()
        );

        $this->assertStringContainsString('->createFlowData()', $source);
        $this->assertSame(
            0,
            preg_match('/engine->process\(/', $source),
            'The benchmark calls the native engine, not the Pipeline.'
        );
    }
}
