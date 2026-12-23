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

use fiftyone\pipeline\agentsignature\tests\classes\Harness;
use fiftyone\pipeline\agentsignature\tests\classes\SourceEngine;
use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\Logger;
use PHPUnit\Framework\TestCase;

/**
 * An AgentSignatureElement's data, and the device data it writes, keep a
 * write made once the Pipeline has processed, with a warning, as the
 * Element Data section of thread-safety.md in the Pipeline specification
 * asks.
 */
class ReadOnlyTests extends TestCase
{
    public function testAnAgentSignatureElementsElementDataKeepsAWriteOnceProcessed(): void
    {
        $logger = self::keepingLogger();
        $flowData = Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())], $logger),
            Harness::signed()
        );

        $flowData->get('agent-signature')->probe = 1;
        $flowData->get('device')->setPropertyValue('IsCrawler', new AspectPropertyValue(null, false));

        $this->assertSame(1, $flowData->get('agent-signature')->probe);
        $this->assertFalse($flowData->get('device')->get('IsCrawler')->value);
        $this->assertCount(2, $logger->warnings);
    }

    public function testTheElementCannotSetAValueOnceProcessed(): void
    {
        $flowData = Harness::process(
            Harness::pipeline([SourceEngine::desktopChrome(), Harness::element(Harness::answering())]),
            Harness::signed()
        );

        $this->expectException(\Exception::class);
        $flowData->setValue('device', 'IsCrawler', new AspectPropertyValue(null, false));
    }

    private static function keepingLogger(): Logger
    {
        return new class ('warning') extends Logger {
            /** @var array<string> */
            public array $warnings = [];

            public function logInternal(array $log): void
            {
                if ($log['level'] === 'warning') {
                    $this->warnings[] = $log['message'];
                }
            }
        };
    }
}
