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

namespace fiftyone\pipeline\agentsignature\tests\classes;

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\engines\AspectDataDictionary;
use fiftyone\pipeline\engines\Engine;

/**
 * An engine that adds fixed values under a data key, standing in for
 * device detection and IP intelligence. A name it does not hold is read as
 * an engine reads a property its data file lacks.
 */
final class SourceEngine extends Engine
{
    /** @var array<string, mixed> */
    private array $values;

    /**
     * @param array<string, mixed> $values by property name
     */
    public function __construct(string $dataKey, array $values)
    {
        parent::__construct();
        $this->dataKey = $dataKey;
        $this->values = [];
        foreach ($values as $name => $value) {
            $this->values[strtolower($name)] = new AspectPropertyValue(null, $value);
            $this->properties[strtolower($name)] = ['name' => $name, 'type' => is_bool($value) ? 'Boolean' : (is_int($value) ? 'Integer' : 'String')];
        }
    }

    /**
     * The data device detection gives a desktop Chrome browser, released
     * recently and in view, which Human Confidence reads as High.
     *
     * @param bool $withIsCrawler false for a data file without IsCrawler,
     *   such as the Lite file
     */
    public static function desktopChrome(bool $withIsCrawler = true): self
    {
        $values = [
            'HasWebDriver' => false,
            'IsHeadless' => false,
            'IsVisible' => true,
            'BrowserReleaseYear' => 2026,
            'BrowserReleaseAge' => 1,
            'BrowserPreviewYear' => 0,
            'BrowserPreviewAge' => 0,
            'BrowserName' => 'Chrome',
        ];
        if ($withIsCrawler) {
            $values = ['IsCrawler' => false] + $values;
        }

        return new self('device', $values);
    }

    /**
     * The data IP intelligence gives a broadband connection people browse
     * on.
     */
    public static function broadband(): self
    {
        return new self('ip', ['HumanProbability' => 9, 'ConnectionType' => 'Broadband']);
    }

    public function getEvidenceKeyFilter(): EvidenceKeyFilter
    {
        return new BasicListEvidenceKeyFilter(['header.user-agent']);
    }

    public function processInternal(FlowData $flowData): void
    {
        $flowData->setElementData(new AspectDataDictionary($this, $this->values));
    }
}
